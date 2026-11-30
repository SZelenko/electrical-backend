<?php

declare(strict_types=1);

namespace App\Tests\Functional\Panel\Exchange;

use App\Auth\AuthError;
use App\Panel\Exchange\PanelArchiveExporter;
use App\Tests\Support\PanelContentBuilder as B;
use App\Tests\Support\PanelExchangeFixtures as Fixtures;
use App\Tests\Support\PanelFileDoc;
use Symfony\Component\Clock\Clock;

/** GET /panels/export: all the caller's active panels as one ZIP of panel files. */
final class ExportAllPanelsTest extends ArchiveApiTestCase
{
    // ---- Success

    public function testExportAllSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $one = $this->createPanel($user, 'Щит 1');
        $two = $this->createPanel($user, 'Кухня');
        $this->saveContent($user, $two['id'], B::sample());

        $response = $this->exportAll($user);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        $bytes = $response->getContent();
        $zip = $this->openZip($bytes);
        self::assertEqualsCanonicalizing(['Щит 1.json', 'Кухня.json'], $this->entryNames($zip));
        // every entry is exactly the single export of its panel
        self::assertSame($this->exportOk($user, $one['id']), $zip->getFromName('Щит 1.json'));
        self::assertSame($this->exportOk($user, $two['id']), $zip->getFromName('Кухня.json'));
        $file = $this->decode((string) $zip->getFromName('Кухня.json'));
        self::assertSame($two['id'], $file->get('id'));
        self::assertSame(1, $file->get('formatVersion'));
        self::assertFalse($file->has('trashedAt'));
    }

    public function testResponseHeadersSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $this->createPanel($user, 'Один');
        $this->createPanel($user, 'Два');

        $response = $this->exportAll($user);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        $headers = $response->getHeaders();
        self::assertSame('application/zip', $headers['content-type'][0]);
        self::assertSame(
            \sprintf('attachment; filename="electrical-panels-%s.zip"', Clock::get()->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d')),
            $headers['content-disposition'][0],
        );
        self::assertSame((string) \strlen($response->getContent()), $headers['content-length'][0]);
        self::assertSame('0', $headers['x-panels-skipped'][0]);
        self::assertStringContainsString('no-store', $headers['cache-control'][0]);
        self::assertSame('nosniff', $headers['x-content-type-options'][0]);
        self::assertContains('x-panels-skipped', array_map('trim', explode(',', strtolower($headers['access-control-expose-headers'][0] ?? ''))), 'The SPA can read the skipped count.');
    }

    public function testOnlyOwnActivePanelsAreExportedSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $other = $this->createVerifiedUser();
        $mine = $this->createPanel($user, 'Мій');
        $trashed = $this->createPanel($user, 'У кошику');
        $this->createPanel($other, 'Чужий');
        $this->panelApi('DELETE', '/panels/' . $trashed['id'], $user);

        [$zip] = $this->exportAllOk($user);

        self::assertSame(['Мій.json'], $this->entryNames($zip));
        self::assertSame($mine['id'], $this->decode((string) $zip->getFromIndex(0))->get('id'));
        self::assertNotNull($this->panelRow($trashed['id']), 'The trash is untouched.');
        self::assertNotNull($this->panelRow($trashed['id'])->deletedAt);
    }

    public function testPanelsOnTheOldLayoutAreSkippedAndCountedSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $this->createPanel($user, 'Новий');
        $old1 = $this->createPanel($user, 'Старий 1');
        $old2 = $this->createPanel($user, 'Старий 2');
        $this->setLayoutVersion($old1['id'], 1);
        $this->setLayoutVersion($old2['id'], 1);

        $response = $this->exportAll($user);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertSame('2', $response->getHeaders()['x-panels-skipped'][0]);
        self::assertSame(['Новий.json'], $this->entryNames($this->openZip($response->getContent())));
    }

    public function testTrashedOldLayoutPanelIsNotCountedAsSkippedSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $this->createPanel($user, 'Новий');
        $old = $this->createPanel($user, 'Старий');
        $this->setLayoutVersion($old['id'], 1);
        $this->panelApi('DELETE', '/panels/' . $old['id'], $user);

        $response = $this->exportAll($user);

        self::assertSame('0', $response->getHeaders()['x-panels-skipped'][0]);
    }

    public function testEntryNamesAreSanitisedAndDeduplicatedSuccess(): void
    {
        $user = $this->createVerifiedUser();
        // three different panel names, one entry stem; and a reserved name, a dotted name
        foreach (['a/b', 'a:b', 'a_b', 'CON', '.hidden', 'Щит?'] as $name) {
            $this->createPanel($user, $name);
        }

        [$zip] = $this->exportAllOk($user);

        self::assertEqualsCanonicalizing(
            ['a_b.json', 'a_b (2).json', 'a_b (3).json', '_CON.json', '_hidden.json', 'Щит_.json'],
            $this->entryNames($zip),
        );
        foreach ($this->entryNames($zip) as $name) {
            self::assertStringNotContainsString('/', $name, 'Entries are at the archive root.');
        }
    }

    public function testEntryNamesCarryTheUtf8FlagSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $this->createPanel($user, 'Щит 1');

        $response = $this->exportAll($user);

        $bytes = $response->getContent();
        $central = strpos($bytes, "PK\x01\x02");
        self::assertNotFalse($central);
        $flags = unpack('v', substr($bytes, $central + 8, 2));
        self::assertIsArray($flags);
        $flag = $flags[1];
        self::assertIsInt($flag);
        self::assertSame(0x800, $flag & 0x800, 'The general purpose bit 11 (UTF-8 names) is set.');
        self::assertStringContainsString('Щит 1.json', substr($bytes, $central + 46, 40));
    }

    public function testLongNameIsCutInTheEntryNameSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $this->createPanel($user, str_repeat('щ', 100));

        [$zip] = $this->exportAllOk($user);

        $names = $this->entryNames($zip);
        self::assertCount(1, $names);
        self::assertLessThanOrEqual(200 + 5, \strlen($names[0]));
        self::assertSame(str_repeat('щ', 100) . '.json', $names[0], '100 two-byte letters are exactly 200 bytes.');
    }

    public function testNothingStaysInTheScratchDirectorySuccess(): void
    {
        $user = $this->createVerifiedUser();
        $this->createPanel($user, 'Один');
        $this->createPanel($user, 'Два');
        $before = $this->exchangeTempFiles();

        $this->exportAllOk($user);
        $this->exportAll($this->createVerifiedUser()); // 422

        self::assertSame($before, $this->exchangeTempFiles());
    }

    public function testServiceStreamsTheSameBytesSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'Сервіс');
        $old = $this->createPanel($user, 'Старий');
        $this->setLayoutVersion($old['id'], 1);
        $exporter = static::getContainer()->get(PanelArchiveExporter::class);
        self::assertInstanceOf(PanelArchiveExporter::class, $exporter);

        $export = $exporter->export($this->reloadUser($user));
        ob_start();
        $export->send();
        $bytes = (string) ob_get_clean();

        self::assertSame(1, $export->exported);
        self::assertSame(1, $export->skipped);
        self::assertSame(\strlen($bytes), $export->size);
        self::assertSame(['Сервіс.json'], $this->entryNames($this->openZip($bytes)));
        self::assertSame($panel['id'], $this->decode((string) $this->openZip($bytes)->getFromIndex(0))->get('id'));
        self::assertSame([], array_filter($this->exchangeTempFiles(), static fn(string $f): bool => str_contains($f, 'panel')), 'The temporary files are gone once the handle is returned.');
    }

    public function testBundleRoundTripsThroughImportSuccess(): void
    {
        $owner = $this->createVerifiedUser();
        $target = $this->createVerifiedUser();
        // panels of every kind, through the single import of the shared fixtures, plus a web-built one
        $fixtures = [];
        foreach (Fixtures::validFiles() as $fixture) {
            $fixtures[$fixture] = $this->importOk($owner, Fixtures::raw($fixture));
        }
        $web = $this->createPanel($owner, 'Веб щит');
        $fixtures['web'] = $this->saveContent($owner, $web['id'], B::sample());

        [$zip, $bytes] = $this->exportAllOk($owner);
        $report = $this->importZipOk($target, $bytes);

        self::assertSame(\count($fixtures), $report['imported']);
        self::assertSame(0, $report['failed']);
        self::assertSame(\count($fixtures), $zip->numFiles);
        $imported = [];
        foreach ($report['results'] as $result) {
            self::assertSame('imported', $result['status']);
            $result = $this->imported($result);
            $imported[$result['panel']['name']] = $this->panelBody($this->panelApi('GET', '/panels/' . $result['panel']['id'], $target));
            self::assertSame(self::stem($result['panel']['name']) . '.json', $result['file'], 'The entry is named after the panel.');
        }
        foreach ($fixtures as $original) {
            self::assertArrayHasKey($original['name'], $imported, 'The panel keeps its name for a user who has none like it.');
            $copy = $imported[$original['name']];
            self::assertSame(Fixtures::withoutIds($original['content']), Fixtures::withoutIds($copy['content']));
            self::assertNotSame($original['id'], $copy['id']);
            self::assertSame([], array_intersect(Fixtures::idsIn($original['content']), Fixtures::idsIn($copy['content'])));
            self::assertSame(\count($original['shortCircuits']), \count($copy['shortCircuits']));
        }
    }

    public function testBundleImportedBackIntoTheSameAccountGetsSuffixesSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $this->createPanel($user, 'Щит');
        $this->createPanel($user, 'Кухня');
        [, $bytes] = $this->exportAllOk($user);

        $report = $this->importZipOk($user, $bytes);

        $names = array_map(fn(array $r): string => $this->imported($r)['panel']['name'], $report['results']);
        self::assertEqualsCanonicalizing(['Щит (імпорт)', 'Кухня (імпорт)'], $names);
        self::assertSame(4, $this->panelCount());
    }

    public function testExportedPanelsAreUntouchedSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'Незмінний');
        $before = $this->storedVersion($panel['id']);

        $this->exportAllOk($user);

        self::assertSame($before, $this->storedVersion($panel['id']));
        self::assertSame(1, $this->panelCount());
    }

    // ---- Error

    public function testNoPanelsError(): void
    {
        $user = $this->createVerifiedUser();

        $violation = $this->archiveRefused($this->exportAll($user));

        self::assertSame('export.nothing_to_export', $violation['code']);
        self::assertSame([], $violation['parameters']);
    }

    public function testOnlyTrashedPanelsError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'У кошику');
        $this->panelApi('DELETE', '/panels/' . $panel['id'], $user);

        $violation = $this->archiveRefused($this->exportAll($user));

        self::assertSame('export.nothing_to_export', $violation['code']);
    }

    public function testOnlyOldLayoutPanelsError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'Старий');
        $this->setLayoutVersion($panel['id'], 1);

        $violation = $this->archiveRefused($this->exportAll($user));

        self::assertSame('export.nothing_to_export', $violation['code']);
    }

    public function testOnlyOtherUsersPanelsError(): void
    {
        $user = $this->createVerifiedUser();
        $this->createPanel($this->createVerifiedUser(), 'Чужий');

        $violation = $this->archiveRefused($this->exportAll($user));

        self::assertSame('export.nothing_to_export', $violation['code']);
    }

    public function testUnauthenticatedExportError(): void
    {
        $this->createPanel($this->createVerifiedUser(), 'Чужий');

        $response = $this->exportAll(null);

        self::assertSame(401, $response->getStatusCode());
    }

    public function testExportAllIsRateLimitedError(): void
    {
        $user = $this->createVerifiedUser();
        $this->createPanel($user, 'Щит');
        foreach ([1, 2, 3, 4, 5] as $_) {
            self::assertSame(200, $this->exportAll($user)->getStatusCode());
        }

        $response = $this->exportAll($user);

        $this->assertProblem($response, AuthError::RateLimited);
        self::assertGreaterThan(0, (int) ($response->getHeaders(false)['retry-after'][0] ?? 0));
    }

    public function testLimiterIsPerUserAndNotSharedWithSingleExportSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $other = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'Щит');
        $this->createPanel($other, 'Інший');
        $this->exhaustLimiter($user, 'panel_export_all_user', 5);

        self::assertSame(429, $this->exportAll($user)->getStatusCode());
        self::assertSame(200, $this->exportAll($other)->getStatusCode(), 'Another user is not limited.');
        self::assertSame(200, $this->exportFile($user, $panel['id'])->getStatusCode(), 'The single export has its own limiter.');
    }

    public function testExportedFileHasTheContentOfTheFixtureSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $this->importOk($user, Fixtures::raw('valid/full.json'));

        [$zip] = $this->exportAllOk($user);

        $file = $this->decode((string) $zip->getFromIndex(0));
        self::assertSame(
            Fixtures::withoutIds(PanelFileDoc::fixture('valid/full.json')->get('content')),
            Fixtures::withoutIds($file->get('content')),
        );
    }

    /** The stem of the shared rules for the names of the fixtures (only `:` needs the replacement here). */
    private static function stem(string $name): string
    {
        return str_replace(':', '_', $name);
    }
}
