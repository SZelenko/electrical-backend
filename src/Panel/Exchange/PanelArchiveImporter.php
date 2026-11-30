<?php

declare(strict_types=1);

namespace App\Panel\Exchange;

use App\Entity\User;
use App\Panel\PanelError;
use App\Panel\PanelException;
use App\Panel\PanelValidationException;
use App\Panel\ShortCircuitChecker;
use App\Panel\Violation;
use App\Pdf\PdfError;
use App\Pdf\PdfException;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\ORMException;
use Doctrine\Persistence\ManagerRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Use case "import a ZIP of panel files": every accepted entry (a regular file whose name ends in `.json`, any
 * depth; an entry with a path segment other than `.` that starts with `.` or equals `__MACOSX` is skipped) is
 * imported as its own panel through PanelFileImporter, each in its own transaction, in archive order (panels
 * imported earlier count for the name-suffix rule). A bad file does not stop the others: it is reported as failed
 * with the violations the single import would return (at most 20, plus their total). A database failure of one
 * entry is isolated too: a closed EntityManager is reset (ManagerRegistry::resetManager) and the owner re-read;
 * a name conflict with a concurrent request is retried once and then reported as `import.name_conflict`, any
 * other failure as `import.not_processed`. No new entry is started after the wall-clock budget (below the
 * php-fpm timeout); the rest is reported as `import.not_processed`.
 *
 * The archive is untrusted: its size is counted while spooling the body to a temporary file (deleted right
 * after the archive is opened); the record count (MAX_RECORDS), the compression methods (STORE / DEFLATE only),
 * the entry list and the actual uncompressed sizes (counted while reading, header sizes are not trusted) are
 * checked in full BEFORE the first panel is created, so a limit violation creates nothing. Entry names are only
 * used for the report: entries are read by index through a stream, never extracted to a path.
 */
final readonly class PanelArchiveImporter
{
    public const int MAX_ARCHIVE_BYTES = 50 * 1024 * 1024;
    /** Accepted `.json` entries. */
    public const int MAX_ENTRIES = 500;
    /** All records of the archive (accepted or not), checked right after opening: more is `import.too_many_files` (max = MAX_ENTRIES). */
    public const int MAX_RECORDS = 5000;
    public const int MAX_ENTRY_BYTES = PanelFileImporter::MAX_BYTES;
    public const int MAX_TOTAL_BYTES = 200 * 1024 * 1024;
    /** No new entry is started after this many seconds since the import began (php-fpm kills the request at 120 s). */
    public const int WALL_CLOCK_BUDGET_SECONDS = 90;

    private const int CHUNK = 65536;
    private const int MAX_REPORTED_NAME = 255;
    private const int UNIX_TYPE_MASK = 0170000;
    private const int UNIX_REGULAR = 0100000;

    /** @param int $budgetSeconds a seam for tests; production uses the default */
    public function __construct(
        private PanelFileImporter $files,
        private ShortCircuitChecker $shortCircuits,
        private EntityManagerInterface $em,
        private ManagerRegistry $registry,
        private ExchangeTempDir $tempDir,
        private LoggerInterface $logger,
        private int $budgetSeconds = self::WALL_CLOCK_BUDGET_SECONDS,
    ) {}

    /**
     * @param resource $body     the raw archive
     * @param string   $conflictSuffix the name-conflict suffix, see PanelFileImporter::import()
     *
     * @return list<ArchiveImportEntry>
     *
     * @throws PdfException              `payload_too_large` (413) when the body exceeds MAX_ARCHIVE_BYTES
     * @throws PanelValidationException  `import.invalid_archive`, `import.too_many_files`, `import.archive_too_large`, `import.empty_archive`
     */
    public function import(User $owner, $body, string $conflictSuffix): array
    {
        $started = hrtime(true);
        $this->tempDir->purgeStale();
        $path = $this->spool($body);

        try {
            $zip = new \ZipArchive();
            if (true !== $zip->open($path, \ZipArchive::RDONLY)) {
                throw self::invalidArchive();
            }
            // the open handle keeps the data readable; nothing of the spooled file stays on disk
            @unlink($path);

            try {
                if ($zip->numFiles > self::MAX_RECORDS) {
                    throw self::tooManyFiles();
                }
                $entries = $this->entries($zip);
                $this->verifySizes($zip, $entries);

                return $this->importEntries($owner->id, $zip, $entries, $conflictSuffix, $started);
            } finally {
                $zip->close();
            }
        } finally {
            @unlink($path);
        }
    }

    /**
     * @param list<array{index: int, file: string}> $entries
     *
     * @return list<ArchiveImportEntry>
     */
    private function importEntries(Uuid $ownerId, \ZipArchive $zip, array $entries, string $conflictSuffix, int $started): array
    {
        $results = [];
        foreach ($entries as $entry) {
            if ((hrtime(true) - $started) / 1e9 >= $this->budgetSeconds) {
                $results[] = self::notProcessed($entry['file']);

                continue;
            }
            $results[] = $this->importEntry($ownerId, $zip, $entry, $conflictSuffix);
        }

        return $results;
    }

    /**
     * One entry, isolated from the others: whatever happens to the EntityManager, the next entry starts clean.
     *
     * @param array{index: int, file: string} $entry
     */
    private function importEntry(Uuid $ownerId, \ZipArchive $zip, array $entry, string $conflictSuffix): ArchiveImportEntry
    {
        for ($attempt = 1;; ++$attempt) {
            try {
                // one aggregate at a time stays in memory; the owner is re-read as a managed entity
                $owner = $this->em->find(User::class, $ownerId) ?? throw new \LogicException('The importing user vanished.');
                $body = $this->readEntry($zip, $entry['index'], self::MAX_ENTRY_BYTES);
                $details = $this->files->import($owner, $body, $conflictSuffix);

                return ArchiveImportEntry::imported(
                    $entry['file'],
                    $details->panel->id->toRfc4122(),
                    $details->panel->name,
                    $details->panel->version,
                    \count($this->shortCircuits->check($details->content)),
                );
            } catch (PanelValidationException $e) {
                return ArchiveImportEntry::failed($entry['file'], $e->violations);
            } catch (\UnexpectedValueException) {
                return ArchiveImportEntry::failed($entry['file'], [new Violation('', 'import.invalid_json', 'The file could not be read from the archive.')]);
            } catch (PanelException $e) {
                $this->recover();
                if (PanelError::NameConflict === $e->error) {
                    if ($attempt < 2) {
                        continue; // the concurrent request that took the name is over: the suffix rule sees it now
                    }

                    return ArchiveImportEntry::failed($entry['file'], [self::nameConflict()]);
                }
                $this->logger->warning('Archive import: entry "{file}" refused ({error}).', ['file' => $entry['file'], 'error' => $e->error->value]);

                return self::notProcessed($entry['file']);
            } catch (DbalException|ORMException $e) {
                $this->recover();
                $this->logger->error('Archive import: entry "{file}" failed in the database.', ['file' => $entry['file'], 'exception' => $e]);

                return self::notProcessed($entry['file']);
            } finally {
                if ($this->em->isOpen()) {
                    $this->em->clear();
                }
            }
        }
    }

    /** A failed transaction closes the EntityManager; the next entry needs a fresh one. */
    private function recover(): void
    {
        if (!$this->em->isOpen()) {
            $this->registry->resetManager();
        }
    }

    private static function nameConflict(): Violation
    {
        return new Violation('', 'import.name_conflict', 'A panel with this name was created at the same time; import the file again.');
    }

    private static function notProcessed(string $file): ArchiveImportEntry
    {
        return ArchiveImportEntry::failed($file, [new Violation('', 'import.not_processed', 'Not imported: the archive took too long to process; import this file again.')]);
    }

    /**
     * The `.json` regular files in archive order with the name shown in the report.
     *
     * @return list<array{index: int, file: string}>
     */
    private function entries(\ZipArchive $zip): array
    {
        $entries = [];
        for ($index = 0; $index < $zip->numFiles; ++$index) {
            $stat = $zip->statIndex($index);
            if (false === $stat) {
                throw self::invalidArchive();
            }
            $name = $stat['name'];
            if (str_ends_with($name, '/') || !$this->isRegularFile($zip, $index)) {
                continue;
            }
            $segments = explode('/', str_replace('\\', '/', $name));
            $base = (string) end($segments);
            foreach ($segments as $segment) {
                if ('.' !== $segment && ('__MACOSX' === $segment || str_starts_with($segment, '.'))) {
                    continue 2;
                }
            }
            if (!str_ends_with(strtolower($base), '.json')) {
                continue;
            }
            if (!\in_array($stat['comp_method'], [\ZipArchive::CM_STORE, \ZipArchive::CM_DEFLATE], true)) {
                throw self::invalidArchive();
            }
            $entries[] = ['index' => $index, 'file' => self::reportedName($base)];
            if (\count($entries) > self::MAX_ENTRIES) {
                throw self::tooManyFiles();
            }
        }
        if ([] === $entries) {
            throw new PanelValidationException([new Violation('', 'import.empty_archive', 'The archive contains no panel files.')]);
        }

        return $entries;
    }

    /** A Unix symlink / device entry is not a regular file; entries without Unix attributes are. */
    private function isRegularFile(\ZipArchive $zip, int $index): bool
    {
        $opsys = 0;
        $attributes = 0;
        if (!$zip->getExternalAttributesIndex($index, $opsys, $attributes) || \ZipArchive::OPSYS_UNIX !== $opsys || !\is_int($attributes)) {
            return true;
        }
        $type = ($attributes >> 16) & self::UNIX_TYPE_MASK;

        return 0 === $type || self::UNIX_REGULAR === $type;
    }

    /** Without control characters, at most 255 characters (libzip already yields UTF-8 names, CP437 ones are converted). */
    private static function reportedName(string $base): string
    {
        $base = (string) preg_replace('/\p{Cc}+/u', '_', $base);

        return mb_substr($base, 0, self::MAX_REPORTED_NAME);
    }

    /**
     * Counts the real uncompressed bytes of every entry (stopping at the limit), so the limits hold whatever
     * the headers claim, and finds unreadable entries, before anything is imported.
     *
     * @param list<array{index: int, file: string}> $entries
     */
    private function verifySizes(\ZipArchive $zip, array $entries): void
    {
        $total = 0;
        foreach ($entries as $entry) {
            $declared = $zip->statIndex($entry['index'])['size'] ?? 0;
            if ($declared > self::MAX_ENTRY_BYTES) {
                throw self::tooLarge(self::MAX_ENTRY_BYTES);
            }

            try {
                $size = 0;
                foreach ($this->chunks($zip, $entry['index']) as $chunk) {
                    $size += \strlen($chunk);
                    if ($size > self::MAX_ENTRY_BYTES) {
                        throw self::tooLarge(self::MAX_ENTRY_BYTES);
                    }
                    if ($total + $size > self::MAX_TOTAL_BYTES) {
                        throw self::tooLarge(self::MAX_TOTAL_BYTES);
                    }
                }
            } catch (\UnexpectedValueException) {
                throw self::invalidArchive();
            }
            $total += $size;
        }
    }

    /**
     * @throws \UnexpectedValueException when it cannot be read, or exceeds `$limit` (not reachable after
     *                                   verifySizes(); kept so the memory bound does not depend on it)
     */
    private function readEntry(\ZipArchive $zip, int $index, int $limit): string
    {
        $data = '';
        foreach ($this->chunks($zip, $index) as $chunk) {
            $data .= $chunk;
            if (\strlen($data) > $limit) {
                throw new \UnexpectedValueException('Entry too large.');
            }
        }

        return $data;
    }

    /**
     * @return \Generator<int, string>
     *
     * @throws \UnexpectedValueException
     */
    private function chunks(\ZipArchive $zip, int $index): \Generator
    {
        $stream = $zip->getStreamIndex($index);
        if (false === $stream) {
            throw new \UnexpectedValueException('Cannot open the entry.');
        }

        try {
            while (!feof($stream)) {
                // libzip reports a damaged stream as a PHP warning; turn it into the failure below instead
                set_error_handler(static fn(int $no, string $message): bool => true, \E_WARNING);
                try {
                    $chunk = fread($stream, self::CHUNK);
                } finally {
                    restore_error_handler();
                }
                if (false === $chunk) {
                    throw new \UnexpectedValueException('Cannot read the entry.');
                }
                if ('' === $chunk) {
                    break;
                }
                yield $chunk;
            }
        } finally {
            fclose($stream);
        }
    }

    /**
     * Copies the body to a temporary file, counting the real bytes.
     *
     * @param resource $body
     *
     * @throws PdfException `payload_too_large`
     */
    private function spool($body): string
    {
        $path = $this->tempDir->tempFile('import-');

        try {
            $out = fopen($path, 'wb');
            if (false === $out) {
                throw new \RuntimeException('Cannot open the temporary file.');
            }
            $size = 0;
            try {
                while (!feof($body)) {
                    $chunk = fread($body, self::CHUNK);
                    if (false === $chunk || '' === $chunk) {
                        break;
                    }
                    $size += \strlen($chunk);
                    if ($size > self::MAX_ARCHIVE_BYTES) {
                        throw new PdfException(PdfError::PayloadTooLarge);
                    }
                    if (fwrite($out, $chunk) !== \strlen($chunk)) {
                        throw new \RuntimeException('Cannot write the temporary file (disk full?).');
                    }
                }
            } finally {
                fclose($out);
            }
            if (0 === $size) {
                throw self::invalidArchive();
            }
        } catch (\Throwable $e) {
            @unlink($path);

            throw $e;
        }

        return $path;
    }

    private static function invalidArchive(): PanelValidationException
    {
        return new PanelValidationException([new Violation('', 'import.invalid_archive', 'The file is not a valid ZIP archive.')]);
    }

    private static function tooManyFiles(): PanelValidationException
    {
        return new PanelValidationException([new Violation(
            '',
            'import.too_many_files',
            \sprintf('The archive contains more than %d panel files.', self::MAX_ENTRIES),
            ['max' => self::MAX_ENTRIES],
        )]);
    }

    private static function tooLarge(int $max): PanelValidationException
    {
        return new PanelValidationException([new Violation(
            '',
            'import.archive_too_large',
            \sprintf('The archive is too large when unpacked (limit %d bytes).', $max),
            ['max' => $max],
        )]);
    }
}
