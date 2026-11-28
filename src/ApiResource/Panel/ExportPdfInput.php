<?php

declare(strict_types=1);

namespace App\ApiResource\Panel;

use ApiPlatform\Metadata\ApiProperty;
use App\Pdf\PageOrientation;
use App\Pdf\PaperSize;

/** Body of `POST /panels/{id}/pdf`: the saved version to export plus what the SPA renders itself. */
final readonly class ExportPdfInput
{
    /**
     * @param int    $version  must equal the stored version of the panel, else 409
     * @param string $timeZone IANA zone the export date is shown in
     * @param string $svg      the schematic drawn by the editor in print mode, at most 5 MiB; sanitized by the backend
     */
    public function __construct(
        #[ApiProperty(required: true)]
        public int $version,
        #[ApiProperty(required: true)]
        public PaperSize $paper,
        #[ApiProperty(required: true)]
        public PageOrientation $orientation,
        #[ApiProperty(required: true, example: 'Europe/Kyiv')]
        public string $timeZone,
        #[ApiProperty(required: true)]
        public string $svg,
        #[ApiProperty(required: true)]
        public PdfTable $table,
    ) {}
}
