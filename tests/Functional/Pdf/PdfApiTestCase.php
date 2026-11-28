<?php

declare(strict_types=1);

namespace App\Tests\Functional\Pdf;

use App\Entity\User;
use App\Tests\Functional\Panel\PanelApiTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Shared helpers of the PDF export tests: Gotenberg is replaced by a MockHttpClient (the `http_client`
 * service) that records every request it receives, including the decoded multipart parts.
 */
abstract class PdfApiTestCase extends PanelApiTestCase
{
    protected const string PDF_BYTES = "%PDF-1.7\nmocked pdf bytes\n%%EOF";

    /** @var list<array{method: string, url: string, options: array<string, mixed>, parts: array<string, string>}> */
    protected array $gotenbergCalls = [];

    /** @var ResponseInterface|\Closure(): ResponseInterface */
    private ResponseInterface|\Closure $gotenbergAnswer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gotenbergAnswer = new MockResponse(self::PDF_BYTES, ['http_code' => 200]);
        $mock = new MockHttpClient(function (string $method, string $url, array $options): ResponseInterface {
            /** @var array<string, mixed> $options */
            $this->gotenbergCalls[] = ['method' => $method, 'url' => $url, 'options' => $options, 'parts' => self::multipartParts($options)];
            $answer = $this->gotenbergAnswer;
            if ($answer instanceof \Closure) {
                $answer = $answer();
                self::assertInstanceOf(ResponseInterface::class, $answer);
            }

            return $answer;
        });
        // Swapped once, before the first request initialises the service.
        static::getContainer()->set('http_client', $mock);
        $this->client->disableReboot();
    }

    /** From now on Gotenberg answers every request with the given response (or a factory building one per request). */
    protected function gotenbergReturns(ResponseInterface|\Closure $response): void
    {
        $this->gotenbergCalls = [];
        $this->gotenbergAnswer = $response;
    }

    /**
     * The decoded parts of the multipart body of a Gotenberg request, by form field name.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, string>
     */
    private static function multipartParts(array $options): array
    {
        $body = $options['body'] ?? '';
        if ($body instanceof \Closure) {
            $raw = '';
            while ('' !== $chunk = $body(16372)) {
                self::assertIsString($chunk);
                $raw .= $chunk;
            }
            $body = $raw;
        }
        self::assertIsString($body);

        $headers = '';
        foreach ((array) ($options['headers'] ?? []) as $header) {
            $headers .= (\is_string($header) ? $header : '') . "\n";
        }
        $found = [];
        self::assertSame(1, preg_match('/boundary=([^\s;"]+|"[^"]+")/', $headers, $found), 'multipart boundary');
        $boundary = trim($found[1] ?? '', '"');

        $parts = [];
        foreach (explode('--' . $boundary, $body) as $chunk) {
            $chunk = ltrim($chunk, "\r\n");
            if ('' === $chunk || str_starts_with($chunk, '--')) {
                continue;
            }
            [$head, $content] = explode("\r\n\r\n", $chunk, 2) + [1 => ''];
            $content = preg_replace('/\r\n$/', '', $content) ?? '';
            $name = [];
            if (1 !== preg_match('/name="([^"]+)"/', $head, $name)) {
                continue;
            }
            if (1 === preg_match('/Content-Transfer-Encoding:\s*base64/i', $head)) {
                $content = (string) base64_decode($content, false);
            } elseif (1 === preg_match('/Content-Transfer-Encoding:\s*quoted-printable/i', $head)) {
                $content = quoted_printable_decode($content);
            }
            $parts[$name[1]] = $content;
        }

        return $parts;
    }

    /** @return array{method: string, url: string, options: array<string, mixed>, parts: array<string, string>} */
    protected function lastCall(): array
    {
        self::assertNotSame([], $this->gotenbergCalls, 'Gotenberg was not called.');

        return end($this->gotenbergCalls) ?: self::fail('Gotenberg was not called.');
    }

    protected static function validSvg(): string
    {
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 100 50">'
            . '<defs><clipPath id="c"><rect x="0" y="0" width="100" height="50"/></clipPath></defs>'
            . '<g id="main" clip-path="url(#c)"><rect x="1" y="1" width="10" height="5" fill="#ff0000" stroke="none"/>'
            . '<text x="5" y="5" font-family="Noto Sans" font-size="3.5">Q1</text></g></svg>';
    }

    /**
     * A valid export body; overrides replace top-level keys.
     *
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    protected function exportBody(int $version, array $overrides = []): array
    {
        return $overrides + [
            'version' => $version,
            'paper' => 'A4',
            'orientation' => 'portrait',
            'timeZone' => 'Europe/Kyiv',
            'svg' => self::validSvg(),
            'table' => ['title' => 'Table', 'sections' => [['heading' => 'Elements', 'rows' => [['Q1', 'Breaker']]]]],
        ];
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $headers
     */
    protected function exportPdf(?User $user, string $panelId, array $body, array $headers = []): ResponseInterface
    {
        // Exactly what the SPA sends: Accept application/pdf, Content-Type application/json.
        return $this->api('POST', '/panels/' . $panelId . '/pdf', $body, null === $user ? null : $this->bearerFor($user), headers: $headers + ['Accept' => 'application/pdf', 'Content-Type' => 'application/json']);
    }

    /**
     * A user with a freshly created panel (layout 2); returns [user, panel id, stored version].
     *
     * @return array{0: User, 1: string, 2: int}
     */
    protected function userWithPanel(string $name = 'Main panel'): array
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, $name);

        return [$user, $panel['id'], $this->storedVersion($panel['id'])];
    }

    protected function holdExportLock(User $user): SharedLockInterface
    {
        /** @var LockFactory $factory */
        $factory = static::getContainer()->get('lock.factory');
        $lock = $factory->createLock('pdf-export-' . $user->id->toRfc4122(), 60);
        self::assertTrue($lock->acquire(), 'The test could not take the export lock.');

        return $lock;
    }

    /** Asserts the user's export lock is free (a new lock on the same key can be taken and is released again). */
    protected function assertLockFree(User $user): void
    {
        /** @var LockFactory $factory */
        $factory = static::getContainer()->get('lock.factory');
        $lock = $factory->createLock('pdf-export-' . $user->id->toRfc4122(), 60);
        self::assertTrue($lock->acquire(), 'The export lock is still held.');
        $lock->release();
    }

    /** Holds the global render slot (0 or 1) the way a running export of another user would. */
    protected function holdSlot(int $slot): SharedLockInterface
    {
        /** @var LockFactory $factory */
        $factory = static::getContainer()->get('lock.factory');
        $lock = $factory->createLock('pdf-export-slot-' . $slot, 60);
        self::assertTrue($lock->acquire(), "The test could not take render slot $slot.");

        return $lock;
    }

    /** True when the slot can be taken right now (it is released again at once). */
    protected function isSlotFree(int $slot): bool
    {
        /** @var LockFactory $factory */
        $factory = static::getContainer()->get('lock.factory');
        $lock = $factory->createLock('pdf-export-slot-' . $slot, 60);
        $free = $lock->acquire();
        $lock->release();

        return $free;
    }

    protected function assertSlotsFree(): void
    {
        self::assertTrue($this->isSlotFree(0), 'Render slot 0 is still held.');
        self::assertTrue($this->isSlotFree(1), 'Render slot 1 is still held.');
    }

    protected function setLayoutVersion(string $panelId, int $version): void
    {
        $this->connection()->executeStatement('UPDATE panel SET layout_version = ? WHERE id = ?', [$version, $panelId]);
    }
}
