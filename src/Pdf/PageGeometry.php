<?php

declare(strict_types=1);

namespace App\Pdf;

/**
 * Sheet size and margins of an export. The bottom margin is reserved for the footer stamp; the
 * printable box is what is left, and is the size the schematic is fitted to.
 */
final readonly class PageGeometry
{
    private const float MARGIN_SIDE_MM = 10.0;
    private const float MARGIN_TOP_MM = 10.0;
    private const float MARGIN_BOTTOM_MM = 18.0;
    private const float MM_PER_INCH = 25.4;

    private function __construct(
        public float $paperWidthMm,
        public float $paperHeightMm,
    ) {}

    public static function of(PaperSize $paper, PageOrientation $orientation): self
    {
        return PageOrientation::Landscape === $orientation
            ? new self($paper->heightMm(), $paper->widthMm())
            : new self($paper->widthMm(), $paper->heightMm());
    }

    public function printableWidthMm(): float
    {
        return $this->paperWidthMm - 2 * self::MARGIN_SIDE_MM;
    }

    public function printableHeightMm(): float
    {
        return $this->paperHeightMm - self::MARGIN_TOP_MM - self::MARGIN_BOTTOM_MM;
    }

    public function marginSideMm(): float
    {
        return self::MARGIN_SIDE_MM;
    }

    public function marginTopMm(): float
    {
        return self::MARGIN_TOP_MM;
    }

    public function marginBottomMm(): float
    {
        return self::MARGIN_BOTTOM_MM;
    }

    public static function inches(float $mm): string
    {
        return number_format($mm / self::MM_PER_INCH, 4, '.', '');
    }
}
