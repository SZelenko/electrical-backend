<?php

declare(strict_types=1);

namespace App\State\Panel;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\Panel\ExportPdfInput;
use App\Pdf\PanelPdfExporter;
use Symfony\Component\HttpFoundation\Response;

/** @implements ProcessorInterface<ExportPdfInput, Response> */
final readonly class ExportPanelPdfProcessor implements ProcessorInterface
{
    public function __construct(
        private PanelRequest $request,
        private PanelPdfExporter $exporter,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Response
    {
        return $this->exporter->export($this->request->owner(), $this->request->panelId($uriVariables), $data);
    }
}
