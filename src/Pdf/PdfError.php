<?php

declare(strict_types=1);

namespace App\Pdf;

/** Catalogue of PDF export problems that are not validation violations; the backing value is the RFC 7807 `type`. */
enum PdfError: string
{
    case RenderFailed = 'pdf_render_failed';
    case PayloadTooLarge = 'payload_too_large';

    public function status(): int
    {
        return match ($this) {
            self::RenderFailed => 502,
            self::PayloadTooLarge => 413,
        };
    }

    public function title(): string
    {
        return match ($this) {
            self::RenderFailed => 'The PDF could not be rendered.',
            self::PayloadTooLarge => 'The request body is too large.',
        };
    }

    /** Stable machine-readable code of the problem, where the contract defines one. */
    public function code(): ?string
    {
        return match ($this) {
            self::RenderFailed => 'pdf.render_failed',
            self::PayloadTooLarge => null,
        };
    }
}
