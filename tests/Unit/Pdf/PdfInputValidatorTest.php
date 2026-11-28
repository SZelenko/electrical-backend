<?php

declare(strict_types=1);

namespace App\Tests\Unit\Pdf;

use App\ApiResource\Panel\ExportPdfInput;
use App\ApiResource\Panel\PdfTable;
use App\ApiResource\Panel\PdfTableSection;
use App\Panel\PanelValidationException;
use App\Panel\Violation;
use App\Pdf\PageOrientation;
use App\Pdf\PaperSize;
use App\Pdf\PdfInputValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(PdfInputValidator::class)]
final class PdfInputValidatorTest extends TestCase
{
    /** @param list<PdfTableSection> $sections */
    private static function input(string $timeZone = 'Europe/Kyiv', string $title = 'Table', array $sections = []): ExportPdfInput
    {
        return new ExportPdfInput(1, PaperSize::A4, PageOrientation::Portrait, $timeZone, '<svg/>', new PdfTable($title, $sections));
    }

    /** @return list<Violation> */
    private function violationsOf(ExportPdfInput $input): array
    {
        try {
            new PdfInputValidator()->validate($input);
        } catch (PanelValidationException $e) {
            return $e->violations;
        }

        return [];
    }

    /** @return list<array{string, string, array<string, scalar>}> */
    private function summary(ExportPdfInput $input): array
    {
        return array_map(
            static fn(Violation $v): array => [$v->propertyPath, $v->code, $v->parameters],
            $this->violationsOf($input),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function goodZones(): iterable
    {
        yield 'Kyiv' => ['Europe/Kyiv'];
        yield 'UTC' => ['UTC'];
        yield 'New York' => ['America/New_York'];
        yield 'half-hour offset' => ['Asia/Kolkata'];
        yield 'backward-compatible alias (Chrome)' => ['Europe/Kiev'];
    }

    #[DataProvider('goodZones')]
    public function testValidTimeZoneSuccess(string $zone): void
    {
        self::assertSame([], $this->violationsOf(self::input($zone)));
    }

    /** @return iterable<string, array{string}> */
    public static function badZones(): iterable
    {
        yield 'empty' => [''];
        yield 'unknown' => ['Mars/Base'];
        yield 'wrong case' => ['europe/kyiv'];
        yield 'offset' => ['+03:00'];
        yield 'offset +02:00' => ['+02:00'];
        yield 'EET' => ['EET'];
        yield 'garbage' => ['!!??'];
        yield 'UTC offset' => ['UTC+3'];
        yield 'abbreviation' => ['EST'];
        yield 'padded' => [' Europe/Kyiv'];
        yield 'path trick' => ['../../etc/passwd'];
    }

    #[DataProvider('badZones')]
    public function testInvalidTimeZoneError(string $zone): void
    {
        $summary = $this->summary(self::input($zone));

        self::assertCount(1, $summary);
        self::assertSame('timeZone', $summary[0][0]);
        self::assertSame('value.invalid_type', $summary[0][1]);
        self::assertSame([], $summary[0][2]);
    }

    public function testEmptyTableSuccess(): void
    {
        self::assertSame([], $this->violationsOf(self::input(title: '')));
    }

    public function testTableAtEveryLimitSuccess(): void
    {
        // 50 sections x 40 rows = 2000 rows; 10 cells x 10 characters = 200 000 characters in total.
        $row = array_fill(0, 10, str_repeat('x', 10));
        $sections = array_fill(0, 50, new PdfTableSection('', array_fill(0, 40, $row)));

        self::assertSame([], $this->violationsOf(self::input(title: '', sections: $sections)));
    }

    public function testLongestCellHeadingAndTitleSuccess(): void
    {
        $long = str_repeat('щ', 500);

        self::assertSame([], $this->violationsOf(self::input(title: $long, sections: [new PdfTableSection($long, [[$long]])])), 'Characters, not bytes, are counted.');
    }

    /** @return iterable<string, array{ExportPdfInput, string, array<string, int>}> */
    public static function tooBig(): iterable
    {
        $range = static fn(int $max): array => ['min' => 0, 'max' => $max];
        $cell = str_repeat('x', 501);
        $row = array_fill(0, 10, str_repeat('x', 10));

        yield '51 sections' => [self::input(sections: array_fill(0, 51, new PdfTableSection('', []))), 'table.sections', $range(50)];
        yield '2001 rows' => [self::input(title: '', sections: [new PdfTableSection('', array_fill(0, 2001, ['x']))]), 'table.sections', $range(2000)];
        yield '2001 rows over two sections' => [self::input(title: '', sections: [new PdfTableSection('', array_fill(0, 1000, ['x'])), new PdfTableSection('', array_fill(0, 1001, ['x']))]), 'table.sections', $range(2000)];
        yield '11 cells in a row' => [self::input(sections: [new PdfTableSection('', [array_fill(0, 11, 'x')])]), 'table.sections[0].rows[0]', $range(10)];
        yield 'cell of 501 characters' => [self::input(sections: [new PdfTableSection('', [['ok', $cell]])]), 'table.sections[0].rows[0][1]', $range(500)];
        yield 'heading of 501 characters' => [self::input(sections: [new PdfTableSection($cell, [])]), 'table.sections[0].heading', $range(500)];
        yield 'title of 501 characters' => [self::input(title: $cell), 'table.title', $range(500)];
        yield '200 001 characters in total' => [self::input(title: 'x', sections: array_fill(0, 50, new PdfTableSection('', array_fill(0, 40, $row)))), 'table', $range(200_000)];
    }

    /** @param array<string, int> $parameters */
    #[DataProvider('tooBig')]
    public function testTableLimitError(ExportPdfInput $input, string $path, array $parameters): void
    {
        $summary = $this->summary($input);

        self::assertContains([$path, 'value.out_of_range', $parameters], $summary);
    }

    public function testSeveralProblemsAreAllReportedError(): void
    {
        $summary = $this->summary(self::input('nope', str_repeat('x', 501), [new PdfTableSection('', [array_fill(0, 11, 'x')])]));

        self::assertSame(
            [['timeZone', 'value.invalid_type'], ['table.title', 'value.out_of_range'], ['table.sections[0].rows[0]', 'value.out_of_range']],
            array_map(static fn(array $s): array => [$s[0], $s[1]], $summary),
        );
    }

    public function testViolationsCarryAMessageError(): void
    {
        foreach ($this->violationsOf(self::input('nope', str_repeat('x', 501))) as $violation) {
            self::assertNotSame('', $violation->message);
        }
    }
}
