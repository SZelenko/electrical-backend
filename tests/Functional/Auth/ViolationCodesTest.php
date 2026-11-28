<?php

declare(strict_types=1);

namespace App\Tests\Functional\Auth;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The 422 violations of the API Platform path (auth DTOs) carry a stable `code` and `parameters`
 * (the Symfony error UUID is gone); empty parameters are rendered as `[]` here.
 */
final class ViolationCodesTest extends AuthApiTestCase
{
    private const string STRONG = 'Hy9#mQ2$vLx8-Panel';

    /** @return iterable<string, array{array<string, mixed>, string, string, array<string, scalar>}> */
    public static function registerCases(): iterable
    {
        yield 'not an email' => [['email' => 'not-an-email', 'password' => self::STRONG], 'email', 'email.invalid', []];
        yield 'blank email' => [['email' => '', 'password' => self::STRONG], 'email', 'value.blank', []];
        yield 'email too long' => [['email' => str_repeat('a', 250) . '@example.com', 'password' => self::STRONG], 'email', 'value.too_long', ['max' => 254]];
        yield 'weak password' => [['email' => 'weak@example.com', 'password' => 'aaaaaaaa'], 'password', 'password.too_weak', []];
        yield 'short password' => [['email' => 'short@example.com', 'password' => 'Ab1!xy'], 'password', 'value.too_short', ['min' => 8]];
        yield 'blank password' => [['email' => 'blank@example.com', 'password' => ''], 'password', 'value.blank', []];
        yield 'missing email' => [['password' => self::STRONG], 'email', 'value.blank', []];
        yield 'missing password' => [['email' => 'nopass@example.com'], 'password', 'value.blank', []];
        yield 'password too long' => [['email' => 'long@example.com', 'password' => str_repeat('aB3$', 1025)], 'password', 'value.too_long', ['max' => 4096]];
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, scalar> $parameters
     */
    #[DataProvider('registerCases')]
    public function testRegisterViolationCodeError(array $body, string $path, string $code, array $parameters): void
    {
        $response = $this->api('POST', '/auth/register', $body);

        self::assertSame(422, $response->getStatusCode(), $response->getContent(false));
        $at = $this->violationCodesAt($response, $path);
        self::assertContains(['code' => $code, 'parameters' => $parameters], $at, json_encode($at, JSON_THROW_ON_ERROR));
        $this->assertNoSymfonyUuidCodes($response);
    }

    public function testRegisterEmailAlreadyRegisteredCodeError(): void
    {
        $user = $this->createVerifiedUser();

        $response = $this->api('POST', '/auth/register', ['email' => $user->email, 'password' => self::STRONG]);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame([['code' => 'email.already_registered', 'parameters' => []]], $this->violationCodesAt($response, 'email'));
        $this->assertNoSymfonyUuidCodes($response);
    }

    public function testRegisterViolationKeepsEnglishMessageError(): void
    {
        $response = $this->api('POST', '/auth/register', ['email' => 'not-an-email', 'password' => self::STRONG]);

        $violations = $this->json($response)['violations'];
        self::assertIsArray($violations);
        self::assertIsArray($violations[0]);
        self::assertSame('email', $violations[0]['propertyPath']);
        self::assertSame('This value is not a valid email address.', $violations[0]['message']);
    }

    public function testVerifyEmailCodeTooLongCodeError(): void
    {
        $response = $this->api('POST', '/auth/verify-email', ['email' => 'a@example.com', 'code' => str_repeat('A', 33)]);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame([['code' => 'value.too_long', 'parameters' => ['max' => 32]]], $this->violationCodesAt($response, 'code'));
    }

    public function testTwoFactorSettingsMissingFieldsCodeError(): void
    {
        $user = $this->createVerifiedUser();

        $response = $this->api('PATCH', '/me/two-factor', [], $this->bearerFor($user), headers: ['Content-Type' => 'application/merge-patch+json']);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame([['code' => 'value.required', 'parameters' => []]], $this->violationCodesAt($response, 'enabled'));
    }

    public function testEmptyParametersAreAnObjectInTheRawBodyError(): void
    {
        $user = $this->createVerifiedUser();

        $blank = $this->api('POST', '/auth/register', ['email' => 'x@example.com', 'password' => '']);
        $locale = $this->api('PUT', '/me/locale', [], $this->bearerFor($user));

        $theme = $this->api('PUT', '/me/theme', [], $this->bearerFor($user));

        foreach ([$blank, $locale, $theme] as $response) {
            self::assertSame(422, $response->getStatusCode());
            $raw = $response->getContent(false);
            self::assertStringContainsString('"parameters":{}', $raw);
            self::assertStringNotContainsString('"parameters":[]', $raw);
        }
        $tooLong = $this->api('POST', '/auth/register', ['email' => str_repeat('a', 250) . '@example.com', 'password' => self::STRONG]);
        self::assertStringContainsString('"parameters":{"max":254}', $tooLong->getContent(false));
    }

    public function testViolationBodiesLeakNoHintOrClassNamesError(): void
    {
        $user = $this->createVerifiedUser();
        $responses = [
            $this->api('PUT', '/me/locale', ['locale' => 'de'], $this->bearerFor($user)),
            $this->api('PUT', '/me/theme', ['mode' => 'neon', 'palette' => 5], $this->bearerFor($user)),
            $this->api('POST', '/auth/register', ['email' => 'not-an-email', 'password' => 'a']),
            $this->api('POST', '/auth/register', ['email' => 5, 'password' => ['x']]),
        ];

        foreach ($responses as $response) {
            self::assertSame(422, $response->getStatusCode(), $response->getContent(false));
            $raw = $response->getContent(false);
            self::assertStringNotContainsString('"hint"', $raw);
            self::assertStringNotContainsString('App\\', $raw);
        }
    }

    private function assertNoSymfonyUuidCodes(ResponseInterface $response): void
    {
        $violations = $this->json($response)['violations'];
        self::assertIsArray($violations);
        foreach ($violations as $violation) {
            self::assertIsArray($violation);
            self::assertIsString($violation['code']);
            self::assertMatchesRegularExpression('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/', $violation['code']);
        }
    }
}
