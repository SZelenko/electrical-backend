<?php

declare(strict_types=1);

namespace App\Tests\Unit\Pdf;

use App\Pdf\PageGeometry;
use App\Pdf\PageOrientation;
use App\Pdf\PaperSize;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(PageGeometry::class)]
#[CoversClass(PaperSize::class)]
final class PageGeometryTest extends TestCase
{
    /** @return iterable<string, array{PaperSize, PageOrientation, float, float, float, float}> paper, orientation, width, height, printable width, printable height */
    public static function sheets(): iterable
    {
        yield 'A4 portrait' => [PaperSize::A4, PageOrientation::Portrait, 210.0, 297.0, 190.0, 269.0];
        yield 'A4 landscape' => [PaperSize::A4, PageOrientation::Landscape, 297.0, 210.0, 277.0, 182.0];
        yield 'A3 portrait' => [PaperSize::A3, PageOrientation::Portrait, 297.0, 420.0, 277.0, 392.0];
        yield 'A3 landscape' => [PaperSize::A3, PageOrientation::Landscape, 420.0, 297.0, 400.0, 269.0];
    }

    #[DataProvider('sheets')]
    public function testSheetAndPrintableBoxSuccess(PaperSize $paper, PageOrientation $orientation, float $width, float $height, float $printableWidth, float $printableHeight): void
    {
        $page = PageGeometry::of($paper, $orientation);

        self::assertSame($width, $page->paperWidthMm);
        self::assertSame($height, $page->paperHeightMm);
        self::assertSame($printableWidth, $page->printableWidthMm());
        self::assertSame($printableHeight, $page->printableHeightMm());
    }

    /** @return iterable<string, array{PaperSize, PageOrientation}> */
    public static function allSheets(): iterable
    {
        foreach (self::sheets() as $name => [$paper, $orientation]) {
            yield $name => [$paper, $orientation];
        }
    }

    #[DataProvider('allSheets')]
    public function testMarginsReserveTheFooterSuccess(PaperSize $paper, PageOrientation $orientation): void
    {
        $page = PageGeometry::of($paper, $orientation);

        self::assertSame(10.0, $page->marginSideMm());
        self::assertSame(10.0, $page->marginTopMm());
        self::assertSame(18.0, $page->marginBottomMm(), 'The bottom margin carries the footer stamp.');
        self::assertSame($page->paperHeightMm, $page->printableHeightMm() + $page->marginTopMm() + $page->marginBottomMm());
        self::assertSame($page->paperWidthMm, $page->printableWidthMm() + 2 * $page->marginSideMm());
    }

    /** @return iterable<string, array{float, string}> */
    public static function inches(): iterable
    {
        yield 'zero' => [0.0, '0.0000'];
        yield 'one inch' => [25.4, '1.0000'];
        yield 'A4 width' => [210.0, '8.2677'];
        yield 'A4 height' => [297.0, '11.6929'];
        yield 'A3 height' => [420.0, '16.5354'];
        yield 'side margin' => [10.0, '0.3937'];
        yield 'bottom margin' => [18.0, '0.7087'];
    }

    #[DataProvider('inches')]
    public function testInchesAreDotDecimalsWithFourPlacesSuccess(float $mm, string $expected): void
    {
        self::assertSame($expected, PageGeometry::inches($mm));
    }

    public function testInchesIgnoreTheLocaleSuccess(): void
    {
        $previous = (string) setlocale(LC_NUMERIC, '0');
        try {
            setlocale(LC_NUMERIC, 'de_DE.UTF-8', 'uk_UA.UTF-8');
            self::assertSame('8.2677', PageGeometry::inches(210.0));
        } finally {
            setlocale(LC_NUMERIC, '' !== $previous ? $previous : 'C');
        }
    }

    public function testLandscapeIsThePortraitSheetTurnedError(): void
    {
        foreach ([PaperSize::A4, PaperSize::A3] as $paper) {
            $portrait = PageGeometry::of($paper, PageOrientation::Portrait);
            $landscape = PageGeometry::of($paper, PageOrientation::Landscape);

            self::assertSame($portrait->paperWidthMm, $landscape->paperHeightMm);
            self::assertSame($portrait->paperHeightMm, $landscape->paperWidthMm);
            self::assertNotSame($portrait->printableWidthMm(), $landscape->printableWidthMm());
        }
    }
}
