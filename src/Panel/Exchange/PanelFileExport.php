<?php

declare(strict_types=1);

namespace App\Panel\Exchange;

/** The result of a panel file export: the file body and the panel name (for the attachment file name). */
final readonly class PanelFileExport
{
    public function __construct(
        public string $body,
        public string $panelName,
    ) {}
}
