<?php

declare(strict_types=1);

namespace App\Pdf;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\Multipart\FormDataPart;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Gateway to Gotenberg's Chromium HTML route: index.html, footer.html and the schematic as an asset
 * go in, the PDF comes back as a response whose status has already been read. Every failure is a
 * `pdf.render_failed` problem; the cause only goes to the log. The timeout (25 s) is below
 * Gotenberg's `--api-timeout`, which is below php-fpm / nginx / ingress.
 */
final readonly class GotenbergClient
{
    private const float TIMEOUT_SECONDS = 25.0;
    private const string ROUTE = '/forms/chromium/convert/html';

    public function __construct(
        private HttpClientInterface $httpClient,
        private LoggerInterface $logger,
        #[Autowire(env: 'GOTENBERG_URL')]
        private string $baseUrl,
    ) {}

    /** @throws PdfException */
    public function convert(string $indexHtml, string $footerHtml, string $svg, PageGeometry $page): ResponseInterface
    {
        $form = new FormDataPart([
            'paperWidth' => PageGeometry::inches($page->paperWidthMm),
            'paperHeight' => PageGeometry::inches($page->paperHeightMm),
            'marginTop' => PageGeometry::inches($page->marginTopMm()),
            'marginBottom' => PageGeometry::inches($page->marginBottomMm()),
            'marginLeft' => PageGeometry::inches($page->marginSideMm()),
            'marginRight' => PageGeometry::inches($page->marginSideMm()),
            'printBackground' => 'true',
            'index.html' => new DataPart($indexHtml, 'index.html', 'text/html'),
            'footer.html' => new DataPart($footerHtml, 'footer.html', 'text/html'),
            'schematic.svg' => new DataPart($svg, 'schematic.svg', 'image/svg+xml'),
        ]);

        try {
            $response = $this->httpClient->request('POST', rtrim($this->baseUrl, '/') . self::ROUTE, [
                'headers' => $form->getPreparedHeaders()->toArray(),
                'body' => $form->bodyToIterable(),
                'timeout' => self::TIMEOUT_SECONDS,
                'max_duration' => self::TIMEOUT_SECONDS,
            ]);
            // Reads the status line and headers only; the body is not consumed yet.
            $status = $response->getStatusCode();
        } catch (ExceptionInterface $e) {
            $this->logger->error('Gotenberg request failed: {message}', ['message' => $e->getMessage(), 'exception' => $e]);

            throw new PdfException(PdfError::RenderFailed, $e);
        }

        if (200 !== $status) {
            $this->logger->error('Gotenberg answered with status {status}.', ['status' => $status]);
            $response->cancel();

            throw new PdfException(PdfError::RenderFailed);
        }

        return $response;
    }

    /**
     * The PDF bytes of a response returned by convert().
     *
     * @return \Generator<int, string>
     *
     * @throws PdfException when the stream breaks after the response has started (already logged)
     */
    public function stream(ResponseInterface $response): \Generator
    {
        try {
            foreach ($this->httpClient->stream($response) as $chunk) {
                yield $chunk->getContent();
            }
        } catch (ExceptionInterface $e) {
            $this->logger->error('Gotenberg stream failed: {message}', ['message' => $e->getMessage(), 'exception' => $e]);

            throw new PdfException(PdfError::RenderFailed, $e);
        }
    }
}
