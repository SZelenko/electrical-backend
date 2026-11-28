<?php

declare(strict_types=1);

namespace App\Pdf;

/** Paper formats of the PDF export (portrait dimensions in millimetres). */
enum PaperSize: string
{
    case A4 = 'A4';
    case A3 = 'A3';

    public function widthMm(): float
    {
        return match ($this) {
            self::A4 => 210.0,
            self::A3 => 297.0,
        };
    }

    public function heightMm(): float
    {
        return match ($this) {
            self::A4 => 297.0,
            self::A3 => 420.0,
        };
    }
}
