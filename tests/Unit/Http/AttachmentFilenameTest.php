<?php

declare(strict_types=1);

namespace App\Tests\Unit\Http;

use App\Http\AttachmentFilename;
use App\Panel\Exchange\ExportFilename;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\String\Slugger\AsciiSlugger;

#[CoversClass(AttachmentFilename::class)]
#[CoversClass(ExportFilename::class)]
final class AttachmentFilenameTest extends TestCase
{
    private function disposition(string $title, string $suffix = '.json'): string
    {
        return new AttachmentFilename(new AsciiSlugger())->disposition($title, $suffix);
    }

    public function testAsciiTitleSuccess(): void
    {
        self::assertSame("attachment; filename=Main-panel.json; filename*=utf-8''Main%20panel.json", $this->disposition('Main panel'));
    }

    public function testCyrillicTitleHasAnEncodedNameAndAnAsciiFallbackSuccess(): void
    {
        $header = $this->disposition('Щит №1 (імпорт)');

        self::assertStringContainsString("filename*=utf-8''" . rawurlencode('Щит №1 (імпорт).json'), $header);
        $fallback = [];
        self::assertSame(1, preg_match('/^attachment; filename="?([^";]+)"?;/', $header, $fallback));
        self::assertMatchesRegularExpression('/^[\x20-\x7e]+\.json$/', $fallback[1] ?? '');
        self::assertNotSame('.json', $fallback[1] ?? '');
        self::assertStringNotContainsString('%', $fallback[1] ?? '');
    }

    public function testSuffixIsAppendedToBothNamesSuccess(): void
    {
        $header = $this->disposition('щит 1', '_28-11-2026_23-54.pdf');

        self::assertSame("attachment; filename=sit-1_28-11-2026_23-54.pdf; filename*=utf-8''" . rawurlencode('щит 1_28-11-2026_23-54.pdf'), $header);
    }

    public function testExportFilenameAddsTheJsonExtensionSuccess(): void
    {
        $header = new ExportFilename(new AsciiSlugger())->disposition('Щит №1');

        self::assertSame("attachment; filename=Sit-No1.json; filename*=utf-8''" . rawurlencode('Щит №1.json'), $header);
    }

    public function testLongTitleIsCutToOneHundredCharactersSuccess(): void
    {
        $ascii = $this->disposition(str_repeat('a', 300));
        $multibyte = $this->disposition(str_repeat('щ', 150));

        self::assertStringContainsString(str_repeat('a', 100) . '.json', $ascii);
        self::assertStringNotContainsString(str_repeat('a', 101), $ascii);
        self::assertStringContainsString("filename*=utf-8''" . rawurlencode(str_repeat('щ', 100) . '.json'), $multibyte);
        self::assertStringNotContainsString(rawurlencode(str_repeat('щ', 101)), $multibyte);
    }

    /** @return iterable<string, array{string}> */
    public static function hostileTitles(): iterable
    {
        yield 'CRLF header injection' => ["a\r\nSet-Cookie: x=1"];
        yield 'LF only' => ["a\nX-Evil: 1"];
        yield 'CR only' => ["a\rX-Evil: 1"];
        yield 'double quotes' => ['a"b"c'];
        yield 'closing quote and a new parameter' => ['a"; filename="evil.exe'];
        yield 'backslashes and slashes' => ['..\\..//etc/passwd'];
        yield 'NUL and bell' => ["a\x00b\x07c"];
        yield 'DEL' => ["a\x7fb"];
        yield 'C1 control (NEL)' => ["a\u{85}b"];
        yield 'percent' => ['100%'];
        yield 'percent-encoded CRLF' => ['a%0d%0aX-Evil: 1'];
        yield 'semicolons' => ['a; filename=evil.exe'];
        yield 'only controls' => ["\x00\x01\x02"];
    }

    #[DataProvider('hostileTitles')]
    public function testHostileTitleCannotBreakTheHeaderError(string $title): void
    {
        $header = $this->disposition($title);

        self::assertDoesNotMatchRegularExpression('/[\x00-\x08\x0a-\x1f\x7f]/', $header, 'No control character (the header holds no newline).');
        self::assertStringNotContainsString("\u{85}", $header);
        self::assertStringStartsWith('attachment; filename=', $header);
        self::assertSame(1, substr_count($header, 'filename*='), 'One extended filename only.');
        self::assertSame(1, substr_count($header, 'filename='), 'One plain filename only.');
        self::assertStringNotContainsString('/', explode('; filename*=', $header)[0]);
        self::assertStringNotContainsString('\\', $header);
        self::assertStringEndsWith('.json', $header);
    }

    public function testCrlfAndQuotesAreReplacedNotCarriedOverError(): void
    {
        $header = $this->disposition("a\r\nb\"c");

        self::assertStringContainsString("filename*=utf-8''a_b_c.json", $header);
    }

    public function testEmptyOrBlankTitleFallsBackToPanelError(): void
    {
        foreach (['', '   '] as $title) {
            self::assertSame('attachment; filename=panel.json', $this->disposition($title), 'Title "' . addcslashes($title, "\t") . '".');
        }
    }

    public function testControlCharactersBecomeAnUnderscoreError(): void
    {
        self::assertSame("attachment; filename=panel.json; filename*=utf-8''_.json", $this->disposition("\t "));
    }

    public function testTitleWithoutAnAsciiSlugGetsTheDefaultFallbackError(): void
    {
        $header = $this->disposition('...');

        self::assertMatchesRegularExpression('/^attachment; filename=("?)panel\.json\1; filename\*=/', $header);
    }
}
