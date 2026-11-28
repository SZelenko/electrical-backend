<?php

declare(strict_types=1);

namespace App\Tests\Functional\Auth;

use App\Auth\AuthError;
use App\Entity\ThemeMode;
use App\Entity\ThemePalette;
use PHPUnit\Framework\Attributes\DataProvider;

/** `PUT /me/theme`: the UI theme (mode + palette) of the current user. */
final class UpdateThemeTest extends AuthApiTestCase
{
    /** @return iterable<string, array{string, string, ThemeMode, ThemePalette}> */
    public static function themes(): iterable
    {
        yield 'light blue' => ['light', 'blue', ThemeMode::Light, ThemePalette::Blue];
        yield 'dark green' => ['dark', 'green', ThemeMode::Dark, ThemePalette::Green];
        yield 'system orange' => ['system', 'orange', ThemeMode::System, ThemePalette::Orange];
        yield 'dark violet' => ['dark', 'violet', ThemeMode::Dark, ThemePalette::Violet];
    }

    #[DataProvider('themes')]
    public function testUpdateThemeSuccess(
        string $mode,
        string $palette,
        ThemeMode $expectedMode,
        ThemePalette $expectedPalette,
    ): void {
        $user = $this->createVerifiedUser();
        $token = $this->bearerFor($user);

        $response = $this->api('PUT', '/me/theme', ['mode' => $mode, 'palette' => $palette], $token);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertSame(
            [
                'id' => $user->id->toRfc4122(),
                'email' => $user->email,
                'emailVerified' => true,
                'twoFactorEnabled' => false,
                'locale' => null,
                'themeMode' => $mode,
                'themePalette' => $palette,
            ],
            $this->json($response),
        );
        $stored = $this->reloadUser($user);
        self::assertSame($expectedMode, $stored->themeMode);
        self::assertSame($expectedPalette, $stored->themePalette);
        self::assertSame(
            [$mode, $palette],
            $this->em()->getConnection()->fetchNumeric(
                'SELECT theme_mode, theme_palette FROM app_user WHERE id = ?',
                [$user->id->toRfc4122()],
            ),
        );
        $me = $this->json($this->api('GET', '/me', bearer: $token));
        self::assertSame($mode, $me['themeMode']);
        self::assertSame($palette, $me['themePalette']);
    }

    public function testUpdateThemeCanBeChangedAgainSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $token = $this->bearerFor($user);

        $this->api('PUT', '/me/theme', ['mode' => 'dark', 'palette' => 'green'], $token);
        $response = $this->api('PUT', '/me/theme', ['mode' => 'light', 'palette' => 'violet'], $token);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertSame('light', $this->json($response)['themeMode']);
        self::assertSame('violet', $this->json($response)['themePalette']);
        $stored = $this->reloadUser($user);
        self::assertSame(ThemeMode::Light, $stored->themeMode);
        self::assertSame(ThemePalette::Violet, $stored->themePalette);
    }

    public function testNewUserHasNoThemeSuccess(): void
    {
        $user = $this->createVerifiedUser();

        self::assertNull($this->reloadUser($user)->themeMode);
        self::assertNull($this->reloadUser($user)->themePalette);
        $me = $this->json($this->api('GET', '/me', bearer: $this->bearerFor($user)));
        self::assertArrayHasKey('themeMode', $me);
        self::assertArrayHasKey('themePalette', $me);
        self::assertNull($me['themeMode']);
        self::assertNull($me['themePalette']);
    }

    public function testUpdateLocaleResponseCarriesThemeSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $token = $this->bearerFor($user);
        $this->api('PUT', '/me/theme', ['mode' => 'dark', 'palette' => 'orange'], $token);

        $response = $this->api('PUT', '/me/locale', ['locale' => 'en'], $token);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        $body = $this->json($response);
        self::assertSame('en', $body['locale']);
        self::assertSame('dark', $body['themeMode']);
        self::assertSame('orange', $body['themePalette']);
    }

    public function testUpdateThemeDoesNotTouchOtherUsersSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $other = $this->createVerifiedUser();

        $this->api('PUT', '/me/theme', ['mode' => 'dark', 'palette' => 'blue'], $this->bearerFor($user));

        self::assertSame(ThemeMode::Dark, $this->reloadUser($user)->themeMode);
        self::assertNull($this->reloadUser($other)->themeMode);
        self::assertNull($this->reloadUser($other)->themePalette);
    }

    /** @return iterable<string, array{array<string, mixed>, string, string}> body, violating path, expected code */
    public static function badBodies(): iterable
    {
        yield 'unknown mode' => [['mode' => 'neon', 'palette' => 'blue'], 'mode', 'value.invalid_type'];
        yield 'wrong case mode' => [['mode' => 'DARK', 'palette' => 'blue'], 'mode', 'value.invalid_type'];
        yield 'empty mode' => [['mode' => '', 'palette' => 'blue'], 'mode', 'value.invalid_type'];
        yield 'number mode' => [['mode' => 5, 'palette' => 'blue'], 'mode', 'value.invalid_type'];
        yield 'array mode' => [['mode' => ['dark'], 'palette' => 'blue'], 'mode', 'value.invalid_type'];
        yield 'unknown palette' => [['mode' => 'dark', 'palette' => 'pink'], 'palette', 'value.invalid_type'];
        yield 'empty palette' => [['mode' => 'dark', 'palette' => ''], 'palette', 'value.invalid_type'];
        yield 'number palette' => [['mode' => 'dark', 'palette' => 5], 'palette', 'value.invalid_type'];
        yield 'missing mode' => [['palette' => 'blue'], 'mode', 'value.required'];
        yield 'missing palette' => [['mode' => 'dark'], 'palette', 'value.required'];
        yield 'null mode' => [['mode' => null, 'palette' => 'blue'], 'mode', 'value.required'];
        yield 'null palette' => [['mode' => 'dark', 'palette' => null], 'palette', 'value.required'];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('badBodies')]
    public function testUpdateThemeInvalidBodyError(array $body, string $path, string $code): void
    {
        $user = $this->createVerifiedUser();
        $token = $this->bearerFor($user);
        $this->api('PUT', '/me/theme', ['mode' => 'light', 'palette' => 'green'], $token);

        $response = $this->api('PUT', '/me/theme', $body, $token);

        self::assertSame(422, $response->getStatusCode(), $response->getContent(false));
        self::assertSame([['code' => $code, 'parameters' => []]], $this->violationCodesAt($response, $path));
        self::assertStringContainsString('"parameters":{}', $response->getContent(false));
        self::assertStringNotContainsString('"hint"', $response->getContent(false));
        $stored = $this->reloadUser($user);
        self::assertSame(ThemeMode::Light, $stored->themeMode, 'A rejected request keeps the stored theme.');
        self::assertSame(ThemePalette::Green, $stored->themePalette);
    }

    public function testUpdateThemeEmptyBodyReportsBothFieldsError(): void
    {
        $user = $this->createVerifiedUser();

        $response = $this->api('PUT', '/me/theme', [], $this->bearerFor($user));

        self::assertSame(422, $response->getStatusCode(), $response->getContent(false));
        $required = [['code' => 'value.required', 'parameters' => []]];
        self::assertSame($required, $this->violationCodesAt($response, 'mode'));
        self::assertSame($required, $this->violationCodesAt($response, 'palette'));
        self::assertNull($this->reloadUser($user)->themeMode);
        self::assertNull($this->reloadUser($user)->themePalette);
    }

    public function testUpdateThemeWithoutTokenError(): void
    {
        $response = $this->api('PUT', '/me/theme', ['mode' => 'dark', 'palette' => 'blue']);

        $this->assertProblem($response, AuthError::TokenInvalid);
    }

    public function testUpdateThemeGarbageTokenError(): void
    {
        $response = $this->api('PUT', '/me/theme', ['mode' => 'dark', 'palette' => 'blue'], 'garbage.token.value');

        $this->assertProblem($response, AuthError::TokenInvalid);
    }
}
