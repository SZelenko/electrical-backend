<?php

declare(strict_types=1);

namespace App\Tests\Functional\Panel\Exchange;

use App\Panel\Exchange\ArchiveImportEntry;
use App\Panel\Exchange\ExchangeTempDir;
use App\Panel\Exchange\PanelArchiveImporter;
use App\Tests\Support\PanelExchangeFixtures as Fixtures;
use App\Tests\Support\PanelFileDoc;
use App\Tests\Support\ZipBuilder;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * POST /panels/import with `application/zip`: every panel file of the archive becomes its own panel.
 *
 * @phpstan-import-type Report from ArchiveApiTestCase
 */
final class ImportArchiveTest extends ArchiveApiTestCase
{
    // ---- Success

    public function testMixedValidAndInvalidEntriesAreReportedPerFileSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $zip = ZipBuilder::build([
            'first.json' => $this->panelFile('Щит'),
            'broken.json' => 'this is not json',
            'second.json' => $this->panelFile('Другий'),
            'newer.json' => PanelFileDoc::fixture('valid/minimal.json')->with('formatVersion', 2)->json(),
            'circuit.json' => Fixtures::raw('valid/short-circuit.json'),
        ]);

        $report = $this->importZipOk($user, $zip);

        self::assertSame(3, $report['imported']);
        self::assertSame(2, $report['failed']);
        self::assertSame(['first.json', 'broken.json', 'second.json', 'newer.json', 'circuit.json'], array_column($report['results'], 'file'), 'Archive order.');
        self::assertSame(['imported', 'failed', 'imported', 'failed', 'imported'], array_column($report['results'], 'status'));
        $first = $this->imported($report['results'][0]);
        self::assertSame(['id', 'name', 'version', 'shortCircuitCount'], array_keys($first['panel']));
        self::assertSame('Щит', $first['panel']['name']);
        self::assertSame(2, $first['panel']['version']);
        self::assertSame(0, $first['panel']['shortCircuitCount']);
        $circuit = $this->imported($report['results'][4]);
        self::assertSame(1, $circuit['panel']['shortCircuitCount'], 'A short circuit is a warning, the panel is saved.');
        $broken = $this->failed($report['results'][1]);
        self::assertSame(1, $broken['violationCount']);
        self::assertSame('import.invalid_json', $broken['violations'][0]['code']);
        self::assertSame(['propertyPath', 'code', 'message', 'parameters'], array_keys($broken['violations'][0]));
        self::assertSame([], $broken['violations'][0]['parameters']);
        $newer = $this->failed($report['results'][3]);
        self::assertSame('import.newer_version', $newer['violations'][0]['code']);
        self::assertSame(['supported' => 1], $newer['violations'][0]['parameters']);
        self::assertArrayNotHasKey('violations', $first);
        self::assertArrayNotHasKey('panel', $broken);
        // persisted: exactly the imported panels, owned by the caller, active, on layout 2
        self::assertSame(3, $this->panelCount());
        foreach ([$first, $circuit, $this->imported($report['results'][2])] as $result) {
            $stored = $this->panelRow($result['panel']['id']);
            self::assertNotNull($stored);
            self::assertSame($user->id->toRfc4122(), $stored->owner->id->toRfc4122());
            self::assertNull($stored->deletedAt);
            self::assertSame(2, $stored->layoutVersion);
            self::assertSame($result['panel']['version'], $stored->version);
        }
        $names = array_column($this->listBody($this->panelApi('GET', '/panels', $user))['member'], 'name');
        self::assertEqualsCanonicalizing($this->knownNames($report), $names);
    }

    public function testNameSuffixChainRunsThroughTheArchiveSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $this->createPanel($user, 'Щит');
        $zip = ZipBuilder::build([
            'a.json' => $this->panelFile('Щит'),
            'b.json' => $this->panelFile('щит'),
            'c.json' => $this->panelFile('ЩИТ'),
            'd.json' => $this->panelFile('Інший'),
        ]);

        $report = $this->importZipOk($user, $zip);

        self::assertSame(4, $report['imported']);
        self::assertSame(['Щит (імпорт)', 'щит (імпорт) 2', 'ЩИТ (імпорт) 3', 'Інший'], $this->names($report));
        self::assertSame(5, $this->panelCount());
    }

    public function testEnglishSuffixFollowsAcceptLanguageSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $zip = ZipBuilder::build(['a.json' => $this->panelFile('Board'), 'b.json' => $this->panelFile('Board')]);

        $report = $this->importZipOk($user, $zip, ['Accept-Language' => 'en']);

        self::assertSame(['Board', 'Board (imported)'], $this->names($report));
    }

    public function testNamesOfOtherUsersAndTheTrashDoNotCountSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $other = $this->createVerifiedUser();
        $this->createPanel($other, 'Спільний');
        $trashed = $this->createPanel($user, 'У кошику');
        $this->panelApi('DELETE', '/panels/' . $trashed['id'], $user);

        $report = $this->importZipOk($user, ZipBuilder::build([
            'a.json' => $this->panelFile('Спільний'),
            'b.json' => $this->panelFile('У кошику'),
        ]));

        self::assertSame(['Спільний', 'У кошику'], $this->names($report));
    }

    public function testEveryContentIdIsNewSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $fileIds = Fixtures::idsIn(PanelFileDoc::fixture('valid/full.json')->at('content')->toArray());

        $report = $this->importZipOk($user, ZipBuilder::build(['full.json' => Fixtures::raw('valid/full.json'), 'again.json' => Fixtures::raw('valid/full.json')]));

        self::assertSame(2, $report['imported']);
        $all = [];
        foreach ($report['results'] as $result) {
            $body = $this->panelBody($this->panelApi('GET', '/panels/' . $this->imported($result)['panel']['id'], $user));
            $ids = Fixtures::idsIn($body['content']);
            self::assertSame([], array_intersect($fileIds, $ids));
            self::assertSame([], array_intersect($all, $ids), 'Two imports of one file never share an id.');
            $all = [...$all, ...$ids];
            self::assertSame(2, $body['content']['layoutVersion']);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function windowsContentTypes(): iterable
    {
        yield 'x-zip-compressed' => ['application/x-zip-compressed'];
        yield 'x-zip-compressed with a parameter' => ['application/x-zip-compressed; name=panels.zip'];
        yield 'upper case' => ['Application/ZIP'];
        yield 'with charset' => ['application/zip; charset=binary'];
    }

    #[DataProvider('windowsContentTypes')]
    public function testZipContentTypeVariantsAreAcceptedSuccess(string $contentType): void
    {
        $user = $this->createVerifiedUser();

        $response = $this->importZip($user, ZipBuilder::build(['a.json' => $this->panelFile()]), contentType: $contentType);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertSame(1, $this->json($response)['imported']);
        self::assertSame(1, $this->panelCount());
    }

    public function testEmptyAndStoredEntriesBothWorkSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $zip = ZipBuilder::build([
            'stored.json' => ['data' => $this->panelFile('Stored'), 'method' => \ZipArchive::CM_STORE],
            'deflated.json' => ['data' => $this->panelFile('Deflated'), 'method' => \ZipArchive::CM_DEFLATE],
            'empty.json' => '',
        ]);

        $report = $this->importZipOk($user, $zip);

        self::assertSame([2, 1], [$report['imported'], $report['failed']]);
        $empty = $this->failed($report['results'][2]);
        self::assertSame('import.invalid_json', $empty['violations'][0]['code']);
    }

    // ---- Entry filter

    public function testEntryFilterSelectsTheRegularJsonFilesSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $json = $this->panelFile();
        $zip = ZipBuilder::build([
            'root.json' => $json,
            'dir/' => '',
            'dir/nested.json' => $json,
            'a/b/c/deep.json' => $json,
            './dotslash.json' => $json,
            'a/./inner.json' => $json,
            'UPPER.JSON' => $json,
            'Mixed.Json' => $json,
            '__MACOSX/._root.json' => $json,
            '__MACOSX/dir/._nested.json' => $json,
            'dir/__MACOSX/x.json' => $json,
            '.hidden/x.json' => $json,
            'dir/.hidden.json' => $json,
            'd/.x.json' => $json,
            '.json' => $json,
            'readme.txt' => 'text',
            'panel.json.bak' => $json,
            'panel.jsonx' => $json,
            'no-extension' => $json,
            'link.json' => ['data' => '../../etc/passwd', 'symlink' => true],
            'x__MACOSX/kept.json' => $json,
        ]);

        $report = $this->importZipOk($user, $zip);

        self::assertSame(
            ['root.json', 'nested.json', 'deep.json', 'dotslash.json', 'inner.json', 'UPPER.JSON', 'Mixed.Json', 'kept.json'],
            array_column($report['results'], 'file'),
        );
        self::assertSame(8, $report['imported']);
        self::assertSame(0, $report['failed']);
        self::assertSame(8, $this->panelCount());
    }

    public function testNonJsonEntriesDoNotNeedToBeReadableSuccess(): void
    {
        $user = $this->createVerifiedUser();
        // a bzip2 entry that is not a panel file is skipped, it must not refuse the archive
        $zip = ZipBuilder::build([
            'a.json' => $this->panelFile(),
            'notes.txt' => ['data' => str_repeat('notes ', 100), 'method' => \ZipArchive::CM_BZIP2],
        ]);

        $report = $this->importZipOk($user, $zip);

        self::assertSame(1, $report['imported']);
    }

    public function testReportedNamesAreSafeSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $json = $this->panelFile();
        $zip = ZipBuilder::build([
            'dir\\windows.json' => $json,
            "caf\xE9.json" => $json,
            str_repeat('щ', 300) . '.json' => $json,
            "bell\x07.json" => $json,
        ]);

        $report = $this->importZipOk($user, $zip);

        /** @var list<string> $files */
        $files = array_column($report['results'], 'file');
        foreach ($files as $file) {
            self::assertTrue(mb_check_encoding($file, 'UTF-8'));
            self::assertLessThanOrEqual(255, mb_strlen($file));
            self::assertSame(0, preg_match('/\p{Cc}/u', $file));
        }
        self::assertSame('windows.json', $files[0]);
        self::assertStringStartsWith('caf', $files[1], 'A legacy-encoded name is shown as valid UTF-8 (libzip decodes it as CP437).');
        self::assertStringEndsWith('.json', $files[1]);
        self::assertSame(255, mb_strlen($files[2]));
        self::assertSame('bell_.json', $files[3]);
    }

    // ---- Error: entry level

    public function testFailedEntryViolationsAreCutToTwentyWithTheTotalSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $zip = ZipBuilder::build([
            'many.json' => $this->overlappingPanelFile(31),
            'few.json' => $this->overlappingPanelFile(4),
            'ok.json' => $this->panelFile(),
        ]);

        $report = $this->importZipOk($user, $zip);

        self::assertSame([1, 2], [$report['imported'], $report['failed']]);
        $many = $this->failed($report['results'][0]);
        self::assertCount(ArchiveImportEntry::MAX_REPORTED_VIOLATIONS, $many['violations']);
        self::assertSame(30, $many['violationCount']);
        self::assertSame('rail.overlap', $many['violations'][0]['code']);
        self::assertStringStartsWith('content.rails[0].elements[', $many['violations'][0]['propertyPath']);
        $few = $this->failed($report['results'][1]);
        self::assertCount(3, $few['violations']);
        self::assertSame(3, $few['violationCount']);
        self::assertSame(1, $this->panelCount(), 'The failed files left nothing behind.');
    }

    public function testFailedEntryOfTheArchiveLeavesNoPartialPanelError(): void
    {
        $user = $this->createVerifiedUser();

        $report = $this->importZipOk($user, ZipBuilder::build(['many.json' => $this->overlappingPanelFile(3)]));

        self::assertSame([0, 1], [$report['imported'], $report['failed']]);
        $this->assertNothingPersisted();
    }

    // ---- Error: archive level

    /** @return iterable<string, array{string}> */
    public static function notArchives(): iterable
    {
        yield 'text' => ['hello, this is not an archive'];
        yield 'json file' => [Fixtures::raw('valid/minimal.json')];
        yield 'zip signature only' => ["PK\x03\x04"];
        yield 'zeros' => [str_repeat("\0", 1024)];
    }

    #[DataProvider('notArchives')]
    public function testNotAZipError(string $body): void
    {
        $user = $this->createVerifiedUser();

        $violation = $this->archiveRefused($this->importZip($user, $body));

        self::assertSame('import.invalid_archive', $violation['code']);
        self::assertSame([], $violation['parameters']);
        $this->assertNothingPersisted();
    }

    public function testEmptyBodyError(): void
    {
        $user = $this->createVerifiedUser();

        $violation = $this->archiveRefused($this->importZip($user, ''));

        self::assertSame('import.invalid_archive', $violation['code']);
    }

    public function testTruncatedArchiveError(): void
    {
        $user = $this->createVerifiedUser();
        $zip = ZipBuilder::build(['a.json' => $this->panelFile(), 'b.json' => $this->panelFile('B')]);

        $violation = $this->archiveRefused($this->importZip($user, substr($zip, 0, (int) (\strlen($zip) / 2))));

        self::assertSame('import.invalid_archive', $violation['code']);
        $this->assertNothingPersisted();
    }

    public function testCorruptedEntryDataIsRefusedBeforeAnythingIsCreatedError(): void
    {
        $user = $this->createVerifiedUser();
        $zip = ZipBuilder::build([
            'a.json' => ['data' => $this->panelFile(), 'method' => \ZipArchive::CM_STORE],
            'b.json' => ['data' => $this->panelFile('B'), 'method' => \ZipArchive::CM_DEFLATE],
        ]);
        // damage the deflate stream of the second entry: its data starts after its local header
        $second = (int) strrpos($zip, "PK\x03\x04");
        $header = unpack('vnameLength/vextraLength', substr($zip, $second + 26, 4));
        self::assertIsArray($header);
        /** @var array{nameLength: int, extraLength: int} $header */
        $dataStart = $second + 30 + $header['nameLength'] + $header['extraLength'];
        $zip = substr_replace($zip, str_repeat("\xFF", 12), $dataStart, 12);

        $response = $this->importZip($user, $zip);

        $violation = $this->archiveRefused($response);
        self::assertSame('import.invalid_archive', $violation['code']);
        $this->assertNothingPersisted();
    }

    public function testArchiveWithoutAnyRecordError(): void
    {
        $user = $this->createVerifiedUser();

        $violation = $this->archiveRefused($this->importZip($user, ZipBuilder::EMPTY_ARCHIVE));

        self::assertSame('import.empty_archive', $violation['code']);
        self::assertSame([], $violation['parameters']);
    }

    /** @return iterable<string, array{array<string, string|array{data?: string, method?: int, symlink?: bool}>}> */
    public static function archivesWithoutPanelFiles(): iterable
    {
        yield 'only text' => [['readme.txt' => 'x', 'data.csv' => 'a,b']];
        yield 'only directories' => [['dir/' => '', 'dir/sub/' => '']];
        yield 'only macOS metadata' => [['__MACOSX/._a.json' => '{}', '__MACOSX/x/b.json' => '{}']];
        yield 'only hidden files' => [['.a.json' => '{}', '.git/b.json' => '{}', 'd/.c.json' => '{}']];
        yield 'only a symlink' => [['link.json' => ['data' => 'target', 'symlink' => true]]];
        yield 'json extension not at the end' => [['a.json.txt' => '{}', 'json' => '{}']];
    }

    /** @param array<string, string|array{data?: string, method?: int, symlink?: bool}> $entries */
    #[DataProvider('archivesWithoutPanelFiles')]
    public function testArchiveWithoutPanelFilesError(array $entries): void
    {
        $user = $this->createVerifiedUser();

        $violation = $this->archiveRefused($this->importZip($user, ZipBuilder::build($entries)));

        self::assertSame('import.empty_archive', $violation['code']);
        $this->assertNothingPersisted();
    }

    public function testBzip2PanelEntryIsRefusedError(): void
    {
        if (!\ZipArchive::isCompressionMethodSupported(\ZipArchive::CM_BZIP2)) {
            self::markTestSkipped('libzip has no bzip2 support.');
        }
        $user = $this->createVerifiedUser();
        $zip = ZipBuilder::build([
            'a.json' => $this->panelFile(),
            'b.json' => ['data' => str_repeat($this->panelFile('B'), 1), 'method' => \ZipArchive::CM_BZIP2],
        ]);

        $violation = $this->archiveRefused($this->importZip($user, $zip));

        self::assertSame('import.invalid_archive', $violation['code']);
        $this->assertNothingPersisted();
    }

    public function testMoreThanFiveHundredJsonEntriesError(): void
    {
        $user = $this->createVerifiedUser();
        $entries = [];
        for ($i = 0; $i <= PanelArchiveImporter::MAX_ENTRIES; ++$i) {
            $entries[\sprintf('f%03d.json', $i)] = $this->panelFile('P' . $i);
        }

        $violation = $this->archiveRefused($this->importZip($user, ZipBuilder::build($entries)));

        self::assertSame('import.too_many_files', $violation['code']);
        self::assertSame(['max' => 500], $violation['parameters']);
        $this->assertNothingPersisted();
    }

    public function testFiveHundredJsonEntriesAmongOtherRecordsAreAllowedSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $entries = [];
        for ($i = 0; $i < PanelArchiveImporter::MAX_ENTRIES; ++$i) {
            $entries[\sprintf('f%03d.json', $i)] = 'x'; // refused one by one, cheaply
        }
        for ($i = 0; $i < 300; ++$i) {
            $entries[\sprintf('skipped%03d.txt', $i)] = '';
            $entries[\sprintf('__MACOSX/._f%03d.json', $i)] = 'x';
        }

        $report = $this->importZipOk($user, ZipBuilder::build($entries));

        self::assertSame([0, 500], [$report['imported'], $report['failed']], 'Only the accepted entries count toward the 500.');
    }

    public function testMoreThanFiveThousandRecordsError(): void
    {
        $user = $this->createVerifiedUser();
        $entries = ['a.json' => $this->panelFile()];
        for ($i = 0; $i < PanelArchiveImporter::MAX_RECORDS; ++$i) {
            $entries[\sprintf('r%04d.txt', $i)] = '';
        }
        self::assertCount(PanelArchiveImporter::MAX_RECORDS + 1, $entries);

        $violation = $this->archiveRefused($this->importZip($user, ZipBuilder::build($entries)));

        self::assertSame('import.too_many_files', $violation['code']);
        self::assertSame(['max' => 500], $violation['parameters']);
        $this->assertNothingPersisted();
    }

    public function testExactlyFiveThousandRecordsPassTheRecordCheckSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $entries = [];
        for ($i = 0; $i < PanelArchiveImporter::MAX_RECORDS; ++$i) {
            $entries[\sprintf('r%04d.txt', $i)] = '';
        }

        $violation = $this->archiveRefused($this->importZip($user, ZipBuilder::build($entries)));

        self::assertSame('import.empty_archive', $violation['code'], 'Past the record check; no panel file in it.');
    }

    public function testEntryAboveSixMebibytesWhenUnpackedError(): void
    {
        $user = $this->createVerifiedUser();
        // a real bomb: a few KiB packed, 6 MiB + 1 byte unpacked
        $zip = ZipBuilder::build([
            'ok.json' => $this->panelFile(),
            'bomb.json' => str_repeat(' ', PanelArchiveImporter::MAX_ENTRY_BYTES + 1),
        ]);
        self::assertLessThan(64 * 1024, \strlen($zip));

        $violation = $this->archiveRefused($this->importZip($user, $zip));

        self::assertSame('import.archive_too_large', $violation['code']);
        self::assertSame(['max' => 6 * 1024 * 1024], $violation['parameters']);
        self::assertSame(0, $this->panelCount(), 'The limit is checked before the first panel is created.');
    }

    public function testEntryOfExactlySixMebibytesIsAllowedSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $json = $this->panelFile('Padded');
        $padded = $json . str_repeat(' ', PanelArchiveImporter::MAX_ENTRY_BYTES - \strlen($json));

        $report = $this->importZipOk($user, ZipBuilder::build(['padded.json' => $padded]));

        self::assertSame(1, $report['imported']);
    }

    public function testHeaderDeclaringMoreThanTheLimitError(): void
    {
        $user = $this->createVerifiedUser();
        $zip = ZipBuilder::withDeclaredSize(ZipBuilder::build(['a.json' => $this->panelFile()]), 7 * 1024 * 1024);

        $violation = $this->archiveRefused($this->importZip($user, $zip));

        self::assertSame('import.archive_too_large', $violation['code']);
        self::assertSame(['max' => 6 * 1024 * 1024], $violation['parameters']);
        self::assertSame(0, $this->panelCount());
    }

    public function testHeaderUnderstatingTheRealSizeCannotSmuggleABombError(): void
    {
        $user = $this->createVerifiedUser();
        $bomb = ZipBuilder::build(['bomb.json' => str_repeat(' ', PanelArchiveImporter::MAX_ENTRY_BYTES + 1024)]);
        $zip = ZipBuilder::withDeclaredSize($bomb, 100);

        $violation = $this->archiveRefused($this->importZip($user, $zip));

        self::assertSame('import.archive_too_large', $violation['code'], 'libzip reads past the declared 100 bytes; the real bytes are counted.');
        self::assertSame(['max' => 6 * 1024 * 1024], $violation['parameters']);
        self::assertSame(0, $this->panelCount());
    }

    public function testTotalAbove200MebibytesWhenUnpackedError(): void
    {
        $user = $this->createVerifiedUser();
        $entry = str_repeat(' ', PanelArchiveImporter::MAX_ENTRY_BYTES);
        $entries = [];
        for ($i = 0; $i < 35; ++$i) { // 35 x 6 MiB = 210 MiB, a few hundred KiB packed
            $entries[\sprintf('big%02d.json', $i)] = $entry;
        }
        $zip = ZipBuilder::build($entries);
        self::assertLessThan(5 * 1024 * 1024, \strlen($zip));

        $violation = $this->archiveRefused($this->importZip($user, $zip));

        self::assertSame('import.archive_too_large', $violation['code']);
        self::assertSame(['max' => 200 * 1024 * 1024], $violation['parameters']);
        self::assertSame(0, $this->panelCount());
    }

    public function testSkippedEntriesDoNotCountTowardTheTotalSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $big = str_repeat(' ', PanelArchiveImporter::MAX_ENTRY_BYTES);
        $entries = ['ok.json' => $this->panelFile()];
        for ($i = 0; $i < 40; ++$i) { // 240 MiB of entries the filter ignores
            $entries[\sprintf('__MACOSX/big%02d.json', $i)] = $big;
        }

        $report = $this->importZipOk($user, ZipBuilder::build($entries));

        self::assertSame(1, $report['imported']);
    }

    // ---- Budget

    public function testZeroBudgetReportsEveryEntryNotProcessedError(): void
    {
        $user = $this->createVerifiedUser();
        $container = static::getContainer();
        $importer = new PanelArchiveImporter(
            $container->get(\App\Panel\Exchange\PanelFileImporter::class),
            $container->get(\App\Panel\ShortCircuitChecker::class),
            $this->em(),
            $container->get('doctrine'),
            new ExchangeTempDir(),
            $container->get('logger'),
            budgetSeconds: 0,
        );
        $stream = fopen('php://memory', 'w+b');
        self::assertNotFalse($stream);
        fwrite($stream, ZipBuilder::build(['a.json' => $this->panelFile('A'), 'b.json' => $this->panelFile('B')]));
        rewind($stream);

        $entries = $importer->import($this->reloadUser($user), $stream, '(імпорт)');

        self::assertSame(['a.json', 'b.json'], array_map(static fn(ArchiveImportEntry $e): string => $e->file, $entries));
        foreach ($entries as $entry) {
            self::assertFalse($entry->isImported());
            self::assertSame(1, $entry->violationCount);
            self::assertSame('import.not_processed', $entry->violations[0]->code);
        }
        self::assertSame(0, $this->panelCount());
    }

    public function testDefaultBudgetImportsEverythingThroughTheServiceSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $importer = static::getContainer()->get(PanelArchiveImporter::class);
        self::assertInstanceOf(PanelArchiveImporter::class, $importer);
        $stream = fopen('php://memory', 'w+b');
        self::assertNotFalse($stream);
        fwrite($stream, ZipBuilder::build(['a.json' => $this->panelFile('A'), 'b.json' => $this->panelFile('A')]));
        rewind($stream);

        $entries = $importer->import($this->reloadUser($user), $stream, '(імпорт)');

        self::assertSame(['A', 'A (імпорт)'], array_map(static fn(ArchiveImportEntry $e): ?string => $e->panelName, $entries));
        self::assertSame(90, PanelArchiveImporter::WALL_CLOCK_BUDGET_SECONDS);
    }

    // ---- Housekeeping

    public function testNothingStaysInTheScratchDirectoryError(): void
    {
        $user = $this->createVerifiedUser();
        $before = $this->exchangeTempFiles();

        $this->importZipOk($user, ZipBuilder::build(['a.json' => $this->panelFile()]));
        $this->importZip($user, 'not a zip');
        $this->importZip($user, ZipBuilder::build(['a.txt' => 'x']));

        self::assertSame($before, $this->exchangeTempFiles());
    }

    public function testUnauthenticatedArchiveImportError(): void
    {
        $response = $this->importZip(null, ZipBuilder::build(['a.json' => $this->panelFile()]));

        self::assertSame(401, $response->getStatusCode());
        self::assertSame(0, $this->panelCount());
    }

    /**
     * @param Report $report
     *
     * @return list<string>
     */
    private function names(array $report): array
    {
        $names = [];
        foreach ($report['results'] as $result) {
            $names[] = $this->imported($result)['panel']['name'];
        }

        return $names;
    }

    /**
     * @param Report $report
     *
     * @return list<string>
     */
    private function knownNames(array $report): array
    {
        $names = [];
        foreach ($report['results'] as $result) {
            if ('imported' === $result['status']) {
                $names[] = $this->imported($result)['panel']['name'];
            }
        }

        return $names;
    }
}
