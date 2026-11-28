<?php

declare(strict_types=1);

namespace App\Tests\Functional\Auth;

use App\Auth\AuthError;
use App\Entity\ThemeMode;
use App\Entity\ThemePalette;
use App\Tests\Factory\UserFactory;

/** One scenario per catalogue `type`: RFC 7807 shape and content type are the same for every auth error. */
final class ErrorCatalogueTest extends AuthApiTestCase
{
    public function testInvalidCredentialsProblemSuccess(): void
    {
        $response = $this->api('POST', '/auth/login', ['email' => 'nobody@example.com', 'password' => 'Wrong-Password-1!']);

        $this->assertProblem($response, AuthError::InvalidCredentials);
    }

    public function testEmailNotVerifiedProblemSuccess(): void
    {
        $user = $this->createUnverifiedUser();

        $response = $this->api('POST', '/auth/login', ['email' => $user->email, 'password' => UserFactory::PASSWORD]);

        $this->assertProblem($response, AuthError::EmailNotVerified);
    }

    public function testInvalidCodeProblemSuccess(): void
    {
        $response = $this->api('POST', '/auth/verify-email', ['email' => 'nobody@example.com', 'code' => 'ABCD1234']);

        $this->assertProblem($response, AuthError::InvalidCode);
    }

    public function testTwoFactorRestartProblemSuccess(): void
    {
        $response = $this->api('POST', '/auth/2fa', ['twoFactorToken' => 'nope', 'code' => 'ABCD1234']);

        $this->assertProblem($response, AuthError::TwoFactorRestart);
    }

    public function testRateLimitedProblemSuccess(): void
    {
        // verify-email only spends the per-user budget while a live code exists.
        $user = $this->createUnverifiedUser();
        $wrong = $this->wrongCodeFor($this->issueVerificationCode($user));
        for ($i = 0; $i < 5; ++$i) {
            $this->api('POST', '/auth/verify-email', ['email' => $user->email, 'code' => $wrong]);
        }

        $this->issueVerificationCode($user);
        $response = $this->api('POST', '/auth/verify-email', ['email' => $user->email, 'code' => $wrong]);

        $this->assertProblem($response, AuthError::RateLimited);
        self::assertGreaterThan(0, (int) ($response->getHeaders(false)['retry-after'][0] ?? 0));
    }

    public function testTokenInvalidProblemSuccess(): void
    {
        $this->assertProblem($this->api('GET', '/me'), AuthError::TokenInvalid);
        $this->assertProblem($this->api('GET', '/me', bearer: 'a.b.c'), AuthError::TokenInvalid);
        $this->assertProblem($this->api('POST', '/auth/refresh'), AuthError::TokenInvalid);
    }

    public function testPasswordConfirmationFailedProblemSuccess(): void
    {
        $user = $this->createVerifiedUser();

        $response = $this->api(
            'PATCH',
            '/me/two-factor',
            ['enabled' => true, 'password' => 'Wrong-Password-1!'],
            $this->bearerFor($user),
            headers: ['Content-Type' => 'application/merge-patch+json'],
        );

        $this->assertProblem($response, AuthError::PasswordConfirmationFailed);
    }

    public function testOriginRejectedProblemSuccess(): void
    {
        $response = $this->api('POST', '/auth/refresh', headers: ['Origin' => '']);

        $this->assertProblem($response, AuthError::OriginRejected);
    }

    public function testValidationErrorKeepsApiPlatformShapeError(): void
    {
        $response = $this->api('POST', '/auth/register', ['email' => 'bad', 'password' => 'aaaaaaaa']);

        self::assertSame(422, $response->getStatusCode());
        $data = $this->json($response);
        self::assertSame(422, $data['status']);
        self::assertNotEmpty($data['violations']);
        self::assertContains('email', $this->violationPaths($response));
    }

    public function testOpenApiDocumentsAuthEndpointsSuccess(): void
    {
        $response = $this->client->request('GET', '/api/v1/docs', ['headers' => ['Accept' => 'application/vnd.openapi+json']]);

        self::assertSame(200, $response->getStatusCode());
        /** @var array{paths: array<string, mixed>, components: array{schemas: array<string, mixed>}} $doc */
        $doc = $response->toArray();
        foreach (['/auth/register', '/auth/verify-email', '/auth/resend-code', '/auth/login', '/auth/2fa', '/auth/refresh', '/auth/logout', '/me', '/me/two-factor', '/me/locale', '/me/theme'] as $path) {
            self::assertArrayHasKey('/api/v1' . $path, $doc['paths'], $path);
        }
        self::assertArrayHasKey('AuthProblem', $doc['components']['schemas']);
    }

    public function testOpenApi422ResponsesReferenceViolationProblemSuccess(): void
    {
        $response = $this->client->request('GET', '/api/v1/docs', ['headers' => ['Accept' => 'application/vnd.openapi+json']]);

        self::assertSame(200, $response->getStatusCode());
        /** @var array{paths: array<string, array<string, mixed>>, components: array{schemas: array<string, mixed>}} $doc */
        $doc = $response->toArray();
        $violation = ['$ref' => '#/components/schemas/ViolationProblem'];
        $both = ['oneOf' => [$violation, ['$ref' => '#/components/schemas/AuthProblem']]];
        $schema = static function (string $path, string $method) use ($doc): mixed {
            /** @var array{responses: array{422: array{content: array{'application/problem+json': array{schema: mixed}}}}} $operation */
            $operation = $doc['paths']['/api/v1' . $path][$method];

            return $operation['responses']['422']['content']['application/problem+json']['schema'];
        };

        self::assertSame($violation, $schema('/panels/{id}/content', 'put'));
        self::assertSame($violation, $schema('/panels', 'post'));
        self::assertSame($violation, $schema('/me/locale', 'put'));
        self::assertSame($violation, $schema('/me/theme', 'put'));
        self::assertSame($violation, $schema('/auth/register', 'post'));
        self::assertSame($both, $schema('/auth/verify-email', 'post'));
        self::assertSame($both, $schema('/auth/2fa', 'post'));
        foreach (array_keys($doc['components']['schemas']) as $name) {
            self::assertStringStartsNotWith('ConstraintViolation', $name, 'The API Platform violation schemas are replaced by ViolationProblem.');
        }
        self::assertStringNotContainsString('ConstraintViolation', $response->getContent());
    }

    public function testOpenApiDocumentsViolationProblemAndLocaleSuccess(): void
    {
        $response = $this->client->request('GET', '/api/v1/docs', ['headers' => ['Accept' => 'application/vnd.openapi+json']]);

        self::assertSame(200, $response->getStatusCode());
        /** @var array{paths: array<string, array<string, array{responses: array<string, mixed>}>>, components: array{schemas: array<string, array<string, mixed>>}} $doc */
        $doc = $response->toArray();
        $schema = $doc['components']['schemas']['ViolationProblem'] ?? null;
        self::assertIsArray($schema);
        /** @var array{properties: array{violations: array{items: array{required: list<string>, properties: array<string, mixed>}}}} $schema */
        $violation = $schema['properties']['violations']['items'];
        self::assertEqualsCanonicalizing(['propertyPath', 'code', 'message', 'parameters'], $violation['required']);
        foreach (['propertyPath', 'code', 'message', 'parameters', 'id'] as $property) {
            self::assertArrayHasKey($property, $violation['properties']);
        }

        $put = $doc['paths']['/api/v1/me/locale']['put'] ?? null;
        self::assertIsArray($put);
        self::assertArrayHasKey('401', $put['responses']);
        self::assertArrayHasKey('200', $put['responses']);
        self::assertArrayHasKey('422', $put['responses']);
        /** @var array{required: list<string>, properties: array{locale: array{enum: list<string>}}} $settings */
        $settings = $doc['components']['schemas']['Me.LocaleSettings'];
        self::assertSame(['locale'], $settings['required']);
        self::assertSame(['uk', 'en'], $settings['properties']['locale']['enum']);
        /** @var array{properties: array<string, mixed>} $me */
        $me = $doc['components']['schemas']['Me'];
        self::assertArrayHasKey('locale', $me['properties']);
        self::assertArrayHasKey('themeMode', $me['properties']);
        self::assertArrayHasKey('themePalette', $me['properties']);

        $putTheme = $doc['paths']['/api/v1/me/theme']['put'] ?? null;
        self::assertIsArray($putTheme);
        foreach (['200', '401', '422'] as $status) {
            self::assertArrayHasKey($status, $putTheme['responses']);
        }
        /** @var array{required: list<string>, properties: array{mode: array{enum: list<string>}, palette: array{enum: list<string>}}} $theme */
        $theme = $doc['components']['schemas']['Me.ThemeSettings'];
        self::assertEqualsCanonicalizing(['mode', 'palette'], $theme['required']);
        self::assertSame(array_column(ThemeMode::cases(), 'value'), $theme['properties']['mode']['enum']);
        self::assertSame(array_column(ThemePalette::cases(), 'value'), $theme['properties']['palette']['enum']);
    }
}
