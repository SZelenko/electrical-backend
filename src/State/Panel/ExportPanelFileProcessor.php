<?php

declare(strict_types=1);

namespace App\State\Panel;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Panel\Exchange\ExportFilename;
use App\Panel\Exchange\PanelFileExporter;
use App\Panel\PanelRateLimiter;
use App\Panel\PanelValidationException;
use App\Panel\Violation;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /panels/{id}/export[?version=N]: authorises, delegates to the exporter and builds the attachment
 * response (headers included).
 *
 * @implements ProcessorInterface<null, Response>
 */
final readonly class ExportPanelFileProcessor implements ProcessorInterface
{
    public function __construct(
        private PanelRequest $request,
        private PanelRateLimiter $limiter,
        private PanelFileExporter $exporter,
        private ExportFilename $filenames,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): Response
    {
        $request = $context['request'] ?? null;
        if (!$request instanceof Request) {
            throw new \LogicException('The export processor needs the current request.');
        }

        $owner = $this->request->owner();
        $this->limiter->checkRead($owner);

        $export = $this->exporter->export($owner, $this->request->panelId($uriVariables), self::expectedVersion($request));

        $response = new Response($export->body);
        $response->headers->set('Content-Type', 'application/json');
        $response->headers->set('Content-Disposition', $this->filenames->disposition($export->panelName));
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    private static function expectedVersion(Request $request): ?int
    {
        if (!$request->query->has('version')) {
            return null;
        }
        $raw = $request->query->all()['version'] ?? null;
        if (!\is_string($raw) || 1 !== preg_match('/^[0-9]{1,9}$/D', $raw)) {
            throw new PanelValidationException([new Violation('version', 'value.invalid_type', 'This value should be of type integer.')]);
        }

        return (int) $raw;
    }
}
