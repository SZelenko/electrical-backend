<?php

declare(strict_types=1);

namespace App\Panel\Exchange;

use App\Entity\User;
use App\Panel\PanelDetails;
use App\Panel\PanelService;
use App\Panel\PanelValidationException;

/**
 * Use case "import a panel file (the Java edition's format) as a new panel": strict read, then the
 * PanelService import (name, validation, fresh ids, one transaction).
 * Content violations are restated in the file's key names and units (ImportViolationMapper).
 */
final readonly class PanelFileImporter
{
    /** The same cap as the other large bodies (PUT /content, the PDF export, nginx, ingress): 6 MiB. */
    public const int MAX_BYTES = 6 * 1024 * 1024;

    public function __construct(
        private PanelFileReader $reader,
        private PanelService $panels,
        private ImportViolationMapper $violations,
    ) {}

    /**
     * @param string $conflictSuffix appended to the name when an active panel already has it, e.g. `(imported)`
     *
     * @throws \App\Panel\PanelValidationException
     */
    public function import(User $owner, string $body, string $conflictSuffix): PanelDetails
    {
        $file = $this->reader->read($body);

        try {
            return $this->panels->import($owner, $file->name, $file->content, $conflictSuffix);
        } catch (PanelValidationException $e) {
            // content violations carry web-model paths and units; restate them in the file's terms
            throw new PanelValidationException(array_map($this->violations->map(...), $e->violations));
        }
    }
}
