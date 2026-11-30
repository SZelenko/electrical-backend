<?php

declare(strict_types=1);

namespace App\Panel\Exchange;

use App\Entity\Panel\Panel;
use App\Entity\User;
use App\Panel\PanelError;
use App\Panel\PanelException;
use App\Panel\PanelService;
use App\Panel\PanelValidationException;
use App\Panel\Violation;
use Symfony\Component\Uid\Uuid;

/**
 * Use case "export the saved panel as a file in the Java edition's format". Only the saved state is
 * exported (active or trashed; the file is always an active panel). Checks, in order: not found (404),
 * the optional expected version (409, like the PDF export), the layout (422 `export.layout_outdated`:
 * format 1 means exactly layout PanelFile::LAYOUT_VERSION, so a legacy panel must be opened and saved in
 * the editor first, and a future layout cannot be written as format 1). The content is loaded only
 * after these cheap checks.
 */
final readonly class PanelFileExporter
{
    public function __construct(
        private PanelService $panels,
        private PanelFileWriter $writer,
    ) {}

    /**
     * @param int|null $expectedVersion when given, must equal the stored version (else 409 with the current one)
     *
     * @throws PanelException
     * @throws PanelValidationException
     */
    public function export(User $owner, Uuid $id, ?int $expectedVersion = null): PanelFileExport
    {
        $panel = $this->panels->getPanel($owner, $id);
        if (null !== $expectedVersion && $panel->version !== $expectedVersion) {
            throw new PanelException(PanelError::VersionConflict, $panel->version);
        }

        return $this->exportLoaded($panel);
    }

    /**
     * The file of an already loaded panel of the caller (the layout check as in export()).
     *
     * @throws PanelValidationException
     */
    public function exportLoaded(Panel $panel): PanelFileExport
    {
        if (PanelFile::LAYOUT_VERSION !== $panel->layoutVersion) {
            throw new PanelValidationException([new Violation(
                '',
                'export.layout_outdated',
                'The panel uses the old layout; open and save it in the editor before exporting.',
            )]);
        }

        $body = $this->writer->write(
            $panel->id->toRfc4122(),
            $panel->name,
            $panel->createdAt,
            $panel->updatedAt,
            $this->panels->contentOf($panel),
        );

        return new PanelFileExport($body, $panel->name);
    }
}
