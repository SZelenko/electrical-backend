<?php

declare(strict_types=1);

namespace App\Panel\Exchange;

use App\Entity\User;
use App\Panel\PanelService;
use App\Panel\PanelValidationException;
use App\Panel\Violation;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Use case "export all my active panels as one ZIP": one panel file per panel (exactly the single-export
 * bytes) at the archive root, named `<entry stem>.json` (ExportFilename: sanitised, UTF-8 names with the ZIP
 * UTF-8 flag, case-insensitive duplicates get ` (2)`, ` (3)`...). Panels on a layout other than
 * PanelFile::LAYOUT_VERSION cannot be written as format 1 and are skipped (counted in SQL).
 *
 * Bounded memory: only the active panel ids are loaded up front; then panel by panel the aggregate is loaded,
 * its file body is written to its own temporary file, added to the ZIP by path and the EntityManager is
 * cleared. All temporary files (bodies, the archive) live in ExchangeTempDir, are deleted when done (the
 * bodies must exist until the archive is closed) and the archive is handed over as an unlinked handle.
 * Disk use while building is at most the sum of the panel files (each at most 6 MiB) plus the archive.
 */
final readonly class PanelArchiveExporter
{
    public function __construct(
        private PanelService $panels,
        private PanelFileExporter $files,
        private ExportFilename $filenames,
        private ExchangeTempDir $tempDir,
        private EntityManagerInterface $em,
    ) {}

    /**
     * @throws PanelValidationException `export.nothing_to_export` when no panel can be exported
     */
    public function export(User $owner): PanelArchiveExport
    {
        $ids = $this->panels->activePanelIds($owner, PanelFile::LAYOUT_VERSION);
        $skipped = $this->panels->countActivePanelsNotOnLayout($owner, PanelFile::LAYOUT_VERSION);
        if ([] === $ids) {
            throw self::nothingToExport();
        }

        $this->tempDir->purgeStale();
        $archive = $this->tempDir->tempFile('panels-');
        /** @var list<string> $bodies */
        $bodies = [];

        try {
            $exported = $this->build($owner, $ids, $archive, $bodies, $skipped);
            if (0 === $exported) {
                throw self::nothingToExport();
            }
            $stream = fopen($archive, 'rb');
            if (false === $stream) {
                throw new \RuntimeException('Cannot read the panel archive.');
            }
            $size = fstat($stream)['size'] ?? 0;

            return new PanelArchiveExport($stream, $size, $exported, $skipped);
        } finally {
            foreach ([$archive, ...$bodies] as $file) {
                @unlink($file);
            }
        }
    }

    /**
     * @param list<\Symfony\Component\Uid\Uuid> $ids
     * @param list<string>                      $bodies temporary body files created, for the caller's cleanup
     *
     * @return int the number of panels in the archive; `$skipped` is raised for panels that turned out unexportable
     */
    private function build(User $owner, array $ids, string $archive, array &$bodies, int &$skipped): int
    {
        $zip = new \ZipArchive();
        if (true !== $zip->open($archive, \ZipArchive::OVERWRITE)) {
            throw new \RuntimeException('Cannot create the panel archive.');
        }

        try {
            $used = [];
            $exported = 0;
            foreach ($ids as $id) {
                try {
                    $file = $this->files->exportLoaded($this->panels->getPanel($owner, $id));
                } catch (NotFoundHttpException) {
                    continue; // deleted for good since the id list was read
                } catch (PanelValidationException) {
                    ++$skipped; // the layout changed since the id list was read

                    continue;
                }

                $body = $this->tempDir->tempFile('panel-');
                $bodies[] = $body;
                if (file_put_contents($body, $file->body) !== \strlen($file->body)) {
                    throw new \RuntimeException('Cannot write a panel file (disk full?).');
                }
                $name = $this->filenames->uniqueEntryName($file->panelName, $used);
                unset($file);
                if (!$zip->addFile($body, $name, 0, 0, \ZipArchive::FL_OVERWRITE | \ZipArchive::FL_ENC_UTF_8)) {
                    throw new \RuntimeException('Cannot add a panel to the archive.');
                }
                ++$exported;
                $this->em->clear();
            }
        } catch (\Throwable $e) {
            $zip->unchangeAll();
            @$zip->close();

            throw $e;
        }

        if ($exported > 0 && !$zip->close()) {
            throw new \RuntimeException('Cannot write the panel archive.');
        }

        return $exported;
    }

    private static function nothingToExport(): PanelValidationException
    {
        return new PanelValidationException([new Violation('', 'export.nothing_to_export', 'There are no panels to export.')]);
    }
}
