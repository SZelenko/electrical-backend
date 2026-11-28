<?php

declare(strict_types=1);

namespace App\ApiResource\Panel;

use ApiPlatform\Metadata\ApiProperty;

/** The content table of the editor, already localised by the SPA; the backend only escapes it. */
final readonly class PdfTable
{
    /** @param list<PdfTableSection> $sections at most 50 */
    public function __construct(
        #[ApiProperty(required: true)]
        public string $title,
        #[ApiProperty(required: true)]
        public array $sections,
    ) {}
}
