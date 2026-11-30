<?php

declare(strict_types=1);

namespace App\EventListener\Panel;

use App\Http\ContentTypes;
use App\Panel\Exchange\PanelArchiveImporter;
use App\Pdf\PdfError;
use App\Pdf\PdfException;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/**
 * The HTTP edge of the large-body endpoints (PDF export, panel file import and save-as copy): refuses a body above the
 * 6 MiB cap (50 MiB for a ZIP import) (413 `payload_too_large`) before it is read, and renders PdfException as RFC 7807 (`type` plus
 * the stable `code` where the contract has one). The import processor throws PdfException(PayloadTooLarge)
 * for a body that exceeded the cap without a declared length.
 */
final readonly class PdfExportListener
{
    public const int MAX_BODY_BYTES = 6 * 1024 * 1024;

    private const string PATH_PATTERN = '#^/api/v1/panels/(?:[0-9a-fA-F-]{36}/(?:pdf|copy)|import)$#D';

    #[AsEventListener(event: 'kernel.request', priority: 8)]
    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$request->isMethod('POST') || 1 !== preg_match(self::PATH_PATTERN, $request->getPathInfo())) {
            return;
        }

        $max = ContentTypes::isZip($request)
            && str_ends_with($request->getPathInfo(), '/import')
            ? PanelArchiveImporter::MAX_ARCHIVE_BYTES
            : self::MAX_BODY_BYTES;
        $length = $request->headers->get('Content-Length');
        if (null !== $length && ctype_digit($length) && (int) $length > $max) {
            $event->setResponse($this->problem(PdfError::PayloadTooLarge));
        }
    }

    #[AsEventListener(event: 'kernel.exception', priority: 10)]
    public function onException(ExceptionEvent $event): void
    {
        $throwable = $event->getThrowable();
        if ($throwable instanceof PdfException) {
            $event->setResponse($this->problem($throwable->error));
        }
    }

    private function problem(PdfError $error): JsonResponse
    {
        $body = [
            'type' => $error->value,
            'title' => $error->title(),
            'status' => $error->status(),
            'detail' => $error->title(),
        ];
        if (null !== $error->code()) {
            $body['code'] = $error->code();
        }

        return new JsonResponse($body, $error->status(), ['Content-Type' => 'application/problem+json']);
    }
}
