<?php

declare(strict_types=1);

namespace App\Tests\Functional\System;

use ApiPlatform\Test\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class VersionTest extends ApiTestCase
{
    protected function tearDown(): void
    {
        putenv('APP_COMMIT');
        unset($_ENV['APP_COMMIT'], $_SERVER['APP_COMMIT']);
        parent::tearDown();
    }

    public function testGetVersionAnonymousSuccess(): void
    {
        $this->clearCommit();
        $expected = trim((string) file_get_contents(\dirname(__DIR__, 3) . '/VERSION'));

        $response = static::createClient()->request('GET', '/api/v1/version', ['headers' => ['Accept' => 'application/json']]);

        self::assertResponseStatusCodeSame(200);
        self::assertStringStartsWith('application/json', $response->getHeaders()['content-type'][0]);
        self::assertSame(['version' => $expected, 'commit' => null], $response->toArray());
        $cacheControl = $response->getHeaders()['cache-control'][0];
        self::assertStringContainsString('public', $cacheControl);
        self::assertStringContainsString('max-age=60', $cacheControl);
        self::assertStringContainsString('s-maxage=60', $cacheControl);
    }

    public function testGetVersionWithCommitSuccess(): void
    {
        putenv('APP_COMMIT=abc1234');
        $_ENV['APP_COMMIT'] = $_SERVER['APP_COMMIT'] = 'abc1234';

        $response = static::createClient()->request('GET', '/api/v1/version', ['headers' => ['Accept' => 'application/json']]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('abc1234', $response->toArray()['commit']);
    }

    #[DataProvider('unsupportedMethods')]
    public function testUnsupportedMethodError(string $method): void
    {
        static::createClient()->request($method, '/api/v1/version', ['json' => []]);

        self::assertResponseStatusCodeSame(405);
    }

    /** @return iterable<string, array{string}> */
    public static function unsupportedMethods(): iterable
    {
        yield 'POST' => ['POST'];
        yield 'PUT' => ['PUT'];
        yield 'DELETE' => ['DELETE'];
    }

    public function testUnknownSiblingPathError(): void
    {
        static::createClient()->request('GET', '/api/v1/versions');

        self::assertResponseStatusCodeSame(404);
    }

    public function testPublicRuleDoesNotLeakToPanelsError(): void
    {
        static::createClient()->request('GET', '/api/v1/panels');

        self::assertResponseStatusCodeSame(401);
    }

    /**
     * Documents CURRENT behaviour, not a desired feature: the JWT authenticator runs before
     * access_control, so an invalid/expired bearer token is rejected even on the public
     * endpoint. The SPA therefore calls /version anonymously (without Authorization).
     */
    public function testDocumentsInvalidBearerTokenOnPublicVersionIsRejectedError(): void
    {
        $response = static::createClient()->request('GET', '/api/v1/version', [
            'headers' => ['Accept' => 'application/json', 'Authorization' => 'Bearer xxx'],
        ]);

        self::assertResponseStatusCodeSame(401);
        self::assertStringContainsString('token_invalid', $response->getContent(false));
    }

    private function clearCommit(): void
    {
        putenv('APP_COMMIT');
        unset($_ENV['APP_COMMIT'], $_SERVER['APP_COMMIT']);
    }
}
