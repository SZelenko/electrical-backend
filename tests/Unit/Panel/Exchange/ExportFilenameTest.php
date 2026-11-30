<?php

declare(strict_types=1);

namespace App\Tests\Unit\Panel\Exchange;

use App\Panel\Exchange\ExportFilename;
use App\Tests\Support\PanelExchangeFixtures as Fixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\String\Slugger\AsciiSlugger;

/** The bundle entry names, against the cases shared with the Java edition (`entry-names.json`). */
final class ExportFilenameTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function sharedCases(): iterable
    {
        /** @var list<array{name: string, entry: string}> $cases */
        $cases = Fixtures::decode('entry-names.json')['cases'];
        foreach ($cases as $i => $case) {
            yield $i . ' ' . json_encode($case['name'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) => [$case['name'], $case['entry']];
        }
    }

    /** @return iterable<string, array{list<string>, list<string>}> */
    public static function sharedBundles(): iterable
    {
        /** @var list<array{names: list<string>, entries: list<string>}> $bundles */
        $bundles = Fixtures::decode('entry-names.json')['dedup'];
        foreach ($bundles as $i => $bundle) {
            yield $i . ' ' . json_encode($bundle['names'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) => [$bundle['names'], $bundle['entries']];
        }
    }

    #[DataProvider('sharedCases')]
    public function testEntryStemMatchesTheSharedCasesSuccess(string $name, string $entry): void
    {
        $stem = $this->filenames()->entryStem($name);

        self::assertSame($entry, $stem . '.json');
    }

    #[DataProvider('sharedCases')]
    public function testUniqueEntryNameOfAFirstPanelMatchesTheSharedCasesSuccess(string $name, string $entry): void
    {
        $used = [];

        self::assertSame($entry, $this->filenames()->uniqueEntryName($name, $used));
    }

    /**
     * @param list<string> $names
     * @param list<string> $entries
     */
    #[DataProvider('sharedBundles')]
    public function testUniqueEntryNameDeduplicatesLikeTheSharedBundlesSuccess(array $names, array $entries): void
    {
        $used = [];
        $actual = [];
        foreach ($names as $name) {
            $actual[] = $this->filenames()->uniqueEntryName($name, $used);
        }

        self::assertSame($entries, $actual);
        self::assertCount(\count($entries), array_unique(array_map(static fn(string $e): string => mb_strtolower($e, 'UTF-8'), $actual)), 'No two entries collide ignoring case.');
    }

    public function testEntryStemIsNeverEmptyAndNeverHiddenSuccess(): void
    {
        foreach (['', ' ', '...', '   .  ', "\u{0000}"] as $name) {
            $stem = $this->filenames()->entryStem($name);
            self::assertNotSame('', $stem, json_encode($name, JSON_THROW_ON_ERROR));
            self::assertStringNotContainsString('/', $stem);
        }
    }

    public function testEntryStemIsCutOnACodePointBoundaryError(): void
    {
        // 150 two-byte letters = 300 bytes: the cut at 200 bytes must not split a character.
        $stem = $this->filenames()->entryStem(str_repeat('щ', 150));

        self::assertTrue(mb_check_encoding($stem, 'UTF-8'));
        self::assertSame(200, \strlen($stem));
        self::assertSame(100, mb_strlen($stem));
    }

    public function testEntryStemCutAtThreeByteBoundaryDropsThePartialCharacterError(): void
    {
        // 'a' + 100 x 3-byte characters: 200 bytes would end inside the 67th character.
        $stem = $this->filenames()->entryStem('a' . str_repeat('€', 100));

        self::assertTrue(mb_check_encoding($stem, 'UTF-8'));
        self::assertLessThanOrEqual(200, \strlen($stem));
        self::assertSame(1 + 66 * 3, \strlen($stem));
    }

    public function testDispositionOfTheSingleExportKeepsItsOwnRulesSuccess(): void
    {
        $header = $this->filenames()->disposition('Щит №1');

        self::assertStringStartsWith('attachment;', $header);
        self::assertStringContainsString("filename*=utf-8''", $header);
        self::assertStringContainsString('.json', $header);
    }

    private function filenames(): ExportFilename
    {
        return new ExportFilename(new AsciiSlugger());
    }
}
