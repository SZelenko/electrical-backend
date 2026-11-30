<?php

declare(strict_types=1);

namespace App\State\Panel;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\Panel\PanelResource;
use App\Http\ContentTypes;
use App\Panel\Exchange\ArchiveImportEntry;
use App\Panel\Exchange\ExchangeGuard;
use App\Panel\Exchange\PanelArchiveImporter;
use App\Panel\Exchange\PanelFileImporter;
use App\Entity\User;
use App\Panel\PanelRateLimiter;
use App\Panel\ViolationView;
use App\Pdf\PdfError;
use App\Pdf\PdfException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnsupportedMediaTypeHttpException;

/**
 * `Content-Type: application/zip` (or `application/x-zip-compressed`) is the bulk import (PanelArchiveImporter,
 * 50 MiB; guarded by ExchangeGuard: its own rate limit, one at a time per user, a small global slot pool; 200
 * with a per-file report); `application/json` is the single file below (saving rate limit).
 *
 * The request body is the raw panel file (not deserialised by API Platform: the file is read strictly
 * by PanelFileReader). The size cap (6 MiB) is checked on the declared length first and again on the body;
 * an excess is the same 413 `payload_too_large` problem as the PDF export (PdfError::PayloadTooLarge,
 * rendered by PdfExportListener).
 *
 * @implements ProcessorInterface<null, PanelResource>
 */
final readonly class ImportPanelProcessor implements ProcessorInterface
{
    private const string SUFFIX_UK = '(імпорт)';
    private const string SUFFIX_EN = '(imported)';

    public function __construct(
        private PanelRequest $request,
        private PanelRateLimiter $limiter,
        private ExchangeGuard $guard,
        private PanelFileImporter $importer,
        private PanelArchiveImporter $archives,
        private PanelResourceFactory $resources,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): PanelResource|JsonResponse
    {
        $request = $context['request'] ?? null;
        if (!$request instanceof Request) {
            throw new \LogicException('The import processor needs the current request.');
        }

        $owner = $this->request->owner();
        $suffix = 'en' === $request->getPreferredLanguage(['uk', 'en']) ? self::SUFFIX_EN : self::SUFFIX_UK;
        if (ContentTypes::isZip($request)) {
            return $this->importArchive($owner, $request, $suffix);
        }

        $this->limiter->checkSave($owner);

        if ('json' !== $request->getContentTypeFormat()) {
            throw new UnsupportedMediaTypeHttpException('The panel file must be sent as application/json.');
        }
        $length = $request->headers->get('Content-Length');
        if (null !== $length && ctype_digit($length) && (int) $length > PanelFileImporter::MAX_BYTES) {
            throw new PdfException(PdfError::PayloadTooLarge);
        }
        $body = $request->getContent();
        if (\strlen($body) > PanelFileImporter::MAX_BYTES) {
            throw new PdfException(PdfError::PayloadTooLarge);
        }

        return $this->resources->create($this->importer->import($owner, $body, $suffix));
    }

    private function importArchive(User $owner, Request $request, string $suffix): JsonResponse
    {
        $length = $request->headers->get('Content-Length');
        if (null !== $length && ctype_digit($length) && (int) $length > PanelArchiveImporter::MAX_ARCHIVE_BYTES) {
            throw new PdfException(PdfError::PayloadTooLarge);
        }

        $permit = $this->guard->acquireArchiveImport($owner);

        try {
            $entries = $this->archives->import($owner, $request->getContent(true), $suffix);
        } finally {
            $permit->release();
        }
        $imported = \count(array_filter($entries, static fn(ArchiveImportEntry $e): bool => $e->isImported()));

        return new JsonResponse([
            'imported' => $imported,
            'failed' => \count($entries) - $imported,
            'results' => array_map(self::result(...), $entries),
        ]);
    }

    /** @return array<string, mixed> */
    private static function result(ArchiveImportEntry $entry): array
    {
        if ($entry->isImported()) {
            return [
                'file' => $entry->file,
                'status' => 'imported',
                'panel' => [
                    'id' => $entry->panelId,
                    'name' => $entry->panelName,
                    'version' => $entry->version,
                    'shortCircuitCount' => $entry->shortCircuitCount,
                ],
            ];
        }

        return [
            'file' => $entry->file,
            'status' => 'failed',
            'violationCount' => $entry->violationCount,
            'violations' => array_map(ViolationView::toArray(...), $entry->violations),
        ];
    }
}
