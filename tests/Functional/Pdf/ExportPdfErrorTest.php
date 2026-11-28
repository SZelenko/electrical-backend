<?php

declare(strict_types=1);

namespace App\Tests\Functional\Pdf;

use App\Tests\Support\SharedFixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Uid\Uuid;

/** `POST /panels/{id}/pdf` failures: access, the check order, validation, the sanitizer, limits and the renderer. */
final class ExportPdfErrorTest extends PdfApiTestCase
{
    // ---- access ----

    public function testUnauthenticatedError(): void
    {
        [, $id, $version] = $this->userWithPanel();

        $response = $this->exportPdf(null, $id, $this->exportBody($version));

        self::assertSame(401, $response->getStatusCode());
        self::assertSame([], $this->gotenbergCalls);
    }

    public function testForeignPanelIsNotFoundError(): void
    {
        [, $id, $version] = $this->userWithPanel();
        $stranger = $this->createVerifiedUser();

        $response = $this->exportPdf($stranger, $id, $this->exportBody($version));

        self::assertSame(404, $response->getStatusCode());
        self::assertSame([], $this->gotenbergCalls);
        $this->assertLockFree($stranger);
    }

    public function testUnknownPanelIsNotFoundError(): void
    {
        $user = $this->createVerifiedUser();

        $response = $this->exportPdf($user, Uuid::v4()->toRfc4122(), $this->exportBody(1));

        self::assertSame(404, $response->getStatusCode());
        $this->assertLockFree($user);
    }

    public function testMalformedPanelIdIsNotFoundError(): void
    {
        $user = $this->createVerifiedUser();

        self::assertSame(404, $this->exportPdf($user, 'not-a-uuid', $this->exportBody(1))->getStatusCode());
    }

    // ---- 409 / layout ----

    public function testStaleVersionConflictError(): void
    {
        [$user, $id, $version] = $this->userWithPanel();
        $this->saveContent($user, $id, \App\Tests\Support\PanelContentBuilder::sample());

        $response = $this->exportPdf($user, $id, $this->exportBody($version));

        $data = $this->assertPanelProblem($response, 409, 'panel_version_conflict');
        self::assertSame($version + 1, $data['currentVersion'] ?? null);
        self::assertSame([], $this->gotenbergCalls);
        $this->assertLockFree($user);
    }

    public function testFutureVersionConflictError(): void
    {
        [$user, $id, $version] = $this->userWithPanel();

        self::assertSame(409, $this->exportPdf($user, $id, $this->exportBody($version + 5))->getStatusCode());
        $this->assertLockFree($user);
    }

    public function testLayoutOutdatedError(): void
    {
        [$user, $id, $version] = $this->userWithPanel();
        $this->setLayoutVersion($id, 1);

        $response = $this->exportPdf($user, $id, $this->exportBody($version));

        self::assertSame(422, $response->getStatusCode(), $response->getContent(false));
        $violations = $this->violations($response);
        self::assertCount(1, $violations);
        self::assertSame('pdf.layout_outdated', $violations[0]['code']);
        self::assertSame('', $violations[0]['propertyPath']);
        self::assertEmpty($violations[0]['parameters']);
        self::assertSame([], SharedFixtures::violationCodes()['pdf.layout_outdated']);
        self::assertSame([], $this->gotenbergCalls);
        $this->assertLockFree($user);
    }

    // ---- check order ----

    public function testOrderRateLimitBeforeNotFoundError(): void
    {
        $user = $this->createVerifiedUser();
        $this->exhaustLimiter($user, 10);

        $response = $this->exportPdf($user, Uuid::v4()->toRfc4122(), $this->exportBody(1));

        self::assertSame(429, $response->getStatusCode());
    }

    public function testOrderNotFoundBeforeConflictError(): void
    {
        [, $id] = $this->userWithPanel();
        $stranger = $this->createVerifiedUser();

        self::assertSame(404, $this->exportPdf($stranger, $id, $this->exportBody(999))->getStatusCode());
    }

    public function testOrderConflictBeforeLayoutOutdatedError(): void
    {
        [$user, $id, $version] = $this->userWithPanel();
        $this->setLayoutVersion($id, 1);

        self::assertSame(409, $this->exportPdf($user, $id, $this->exportBody($version + 1))->getStatusCode());
    }

    public function testOrderLayoutOutdatedBeforeInputValidationError(): void
    {
        [$user, $id, $version] = $this->userWithPanel();
        $this->setLayoutVersion($id, 1);

        $response = $this->exportPdf($user, $id, $this->exportBody($version, ['timeZone' => 'Mars/Base', 'svg' => 'garbage']));

        self::assertSame(['pdf.layout_outdated'], array_column($this->violations($response), 'code'));
    }

    public function testOrderInputValidationBeforeSvgError(): void
    {
        [$user, $id, $version] = $this->userWithPanel();

        $response = $this->exportPdf($user, $id, $this->exportBody($version, ['timeZone' => 'Mars/Base', 'svg' => 'garbage']));

        self::assertSame(['timeZone'], $this->violationPaths($response));
        self::assertSame([], $this->gotenbergCalls);
    }

    public function testOrderSvgBeforeRendererError(): void
    {
        [$user, $id, $version] = $this->userWithPanel();
        $this->gotenbergReturns(new MockResponse('', ['http_code' => 500]));

        $response = $this->exportPdf($user, $id, $this->exportBody($version, ['svg' => 'garbage']));

        self::assertSame(422, $response->getStatusCode());
        self::assertSame([], $this->gotenbergCalls, 'The renderer is not reached with an invalid drawing.');
    }

    // ---- input validation ----

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function badScalars(): iterable
    {
        yield 'paper A5' => [['paper' => 'A5'], 'paper'];
        yield 'paper lowercase' => [['paper' => 'a4'], 'paper'];
        yield 'paper empty' => [['paper' => ''], 'paper'];
        yield 'paper null' => [['paper' => null], 'paper'];
        yield 'paper number' => [['paper' => 4], 'paper'];
        yield 'orientation diagonal' => [['orientation' => 'diagonal'], 'orientation'];
        yield 'orientation uppercase' => [['orientation' => 'Portrait'], 'orientation'];
        yield 'orientation null' => [['orientation' => null], 'orientation'];
        yield 'version string' => [['version' => 'x'], 'version'];
        yield 'version null' => [['version' => null], 'version'];
        yield 'svg number' => [['svg' => 5], 'svg'];
        yield 'svg null' => [['svg' => null], 'svg'];
        yield 'table null' => [['table' => null], 'table.title'];
        yield 'timeZone number' => [['timeZone' => 3], 'timeZone'];
        yield 'timeZone null' => [['timeZone' => null], 'timeZone'];
    }

    /** @param array<string, mixed> $override */
    #[DataProvider('badScalars')]
    public function testBadScalarsError(array $override, string $path): void
    {
        [$user, $id, $version] = $this->userWithPanel();

        $response = $this->exportPdf($user, $id, $this->exportBody($version, $override));

        self::assertSame(422, $response->getStatusCode(), $response->getContent(false));
        self::assertContains($path, $this->violationPaths($response));
        self::assertSame('value.invalid_type', $this->violationCodesAt($response, $path)[0]['code']);
        self::assertSame([], $this->gotenbergCalls);
        $this->assertLockFree($user);
    }

    /** @return iterable<string, array{string}> */
    public static function badTimeZones(): iterable
    {
        yield 'unknown' => ['Mars/Base'];
        yield 'empty' => [''];
        yield 'lowercase' => ['europe/kyiv'];
        yield 'offset' => ['+03:00'];
        yield 'offset +02:00' => ['+02:00'];
        yield 'garbage' => ['!!??'];
        yield 'abbreviation' => ['EST'];
        yield 'EET' => ['EET'];
        yield 'traversal' => ['../../etc/passwd'];
    }

    #[DataProvider('badTimeZones')]
    public function testBadTimeZoneError(string $zone): void
    {
        [$user, $id, $version] = $this->userWithPanel();

        $response = $this->exportPdf($user, $id, $this->exportBody($version, ['timeZone' => $zone]));

        self::assertSame(422, $response->getStatusCode());
        $found = $this->violationCodesAt($response, 'timeZone');
        self::assertCount(1, $found);
        self::assertSame('value.invalid_type', $found[0]['code']);
        self::assertSame([], $this->gotenbergCalls);
        $this->assertLockFree($user);
    }

    /** @return iterable<string, array{array<string, mixed>, string, int}> table, path, max */
    public static function tableLimits(): iterable
    {
        $cell = str_repeat('x', 501);
        $row = array_fill(0, 10, str_repeat('x', 10));

        yield '51 sections' => [['title' => '', 'sections' => array_fill(0, 51, ['heading' => '', 'rows' => []])], 'table.sections', 50];
        yield '2001 rows' => [['title' => '', 'sections' => [['heading' => '', 'rows' => array_fill(0, 2001, ['x'])]]], 'table.sections', 2000];
        yield '11 cells' => [['title' => '', 'sections' => [['heading' => '', 'rows' => [array_fill(0, 11, 'x')]]]], 'table.sections[0].rows[0]', 10];
        yield 'cell of 501 characters' => [['title' => '', 'sections' => [['heading' => '', 'rows' => [['a', $cell]]]]], 'table.sections[0].rows[0][1]', 500];
        yield 'heading of 501 characters' => [['title' => '', 'sections' => [['heading' => $cell, 'rows' => []]]], 'table.sections[0].heading', 500];
        yield 'title of 501 characters' => [['title' => $cell, 'sections' => []], 'table.title', 500];
        yield '200 001 characters' => [['title' => 'x', 'sections' => array_fill(0, 50, ['heading' => '', 'rows' => array_fill(0, 40, $row)])], 'table', 200_000];
    }

    /** @param array<string, mixed> $table */
    #[DataProvider('tableLimits')]
    public function testTableLimitError(array $table, string $path, int $max): void
    {
        [$user, $id, $version] = $this->userWithPanel();

        $response = $this->exportPdf($user, $id, $this->exportBody($version, ['table' => $table]));

        self::assertSame(422, $response->getStatusCode(), substr($response->getContent(false), 0, 300));
        $found = $this->violationCodesAt($response, $path);
        self::assertNotEmpty($found, "No violation at $path.");
        self::assertSame('value.out_of_range', $found[0]['code']);
        self::assertEquals(['min' => 0, 'max' => $max], $found[0]['parameters']);
        self::assertSame([], $this->gotenbergCalls);
        $this->assertLockFree($user);
    }

    public function testTableCellOfWrongTypeError(): void
    {
        [$user, $id, $version] = $this->userWithPanel();

        $response = $this->exportPdf($user, $id, $this->exportBody($version, ['table' => ['title' => 't', 'sections' => [['heading' => 'h', 'rows' => [[1, 2]]]]]]));

        self::assertSame(422, $response->getStatusCode(), $response->getContent(false));
        $codes = array_column($this->violations($response), 'code');
        self::assertContains('value.invalid_type', $codes);
        self::assertSame([], $this->gotenbergCalls);
        $this->assertLockFree($user);
    }

    public function testMissingKeysError(): void
    {
        [$user, $id, $version] = $this->userWithPanel();

        foreach (['paper', 'orientation', 'timeZone', 'svg', 'table', 'version'] as $key) {
            $body = $this->exportBody($version);
            unset($body[$key]);

            $response = $this->exportPdf($user, $id, $body);

            self::assertSame(422, $response->getStatusCode(), "Without $key: " . $response->getContent(false));
            self::assertContains($key, $this->violationPaths($response), $key);
        }
        self::assertSame([], $this->gotenbergCalls);
    }

    // ---- sanitizer ----

    public function testSvgTooLargeError(): void
    {
        [$user, $id, $version] = $this->userWithPanel();
        $svg = self::validSvg();
        $svg .= str_repeat(' ', 5 * 1024 * 1024 + 1 - \strlen($svg));

        $response = $this->exportPdf($user, $id, $this->exportBody($version, ['svg' => $svg]));

        self::assertSame(422, $response->getStatusCode(), substr($response->getContent(false), 0, 300));
        $found = $this->violationCodesAt($response, 'svg');
        self::assertSame([['code' => 'pdf.svg_too_large', 'parameters' => ['max' => 5_242_880]]], $found);
        self::assertSame([], $this->gotenbergCalls);
        $this->assertLockFree($user);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidSvgs(): iterable
    {
        yield 'empty' => [''];
        yield 'not xml' => ['hello'];
        yield 'doctype with entity' => ['<!DOCTYPE svg [<!ENTITY a "b">]><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"/>'];
        yield 'xxe' => ['<!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><text>&x;</text></svg>'];
        yield 'billion laughs' => ['<!DOCTYPE l [<!ENTITY a "aaaa"><!ENTITY b "&a;&a;&a;&a;">]><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><text>&b;</text></svg>'];
        yield 'root is html' => ['<html xmlns="http://www.w3.org/1999/xhtml"></html>'];
        yield 'no namespace' => ['<svg viewBox="0 0 1 1"/>'];
        yield 'no viewBox' => ['<svg xmlns="http://www.w3.org/2000/svg"/>'];
        yield 'bad colour' => ['<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><rect fill="url(http://evil.test/x)"/></svg>'];
        yield 'bad number' => ['<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><rect x="javascript:1"/></svg>'];
        yield 'bad font' => ['<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><text font-family="Arial">a</text></svg>'];
        yield 'bad id' => ['<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><g id="1a"/></svg>'];
        yield 'external clip-path' => ['<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1"><g clip-path="url(http://evil.test/x.svg#a)"/></svg>'];
        yield 'too deep' => ['<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1 1">' . '<g>' . '</g>' . '</svg>' . '<g/>'];
    }

    #[DataProvider('invalidSvgs')]
    public function testSvgInvalidError(string $svg): void
    {
        [$user, $id, $version] = $this->userWithPanel();

        $response = $this->exportPdf($user, $id, $this->exportBody($version, ['svg' => $svg]));

        self::assertSame(422, $response->getStatusCode(), $response->getContent(false));
        self::assertSame([['code' => 'pdf.svg_invalid', 'parameters' => []]], $this->violationCodesAt($response, 'svg'));
        self::assertSame([], $this->gotenbergCalls);
        $this->assertLockFree($user);
    }

    public function testSvgInvalidDoesNotLeakInputOrPathsError(): void
    {
        [$user, $id, $version] = $this->userWithPanel();

        $response = $this->exportPdf($user, $id, $this->exportBody($version, ['svg' => '<!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg/>']));

        $body = $response->getContent(false);
        self::assertStringNotContainsString('/etc/passwd', $body);
        self::assertStringNotContainsString('libxml', strtolower($body));
    }

    // ---- 413 ----

    public function testBodyOverSixMebibytesIsRejectedError(): void
    {
        [$user, $id, $version] = $this->userWithPanel();

        $browser = $this->exportWithContentLength($user, '/panels/' . $id . '/pdf', $this->exportBody($version), 6 * 1024 * 1024 + 1);

        $response = $browser->getResponse();
        self::assertSame(413, $response->getStatusCode(), (string) $response->getContent());
        self::assertStringContainsString('application/problem+json', (string) $response->headers->get('Content-Type'));
        $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame('payload_too_large', $data['type']);
        self::assertSame(413, $data['status']);
        self::assertArrayNotHasKey('code', $data);
        self::assertSame([], $this->gotenbergCalls);
        $this->assertLockFree($user);
    }

    public function testBodyOfExactlySixMebibytesPassesTheCapSuccess(): void
    {
        [$user, $id, $version] = $this->userWithPanel();

        $browser = $this->exportWithContentLength($user, '/panels/' . $id . '/pdf', $this->exportBody($version), 6 * 1024 * 1024);

        self::assertSame(200, $browser->getResponse()->getStatusCode());
    }

    public function testSixMebibyteCapOnlyAppliesToThePdfRouteSuccess(): void
    {
        $user = $this->createVerifiedUser();

        $browser = $this->exportWithContentLength($user, '/panels', $this->exportBody(1), 7 * 1024 * 1024, 'GET');

        self::assertNotSame(413, $browser->getResponse()->getStatusCode());
    }

    // ---- 429 ----

    public function testRateLimitOfTenPerMinuteError(): void
    {
        [$user, $id, $version] = $this->userWithPanel();

        for ($i = 1; $i <= 10; ++$i) {
            self::assertSame(200, $this->exportPdf($user, $id, $this->exportBody($version))->getStatusCode(), "Request $i.");
        }
        $response = $this->exportPdf($user, $id, $this->exportBody($version));

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('rate_limited', $this->json($response)['type']);
        self::assertGreaterThanOrEqual(1, (int) ($response->getHeaders(false)['retry-after'][0] ?? 0));
        self::assertLessThanOrEqual(120, (int) ($response->getHeaders(false)['retry-after'][0] ?? 0));
        self::assertCount(10, $this->gotenbergCalls, 'The refused export did not reach Gotenberg.');
        $this->assertLockFree($user);
    }

    public function testRateLimitIsPerUserSuccess(): void
    {
        [$busy] = $this->userWithPanel();
        $this->exhaustLimiter($busy, 10);
        [$other, $id, $version] = $this->userWithPanel('Other');

        self::assertSame(200, $this->exportPdf($other, $id, $this->exportBody($version))->getStatusCode());
    }

    public function testFailedExportsCountAgainstTheRateLimitError(): void
    {
        [$user, $id, $version] = $this->userWithPanel();

        for ($i = 0; $i < 10; ++$i) {
            self::assertSame(409, $this->exportPdf($user, $id, $this->exportBody($version + 1))->getStatusCode());
        }

        self::assertSame(429, $this->exportPdf($user, $id, $this->exportBody($version))->getStatusCode());
    }

    public function testParallelExportIsRefusedWhileTheLockIsHeldError(): void
    {
        [$user, $id, $version] = $this->userWithPanel();
        $lock = $this->holdExportLock($user);

        $response = $this->exportPdf($user, $id, $this->exportBody($version));

        self::assertSame(429, $response->getStatusCode(), $response->getContent(false));
        self::assertSame('rate_limited', $this->json($response)['type']);
        self::assertGreaterThanOrEqual(1, (int) ($response->getHeaders(false)['retry-after'][0] ?? 0));
        self::assertSame([], $this->gotenbergCalls);
        self::assertTrue($lock->isAcquired(), 'The refused request must not release the lock of the running export.');

        $lock->release();
        self::assertSame(200, $this->exportPdf($user, $id, $this->exportBody($version))->getStatusCode(), 'Free again.');
    }

    public function testLockIsPerUserSuccess(): void
    {
        [$busy] = $this->userWithPanel();
        $lock = $this->holdExportLock($busy);
        [$other, $id, $version] = $this->userWithPanel('Other');

        self::assertSame(200, $this->exportPdf($other, $id, $this->exportBody($version))->getStatusCode());
        $lock->release();
    }

    // ---- 502 ----

    /** @return iterable<string, array{\Closure(): \Symfony\Contracts\HttpClient\ResponseInterface}> */
    public static function rendererFailures(): iterable
    {
        yield 'status 500' => [static fn() => new MockResponse('chromium crashed: /usr/bin/chromium segfault', ['http_code' => 500])];
        yield 'status 503' => [static fn() => new MockResponse('busy', ['http_code' => 503])];
        yield 'status 400' => [static fn() => new MockResponse('bad request', ['http_code' => 400])];
        yield 'status 204' => [static fn() => new MockResponse('', ['http_code' => 204])];
        yield 'timeout' => [static fn() => throw new TimeoutException('Idle timeout reached for "http://electrical-api-gotenberg:3000/forms/chromium/convert/html".')];
        yield 'transport error' => [static fn() => throw new TransportException('Could not resolve host "electrical-api-gotenberg".')];
        yield 'connection refused in the response' => [static fn() => new MockResponse('', ['error' => 'Connection refused for "http://electrical-api-gotenberg:3000".'])];
    }

    /** @param \Closure(): \Symfony\Contracts\HttpClient\ResponseInterface $failure */
    #[DataProvider('rendererFailures')]
    public function testRendererFailureIsBadGatewayError(\Closure $failure): void
    {
        [$user, $id, $version] = $this->userWithPanel();
        $this->gotenbergReturns($failure);

        $response = $this->exportPdf($user, $id, $this->exportBody($version));

        self::assertSame(502, $response->getStatusCode(), $response->getContent(false));
        self::assertStringContainsString('application/problem+json', $response->getHeaders(false)['content-type'][0]);
        $data = $this->json($response);
        self::assertSame('pdf_render_failed', $data['type']);
        self::assertSame('pdf.render_failed', $data['code']);
        self::assertSame(502, $data['status']);
        self::assertEqualsCanonicalizing(['type', 'title', 'status', 'detail', 'code'], array_keys($data), 'No extra fields: no trace, no upstream text.');
        $raw = strtolower($response->getContent(false));
        foreach (['gotenberg', 'chromium', 'electrical-api', '3000', 'timeout', 'resolve', 'refused', 'exception', 'trace', '/var/www', 'segfault'] as $needle) {
            self::assertStringNotContainsString($needle, $raw, "\"$needle\" leaked into the 502 body.");
        }
        self::assertCount(1, $this->gotenbergCalls);
        $this->assertLockFree($user);
    }

    public function testPanelIsUntouchedByAFailedRenderError(): void
    {
        [$user, $id, $version] = $this->userWithPanel();
        $this->gotenbergReturns(new MockResponse('', ['http_code' => 500]));

        self::assertSame(502, $this->exportPdf($user, $id, $this->exportBody($version))->getStatusCode());

        self::assertSame($version, $this->storedVersion($id));
    }

    public function testRetryAfterARenderFailureSucceedsSuccess(): void
    {
        [$user, $id, $version] = $this->userWithPanel();
        $this->gotenbergReturns(new MockResponse('', ['http_code' => 500]));
        self::assertSame(502, $this->exportPdf($user, $id, $this->exportBody($version))->getStatusCode());

        $this->gotenbergReturns(new MockResponse(self::PDF_BYTES));

        $response = $this->exportPdf($user, $id, $this->exportBody($version));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::PDF_BYTES, $response->getContent());
    }

    // ---- failure after the stream has started ----

    public function testMidStreamRendererFailureEndsTheStreamError(): void
    {
        [$user, $id, $version] = $this->userWithPanel();
        $logs = new TestHandler();
        $logger = static::getContainer()->get('logger');
        self::assertInstanceOf(Logger::class, $logger);
        $logger->pushHandler($logs);
        $this->gotenbergReturns(static fn() => new MockResponse((static function (): \Generator {
            yield self::PDF_BYTES;
            yield new TransportException('Connection reset by peer');
        })()));

        $response = $this->exportPdf($user, $id, $this->exportBody($version));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/pdf', $response->getHeaders(false)['content-type'][0]);
        self::assertSame(self::PDF_BYTES, $response->getContent(false), 'Exactly the bytes sent: nothing (no problem+json) is appended.');
        self::assertCount(1, $this->gotenbergCalls);
        $this->assertLockFree($user);
        $this->assertSlotsFree();
        self::assertCount(1, array_filter($logs->getRecords(), static fn($r): bool => $r->level->value >= Level::Error->value), 'The failure is logged exactly once.');
    }

    // ---- lock release ----

    public function testLockIsReleasedAfterEachKindOfFailureError(): void
    {
        [$user, $id, $version] = $this->userWithPanel();
        $this->setLayoutVersion($id, 1);

        self::assertSame(409, $this->exportPdf($user, $id, $this->exportBody($version + 1))->getStatusCode());
        $this->assertLockFree($user);
        self::assertSame(422, $this->exportPdf($user, $id, $this->exportBody($version))->getStatusCode());
        $this->assertLockFree($user);
        $this->setLayoutVersion($id, 2);
        self::assertSame(422, $this->exportPdf($user, $id, $this->exportBody($version, ['timeZone' => 'x']))->getStatusCode());
        $this->assertLockFree($user);
        self::assertSame(422, $this->exportPdf($user, $id, $this->exportBody($version, ['svg' => 'x']))->getStatusCode());
        $this->assertLockFree($user);
        $this->gotenbergReturns(new MockResponse('', ['http_code' => 500]));
        self::assertSame(502, $this->exportPdf($user, $id, $this->exportBody($version))->getStatusCode());
        $this->assertLockFree($user);
        $this->gotenbergReturns(new MockResponse(self::PDF_BYTES));
        self::assertSame(200, $this->exportPdf($user, $id, $this->exportBody($version))->getStatusCode());
        $this->assertLockFree($user);
    }

    // ---- global render slots ----

    public function testFirstSlotBusyUsesTheSecondSuccess(): void
    {
        [$user, $id, $version] = $this->userWithPanel();
        $slot0 = $this->holdSlot(0);
        $slot1WasFreeDuringRender = null;
        $this->gotenbergReturns(function () use (&$slot1WasFreeDuringRender) {
            $slot1WasFreeDuringRender = $this->isSlotFree(1);

            return new MockResponse(self::PDF_BYTES);
        });

        $response = $this->exportPdf($user, $id, $this->exportBody($version));

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertSame(self::PDF_BYTES, $response->getContent());
        self::assertFalse($slot1WasFreeDuringRender, 'The export held slot 1 while rendering.');
        self::assertTrue($slot0->isAcquired(), 'The slot of the other export is untouched.');
        self::assertTrue($this->isSlotFree(1), 'Slot 1 is released after the stream.');
        $this->assertLockFree($user);
        $slot0->release();
    }

    public function testBothSlotsBusyIsRateLimitedError(): void
    {
        [$user, $id, $version] = $this->userWithPanel();
        $slot0 = $this->holdSlot(0);
        $slot1 = $this->holdSlot(1);

        $response = $this->exportPdf($user, $id, $this->exportBody($version));

        self::assertSame(429, $response->getStatusCode(), $response->getContent(false));
        self::assertSame('rate_limited', $this->json($response)['type']);
        self::assertSame('5', $response->getHeaders(false)['retry-after'][0] ?? null);
        self::assertSame([], $this->gotenbergCalls);
        self::assertTrue($slot0->isAcquired() && $slot1->isAcquired(), 'A refused export must not release the slots of running exports.');
        $this->assertLockFree($user);

        $slot0->release();
        $slot1->release();
        self::assertSame(200, $this->exportPdf($user, $id, $this->exportBody($version))->getStatusCode(), 'Free again.');
    }

    public function testPermitReleasesTheUserLockAndTheSlotAfterSuccessSuccess(): void
    {
        [$user, $id, $version] = $this->userWithPanel();

        self::assertSame(200, $this->exportPdf($user, $id, $this->exportBody($version))->getStatusCode());

        $this->assertLockFree($user);
        $this->assertSlotsFree();
    }

    public function testPermitReleasesTheUserLockAndTheSlotAfterFailureError(): void
    {
        [$user, $id, $version] = $this->userWithPanel();
        $this->gotenbergReturns(new MockResponse('', ['http_code' => 500]));

        self::assertSame(502, $this->exportPdf($user, $id, $this->exportBody($version))->getStatusCode());
        self::assertSame(409, $this->exportPdf($user, $id, $this->exportBody($version + 1))->getStatusCode());
        self::assertSame(422, $this->exportPdf($user, $id, $this->exportBody($version, ['svg' => 'x']))->getStatusCode());

        $this->assertLockFree($user);
        $this->assertSlotsFree();
    }

    public function testOrderUserLockBeforeNotFoundError(): void
    {
        $user = $this->createVerifiedUser();
        $lock = $this->holdExportLock($user);

        $response = $this->exportPdf($user, Uuid::v4()->toRfc4122(), $this->exportBody(1));

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('5', $response->getHeaders(false)['retry-after'][0] ?? null);
        self::assertTrue($lock->isAcquired());
        self::assertTrue($this->isSlotFree(0) && $this->isSlotFree(1), 'No slot is taken when the user lock is busy.');
        $lock->release();
    }

    public function testOrderSlotBeforeNotFoundError(): void
    {
        $user = $this->createVerifiedUser();
        $slot0 = $this->holdSlot(0);
        $slot1 = $this->holdSlot(1);

        $response = $this->exportPdf($user, Uuid::v4()->toRfc4122(), $this->exportBody(1));

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('5', $response->getHeaders(false)['retry-after'][0] ?? null);
        $this->assertLockFree($user);
        $slot0->release();
        $slot1->release();
    }

    public function testOrderRateLimitBeforeUserLockError(): void
    {
        [$user, $id, $version] = $this->userWithPanel();
        $lock = $this->holdExportLock($user);
        for ($i = 0; $i < 10; ++$i) {
            self::assertSame(429, $this->exportPdf($user, $id, $this->exportBody($version))->getStatusCode());
        }
        $lock->release();

        // The refused-while-busy requests consumed the tokens: the limiter runs before the lock.
        $response = $this->exportPdf($user, $id, $this->exportBody($version));

        self::assertSame(429, $response->getStatusCode());
        self::assertNotSame('5', $response->getHeaders(false)['retry-after'][0] ?? null, 'A rate-limit refusal, not a busy one.');
        self::assertSame([], $this->gotenbergCalls);
    }

    // ---- body shape comes first ----

    public function testOrderBadBodyTypeBeforeNotFoundError(): void
    {
        [, $id, $version] = $this->userWithPanel();
        $stranger = $this->createVerifiedUser();

        $response = $this->exportPdf($stranger, $id, $this->exportBody($version, ['version' => 'abc']));

        self::assertSame(422, $response->getStatusCode(), $response->getContent(false));
        $found = $this->violationCodesAt($response, 'version');
        self::assertSame('value.invalid_type', $found[0]['code'] ?? null);
        self::assertSame([], $this->gotenbergCalls);
        $this->assertLockFree($stranger);
    }

    public function testOrderBadBodyTypeBeforeRateLimitAndLockError(): void
    {
        [$user, $id, $version] = $this->userWithPanel();
        $this->exhaustLimiter($user, 10);
        $lock = $this->holdExportLock($user);

        $response = $this->exportPdf($user, $id, $this->exportBody($version, ['paper' => 'A0']));

        self::assertSame(422, $response->getStatusCode(), $response->getContent(false));
        self::assertContains('value.invalid_type', array_column($this->violations($response), 'code'));
        self::assertTrue($lock->isAcquired(), 'The running export keeps its lock.');
        $lock->release();
    }

    // ---- 500-character limits pass at the boundary ----

    /** @return iterable<string, array{\Closure(string): array<string, mixed>}> */
    public static function tablesAtTheCharacterLimit(): iterable
    {
        yield 'title' => [static fn(string $text): array => ['title' => $text, 'sections' => []]];
        yield 'section heading' => [static fn(string $text): array => ['title' => 't', 'sections' => [['heading' => $text, 'rows' => []]]]];
        yield 'cell' => [static fn(string $text): array => ['title' => 't', 'sections' => [['heading' => 'h', 'rows' => [['a', $text]]]]]];
    }

    /** @param \Closure(string): array<string, mixed> $table */
    #[DataProvider('tablesAtTheCharacterLimit')]
    public function testFiveHundredCharactersPassSuccess(\Closure $table): void
    {
        [$user, $id, $version] = $this->userWithPanel();

        $response = $this->exportPdf($user, $id, $this->exportBody($version, ['table' => $table(str_repeat('щ', 500))]));

        self::assertSame(200, $response->getStatusCode(), substr($response->getContent(false), 0, 300));
    }

    /** @param \Closure(string): array<string, mixed> $table */
    #[DataProvider('tablesAtTheCharacterLimit')]
    public function testFiveHundredAndOneCharactersFailError(\Closure $table): void
    {
        [$user, $id, $version] = $this->userWithPanel();

        $response = $this->exportPdf($user, $id, $this->exportBody($version, ['table' => $table(str_repeat('щ', 501))]));

        self::assertSame(422, $response->getStatusCode(), substr($response->getContent(false), 0, 300));
        self::assertSame(['value.out_of_range'], array_unique(array_column($this->violations($response), 'code')));
        self::assertSame([], $this->gotenbergCalls);
    }

    /**
     * Sends the request with a declared Content-Length (the test client would not pass the header on).
     *
     * @param array<string, mixed> $body
     */
    private function exportWithContentLength(\App\Entity\User $user, string $path, array $body, int $length, string $method = 'POST'): \Symfony\Bundle\FrameworkBundle\KernelBrowser
    {
        $browser = $this->client->getKernelBrowser();
        $browser->request($method, self::BASE . $path, [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/pdf',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->bearerFor($user),
            'HTTP_ORIGIN' => self::ORIGIN,
            'CONTENT_LENGTH' => (string) $length,
        ], json_encode($body, JSON_THROW_ON_ERROR));

        return $browser;
    }

    private function exhaustLimiter(\App\Entity\User $user, int $tokens): void
    {
        /** @var RateLimiterFactoryInterface $factory */
        $factory = static::getContainer()->get('limiter.panel_pdf_user');
        self::assertTrue($factory->create($user->id->toRfc4122())->consume($tokens)->isAccepted());
    }

}
