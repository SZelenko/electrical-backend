<?php

declare(strict_types=1);

namespace App\Pdf;

use App\ApiResource\Panel\ExportPdfInput;
use App\Entity\Panel\Panel;
use App\Entity\User;
use App\Entity\UserLocale;
use App\Panel\PanelError;
use App\Panel\PanelException;
use App\Panel\PanelService;
use App\Panel\PanelValidationException;
use App\Panel\ShortCircuitChecker;
use App\Panel\Violation;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Uid\Uuid;

/**
 * Use case "export the saved panel as PDF" (transaction script). The panel name, the date and the
 * short-circuit count come from the server; the schematic and the table from the SPA, the first one
 * sanitized. The export holds a per-user lock until the PDF has been streamed to the client.
 */
final readonly class PanelPdfExporter
{
    public function __construct(
        private PdfExportGuard $guard,
        private PanelService $panels,
        private PdfInputValidator $inputs,
        private SvgSanitizer $sanitizer,
        private ShortCircuitChecker $shortCircuits,
        private PdfHtmlRenderer $html,
        private GotenbergClient $gotenberg,
        private PdfFilename $filenames,
        private ClockInterface $clock,
    ) {}

    public function export(User $owner, Uuid $id, ExportPdfInput $input): Response
    {
        $lock = $this->guard->acquire($owner);

        try {
            $details = $this->panels->get($owner, $id);
            $panel = $details->panel;
            if ($panel->version !== $input->version) {
                throw new PanelException(PanelError::VersionConflict, $panel->version);
            }
            if ($panel->layoutVersion < Panel::LAYOUT_VERSION_CURRENT) {
                throw new PanelValidationException([new Violation(
                    '',
                    'pdf.layout_outdated',
                    'The panel uses the old layout; open and save it in the editor before exporting.',
                )]);
            }
            $this->inputs->validate($input);

            $page = PageGeometry::of($input->paper, $input->orientation);
            $svg = $this->sanitizer->sanitize($input->svg, $page->printableWidthMm(), $page->printableHeightMm());
            $locale = $owner->locale ?? UserLocale::Uk;
            $exportedAt = $this->clock->now()->setTimezone(new \DateTimeZone($input->timeZone));
            $date = $exportedAt->format('d.m.Y H:i');

            $disposition = $this->filenames->disposition($panel->name, $exportedAt);

            $upstream = $this->gotenberg->convert(
                $this->html->body($input->table, $page, $panel->name, $locale),
                $this->html->footer($page, $panel->name, $date, \count($this->shortCircuits->check($details->content)), $locale),
                $svg,
                $page,
            );

            $response = new StreamedResponse(function () use ($upstream, $lock): void {
                try {
                    foreach ($this->gotenberg->stream($upstream) as $bytes) {
                        echo $bytes;
                        flush();
                    }
                } catch (PdfException) {
                    // Already logged by the gateway. The 200 headers are out: end the stream, append nothing.
                } finally {
                    $lock->release();
                }
            });
            $response->headers->set('Content-Type', 'application/pdf');
            $response->headers->set('Content-Disposition', $disposition);
            $response->headers->set('Cache-Control', 'no-store');
            $response->headers->set('X-Content-Type-Options', 'nosniff');
        } catch (\Throwable $e) {
            $lock->release();

            throw $e;
        }

        return $response;
    }
}
