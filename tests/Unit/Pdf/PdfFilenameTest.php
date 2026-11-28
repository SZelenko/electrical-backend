<?php

declare(strict_types=1);

namespace App\Tests\Unit\Pdf;

use App\Pdf\PdfFilename;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\String\Slugger\AsciiSlugger;

#[CoversClass(PdfFilename::class)]
final class PdfFilenameTest extends TestCase
{
    private function disposition(string $name, string $at = '2026-11-28 23:54:00'): string
    {
        return new PdfFilename(new AsciiSlugger())->disposition($name, new \DateTimeImmutable($at, new \DateTimeZone('UTC')));
    }

    public function testAsciiNameSuccess(): void
    {
        self::assertSame("attachment; filename=Main-panel_28-11-2026_23-54.pdf; filename*=utf-8''Main%20panel_28-11-2026_23-54.pdf", $this->disposition('Main panel'));
    }

    public function testCyrillicNameHasAnAsciiFallbackAndAnEncodedNameSuccess(): void
    {
        $header = $this->disposition('Щиток №1');

        self::assertStringStartsWith('attachment; filename=', $header);
        self::assertStringContainsString("filename*=utf-8''" . rawurlencode('Щиток №1_28-11-2026_23-54.pdf'), $header);
        $fallback = [];
        self::assertSame(1, preg_match('/^attachment; filename="?([^";]+)"?;/', $header, $fallback));
        $name = $fallback[1] ?? '';
        self::assertMatchesRegularExpression('/^[\x20-\x7e]+_28-11-2026_23-54\.pdf$/', $name);
        self::assertNotSame('_28-11-2026_23-54.pdf', $name);
        self::assertStringNotContainsString('%', $name, 'The fallback must not contain a percent sign.');
    }

    /** @return iterable<string, array{string}> */
    public static function hostileNames(): iterable
    {
        yield 'CRLF injection' => ["a\r\nSet-Cookie: x=1"];
        yield 'quotes' => ['a"b"c'];
        yield 'slashes' => ['..\\..//etc/passwd'];
        yield 'control chars' => ["a\x00b\x07c"];
        yield 'percent' => ['100%'];
        yield 'semicolons' => ['a; filename=evil.exe'];
    }

    #[DataProvider('hostileNames')]
    public function testHostileNameCannotBreakTheHeaderError(string $name): void
    {
        $header = $this->disposition($name);

        self::assertStringNotContainsString("\r", $header);
        self::assertStringNotContainsString("\n", $header);
        self::assertStringNotContainsString("\0", $header);
        self::assertStringNotContainsString('/', explode('; filename*=', $header)[0]);
        self::assertStringStartsWith('attachment; filename=', $header);
        self::assertSame(1, substr_count($header, 'filename*='), 'One extended filename only.');
    }

    public function testEmptyOrUnusableNameFallsBackToPanelError(): void
    {
        foreach (['', '   '] as $name) {
            $header = $this->disposition($name);
            self::assertStringContainsString('.pdf', $header);
            self::assertMatchesRegularExpression('/^attachment; filename=panel_28-11-2026_23-54\.pdf$/', $header, "Name \"$name\".");
        }
    }

    public function testControlCharactersOnlyBecomeAnUnderscoreError(): void
    {
        self::assertSame("attachment; filename=panel_28-11-2026_23-54.pdf; filename*=utf-8''__28-11-2026_23-54.pdf", $this->disposition("\x00\x01"));
    }

    public function testNameWithoutAnAsciiSlugGetsTheDefaultFallbackError(): void
    {
        // Only punctuation: the slug is empty, so the ASCII fallback is "panel.pdf".
        $header = $this->disposition('...');

        self::assertMatchesRegularExpression('/^attachment; filename=("?)panel_28-11-2026_23-54\.pdf\1; filename\*=/', $header);
    }

    public function testLongNameIsCutToOneHundredCharactersSuccess(): void
    {
        $header = $this->disposition(str_repeat('a', 300));

        self::assertStringContainsString(str_repeat('a', 100) . '_28-11-2026_23-54.pdf', $header);
        self::assertStringNotContainsString(str_repeat('a', 101), $header);
    }

    public function testLongMultibyteNameIsCutByCharactersNotBytesSuccess(): void
    {
        $header = $this->disposition(str_repeat('щ', 150));

        self::assertStringContainsString("filename*=utf-8''" . rawurlencode(str_repeat('щ', 100) . '_28-11-2026_23-54.pdf'), $header);
    }

    public function testExactExampleSuccess(): void
    {
        self::assertSame(
            "attachment; filename=sit-1_28-11-2026_23-54.pdf; filename*=utf-8''" . rawurlencode('щит 1_28-11-2026_23-54.pdf'),
            $this->disposition('щит 1'),
        );
    }

    public function testDateIsFormattedInTheGivenZoneAcrossMidnightSuccess(): void
    {
        $at = new \DateTimeImmutable('2026-12-31 22:30:00 UTC')->setTimezone(new \DateTimeZone('Europe/Kyiv'));

        $header = new PdfFilename(new AsciiSlugger())->disposition('Main', $at);

        self::assertSame("attachment; filename=Main_01-01-2027_00-30.pdf", $header);
    }

    public function testHostileNameKeepsTheDateSuffixError(): void
    {
        $header = $this->disposition("a/b\\\"c%\r\n");

        self::assertStringContainsString("filename*=utf-8''a_b_c_", $header);
        self::assertStringContainsString('_28-11-2026_23-54.pdf', $header);
    }
}
