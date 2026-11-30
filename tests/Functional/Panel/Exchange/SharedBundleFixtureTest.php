<?php

declare(strict_types=1);

namespace App\Tests\Functional\Panel\Exchange;

use App\Tests\Support\PanelExchangeFixtures as Fixtures;

/** `shared/fixtures/panel-exchange/bundle/sample.zip`, the archive the Java tests read too. */
final class SharedBundleFixtureTest extends ArchiveApiTestCase
{
    private const string SAMPLE = 'bundle/sample.zip';

    public function testSampleBundleImportsSuccess(): void
    {
        $user = $this->createVerifiedUser();

        $report = $this->importZipOk($user, Fixtures::raw(self::SAMPLE));

        self::assertSame([3, 0], [$report['imported'], $report['failed']]);
        self::assertSame(['Щит 1.json', 'Гараж.json', 'Full panel.json'], array_column($report['results'], 'file'));
        $results = array_map($this->imported(...), $report['results']);
        self::assertSame(['Щит 1', 'Гараж', 'Full panel'], array_map(static fn(array $r): string => $r['panel']['name'], $results));
        self::assertSame([0, 1, 0], array_map(static fn(array $r): int => $r['panel']['shortCircuitCount'], $results));
        self::assertSame(3, $this->panelCount());
    }

    public function testSampleBundleImportedTwiceGetsTheSuffixSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $this->importZipOk($user, Fixtures::raw(self::SAMPLE));
        // the limiter allows three archives per ten minutes

        $report = $this->importZipOk($user, Fixtures::raw(self::SAMPLE));

        $results = array_map($this->imported(...), $report['results']);
        self::assertSame(['Щит 1 (імпорт)', 'Гараж (імпорт)', 'Full panel (імпорт)'], array_map(static fn(array $r): string => $r['panel']['name'], $results));
    }

    public function testSampleBundleHoldsTheDocumentedEntriesSuccess(): void
    {
        $zip = $this->openZip(Fixtures::raw(self::SAMPLE));

        self::assertSame(
            ['Щит 1.json', 'підвал/Гараж.json', 'Full panel.json', '__MACOSX/._Щит 1.json', '__MACOSX/підвал/._Гараж.json', 'readme.txt'],
            $this->entryNames($zip),
        );
        foreach (['Щит 1.json', 'підвал/Гараж.json', 'Full panel.json'] as $name) {
            $file = $this->decode((string) $zip->getFromName($name));
            self::assertSame(1, $file->get('formatVersion'), $name);
        }
    }

    public function testBrokenCopyOfTheSampleIsRefusedError(): void
    {
        $user = $this->createVerifiedUser();
        $bytes = Fixtures::raw(self::SAMPLE);

        $violation = $this->archiveRefused($this->importZip($user, substr($bytes, 0, 2000)));

        self::assertSame('import.invalid_archive', $violation['code']);
        $this->assertNothingPersisted();
    }
}
