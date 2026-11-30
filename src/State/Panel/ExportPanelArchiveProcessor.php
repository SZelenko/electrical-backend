<?php

declare(strict_types=1);

namespace App\State\Panel;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Panel\Exchange\ExchangeGuard;
use App\Panel\Exchange\PanelArchiveExporter;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * GET /panels/export: all the owner's active panels as one ZIP. The archive is built panel by panel with bounded
 * memory and streamed from an unlinked handle (never stored); export-all has its own rate limit. `X-Panels-Skipped` is the number of panels left out
 * because their layout cannot be written as format 1.
 *
 * @implements ProcessorInterface<null, Response>
 */
final readonly class ExportPanelArchiveProcessor implements ProcessorInterface
{
    public function __construct(
        private PanelRequest $request,
        private ExchangeGuard $guard,
        private PanelArchiveExporter $exporter,
        private ClockInterface $clock,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Response
    {
        $owner = $this->request->owner();
        $this->guard->checkExportAll($owner);

        $archive = $this->exporter->export($owner);

        $date = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
        $response = new StreamedResponse($archive->send(...));
        $response->headers->set('Content-Type', 'application/zip');
        $response->headers->set('Content-Length', (string) $archive->size);
        $response->headers->set('Content-Disposition', \sprintf('attachment; filename="electrical-panels-%s.zip"', $date));
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Panels-Skipped', (string) $archive->skipped);

        return $response;
    }
}
