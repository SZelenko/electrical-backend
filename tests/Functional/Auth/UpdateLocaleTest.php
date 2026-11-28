<?php

declare(strict_types=1);

namespace App\Tests\Functional\Auth;

use App\Auth\AuthError;
use App\Entity\UserLocale;
use PHPUnit\Framework\Attributes\DataProvider;

/** `PUT /me/locale`: the interface language of the current user. */
final class UpdateLocaleTest extends AuthApiTestCase
{
    /** @return iterable<string, array{string, UserLocale}> */
    public static function locales(): iterable
    {
        yield 'uk' => ['uk', UserLocale::Uk];
        yield 'en' => ['en', UserLocale::En];
    }

    #[DataProvider('locales')]
    public function testUpdateLocaleSuccess(string $value, UserLocale $expected): void
    {
        $user = $this->createVerifiedUser();
        $token = $this->bearerFor($user);

        $response = $this->api('PUT', '/me/locale', ['locale' => $value], $token);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertSame(
            [
                'id' => $user->id->toRfc4122(),
                'email' => $user->email,
                'emailVerified' => true,
                'twoFactorEnabled' => false,
                'locale' => $value,
                'themeMode' => null,
                'themePalette' => null,
            ],
            $this->json($response),
        );
        self::assertSame($expected, $this->reloadUser($user)->locale);
        self::assertSame($value, $this->em()->getConnection()->fetchOne('SELECT locale FROM app_user WHERE id = ?', [$user->id->toRfc4122()]));
        self::assertSame($value, $this->json($this->api('GET', '/me', bearer: $token))['locale']);
    }

    public function testUpdateLocaleCanBeChangedBackSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $token = $this->bearerFor($user);

        $this->api('PUT', '/me/locale', ['locale' => 'en'], $token);
        $response = $this->api('PUT', '/me/locale', ['locale' => 'uk'], $token);

        self::assertSame('uk', $this->json($response)['locale']);
        self::assertSame(UserLocale::Uk, $this->reloadUser($user)->locale);
    }

    public function testNewUserHasNoLocaleSuccess(): void
    {
        $user = $this->createVerifiedUser();

        self::assertNull($this->reloadUser($user)->locale);
        self::assertNull($this->em()->getConnection()->fetchOne('SELECT locale FROM app_user WHERE id = ?', [$user->id->toRfc4122()]));
        self::assertNull($this->json($this->api('GET', '/me', bearer: $this->bearerFor($user)))['locale']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function badBodies(): iterable
    {
        yield 'unknown language' => [['locale' => 'de']];
        yield 'wrong case' => [['locale' => 'UK']];
        yield 'empty string' => [['locale' => '']];
        yield 'a number' => [['locale' => 5]];
        yield 'an array' => [['locale' => ['en']]];
        yield 'null' => [['locale' => null]];
        yield 'missing' => [[]];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('badBodies')]
    public function testUpdateLocaleInvalidBodyError(array $body): void
    {
        $user = $this->createVerifiedUser();
        $this->storeLocale($user, UserLocale::En);

        $response = $this->api('PUT', '/me/locale', $body, $this->bearerFor($user));

        self::assertSame(422, $response->getStatusCode(), $response->getContent(false));
        self::assertContains('locale', $this->violationPaths($response));
        self::assertSame(UserLocale::En, $this->reloadUser($user)->locale, 'A rejected request keeps the stored locale.');
    }

    public function testUpdateLocaleInvalidValueCodeError(): void
    {
        $user = $this->createVerifiedUser();

        $response = $this->api('PUT', '/me/locale', ['locale' => 'de'], $this->bearerFor($user));

        self::assertSame(422, $response->getStatusCode());
        self::assertSame([['code' => 'value.invalid_type', 'parameters' => []]], $this->violationCodesAt($response, 'locale'));
        self::assertNull($this->reloadUser($user)->locale);
    }

    public function testUpdateLocaleMissingValueCodeError(): void
    {
        $user = $this->createVerifiedUser();

        $response = $this->api('PUT', '/me/locale', [], $this->bearerFor($user));

        self::assertSame(422, $response->getStatusCode(), $response->getContent(false));
        self::assertSame([['code' => 'value.required', 'parameters' => []]], $this->violationCodesAt($response, 'locale'));
        self::assertNull($this->reloadUser($user)->locale);
    }

    public function testUpdateLocaleNullValueCodeError(): void
    {
        $user = $this->createVerifiedUser();

        $response = $this->api('PUT', '/me/locale', ['locale' => null], $this->bearerFor($user));

        self::assertSame(422, $response->getStatusCode(), $response->getContent(false));
        self::assertSame([['code' => 'value.required', 'parameters' => []]], $this->violationCodesAt($response, 'locale'));
        self::assertNull($this->reloadUser($user)->locale);
    }

    public function testUpdateLocaleWithoutTokenError(): void
    {
        $this->assertProblem($this->api('PUT', '/me/locale', ['locale' => 'en']), AuthError::TokenInvalid);
    }

    public function testUpdateLocaleGarbageTokenError(): void
    {
        $this->assertProblem($this->api('PUT', '/me/locale', ['locale' => 'en'], 'garbage.token.value'), AuthError::TokenInvalid);
    }

    public function testUpdateLocaleDoesNotTouchOtherUsersSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $other = $this->createVerifiedUser();

        $this->api('PUT', '/me/locale', ['locale' => 'en'], $this->bearerFor($user));

        self::assertSame(UserLocale::En, $this->reloadUser($user)->locale);
        self::assertNull($this->reloadUser($other)->locale);
    }
}
