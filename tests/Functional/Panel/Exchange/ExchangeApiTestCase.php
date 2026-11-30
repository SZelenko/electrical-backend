<?php

declare(strict_types=1);

namespace App\Tests\Functional\Panel\Exchange;

use App\Entity\User;
use App\Tests\Functional\Panel\PanelApiTestCase;
use App\Tests\Support\PanelExchangeFixtures as Fixtures;
use App\Tests\Support\PanelFileDoc;
use App\Tests\Support\PanelShapes;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Shared helpers of the panel file import / export tests.
 *
 * @phpstan-import-type PanelBody from PanelShapes
 */
abstract class ExchangeApiTestCase extends PanelApiTestCase
{
    protected const string UK_SUFFIX = '(імпорт)';
    protected const string EN_SUFFIX = '(imported)';

    /**
     * POST /panels/import with a raw body.
     *
     * @param array<string, string> $headers
     */
    protected function importRaw(?User $user, string $body, array $headers = [], ?string $contentType = 'application/json'): ResponseInterface
    {
        // Explicit `uk`: the test client would otherwise send `en-us,en;q=0.5`.
        $headers += ['Accept' => self::LD, 'Origin' => self::ORIGIN, 'Accept-Language' => 'uk'];
        if (null !== $contentType) {
            $headers += ['Content-Type' => $contentType];
        }
        if (null !== $user) {
            $headers += ['Authorization' => 'Bearer ' . $this->bearerFor($user)];
        }

        return $this->client->request('POST', self::BASE . '/panels/import', ['headers' => $headers, 'body' => $body]);
    }

    /** @param array<string, string> $headers */
    protected function importFixture(User $user, string $relative, array $headers = []): ResponseInterface
    {
        return $this->importRaw($user, Fixtures::raw($relative), $headers);
    }

    /**
     * Imports a file and asserts 201.
     *
     * @param array<string, string> $headers
     *
     * @return PanelBody
     */
    protected function importOk(User $user, string $body, array $headers = []): array
    {
        $response = $this->importRaw($user, $body, $headers);
        self::assertSame(201, $response->getStatusCode(), $response->getContent(false));

        return $this->panelBody($response);
    }

    /**
     * Imports a document (compact JSON) and asserts 201.
     *
     * @param array<string, string> $headers
     *
     * @return PanelBody
     */
    protected function importDocOk(User $user, PanelFileDoc $file, array $headers = []): array
    {
        return $this->importOk($user, $file->json(), $headers);
    }

    /** @param array<string, string> $headers */
    protected function exportFile(?User $user, string $panelId, string $query = '', array $headers = []): ResponseInterface
    {
        $headers += ['Accept' => 'application/json', 'Origin' => self::ORIGIN];
        if (null !== $user) {
            $headers += ['Authorization' => 'Bearer ' . $this->bearerFor($user)];
        }

        return $this->client->request('GET', self::BASE . '/panels/' . $panelId . '/export' . $query, ['headers' => $headers]);
    }

    /**
     * Exports a panel, asserts 200 and returns the file bytes.
     */
    protected function exportOk(User $user, string $panelId, string $query = ''): string
    {
        $response = $this->exportFile($user, $panelId, $query);
        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));

        return $response->getContent();
    }

    protected function decode(string $json): PanelFileDoc
    {
        return PanelFileDoc::parse($json);
    }

    protected function panelCount(): int
    {
        return $this->sqlInt('SELECT COUNT(*) FROM panel');
    }

    /** Nothing of a rejected import is left behind (no panel, no content row anywhere). */
    protected function assertNothingPersisted(): void
    {
        foreach (['panel', 'cable', 'cable_wire', 'din_rail', 'element', 'element_pole', 'terminal_block', 'busbar', 'panel_wire'] as $table) {
            self::assertSame(0, $this->sqlInt(\sprintf('SELECT COUNT(*) FROM %s', $table)), "Table $table must stay empty.");
        }
    }

    protected function setLayoutVersion(string $panelId, int $version): void
    {
        $this->connection()->executeStatement('UPDATE panel SET layout_version = ? WHERE id = ?', [$version, $panelId]);
    }

    /**
     * Asserts a 422 with exactly one violation and returns it.
     *
     * @return array{propertyPath: string, code: string, message: string, parameters: array<string, scalar>, id?: string}
     */
    protected function singleViolation(ResponseInterface $response): array
    {
        $violations = $this->violations($response);
        self::assertCount(1, $violations, json_encode($violations, JSON_THROW_ON_ERROR));

        return $violations[0];
    }

    /** Takes tokens from a user's limiter pool (`panel_save_user`, `panel_read_user`). */
    protected function exhaustLimiter(User $user, string $name, int $tokens): void
    {
        /** @var RateLimiterFactoryInterface $factory */
        $factory = static::getContainer()->get('limiter.' . $name);
        self::assertTrue($factory->create($user->id->toRfc4122())->consume($tokens)->isAccepted());
    }

    /**
     * A POST /panels/import through the kernel browser with a declared Content-Length (or none), for the size cap.
     */
    protected function importWithLength(User $user, string $body, ?int $declaredLength, string $contentType = 'application/json'): Response
    {
        $server = [
            'CONTENT_TYPE' => $contentType,
            'HTTP_ACCEPT' => self::LD,
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->bearerFor($user),
            'HTTP_ORIGIN' => self::ORIGIN,
            'HTTP_ACCEPT_LANGUAGE' => 'uk',
        ];
        if (null !== $declaredLength) {
            $server['CONTENT_LENGTH'] = (string) $declaredLength;
        }
        $browser = $this->client->getKernelBrowser();
        $browser->request('POST', self::BASE . '/panels/import', [], [], $server, $body);

        return $browser->getResponse();
    }
}
