<?php

declare(strict_types=1);

namespace App\ApiResource\Panel;

use ApiPlatform\Metadata\ApiProperty;

final readonly class PdfTableSection
{
    /** @param list<list<string>> $rows at most 2000 rows in the whole table, 10 cells per row, 500 characters per cell */
    public function __construct(
        #[ApiProperty(required: true)]
        public string $heading,
        #[ApiProperty(required: true)]
        public array $rows,
    ) {}
}
