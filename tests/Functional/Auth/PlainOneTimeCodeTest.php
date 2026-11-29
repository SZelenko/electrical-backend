<?php

declare(strict_types=1);

namespace App\Tests\Functional\Auth;

use App\Auth\AuthError;
use App\Auth\OtpCodec;
use App\Entity\OneTimeCode;
use App\Entity\OneTimeCodePurpose;

/**
 * HASH_ONE_TIME_CODE=false: the code is stored in plain text in one_time_code.code_hash.
 * The suite forces the hashed mode, so each test swaps the codec in the test container.
 */
final class PlainOneTimeCodeTest extends AuthApiTestCase
{
    private const string STRONG = 'Hy9#mQ2$vLx8-Panel';

    protected function setUp(): void
    {
        parent::setUp();

        $this->client->getKernelBrowser()->disableReboot();
        static::getContainer()->set(OtpCodec::class, new OtpCodec('functional-test-key', false));
    }

    public function testRegisterAndVerifyEmailWithPlainCodeSuccess(): void
    {
        $email = 'plain.user@example.com';
        $response = $this->api('POST', '/auth/register', ['email' => $email, 'password' => self::STRONG]);
        self::assertSame(201, $response->getStatusCode());
        $code = $this->mailedCode();

        $user = $this->findUserByEmail($email);
        self::assertNotNull($user);
        self::assertSame($code, $this->codeRow($user, OneTimeCodePurpose::EmailVerification)?->codeHash);

        $verify = $this->api('POST', '/auth/verify-email', ['email' => $email, 'code' => ' ' . strtolower($code) . ' ']);

        self::assertSame(204, $verify->getStatusCode());
        self::assertTrue($this->reloadUser($user)->isEmailVerified);
        self::assertNotNull($this->codeRow($user, OneTimeCodePurpose::EmailVerification)?->consumedAt);
    }

    public function testVerifyEmailWrongPlainCodeError(): void
    {
        $email = 'plain.wrong@example.com';
        $this->api('POST', '/auth/register', ['email' => $email, 'password' => self::STRONG]);
        $code = $this->mailedCode();

        $response = $this->api('POST', '/auth/verify-email', ['email' => $email, 'code' => $this->wrongCodeFor($code)]);

        $this->assertProblem($response, AuthError::InvalidCode);
        $user = $this->findUserByEmail($email);
        self::assertFalse($user?->isEmailVerified);
    }

    public function testTwoFactorLoginWithPlainCodeSuccess(): void
    {
        $user = $this->createVerifiedUser(twoFactor: true);
        [$token, $code] = $this->startTwoFactorLogin($user);

        $row = $this->codeRow($user, OneTimeCodePurpose::Login2fa);
        self::assertNotNull($row);
        self::assertSame($code, $row->codeHash);
        // The pending login token stays hashed in both modes.
        self::assertSame(hash('sha256', $token), $row->loginTokenHash);

        $response = $this->api('POST', '/auth/2fa', ['twoFactorToken' => $token, 'code' => strtolower($code)]);

        self::assertSame(200, $response->getStatusCode());
        self::assertNotNull($this->codeRow($user, OneTimeCodePurpose::Login2fa)?->consumedAt);
        self::assertSame($user->email, $this->str($this->api('GET', '/me', bearer: $this->str($response, 'token')), 'email'));
    }

    public function testTwoFactorWrongPlainCodeError(): void
    {
        $user = $this->createVerifiedUser(twoFactor: true);
        [$token, $code] = $this->startTwoFactorLogin($user);

        $response = $this->api('POST', '/auth/2fa', ['twoFactorToken' => $token, 'code' => $this->wrongCodeFor($code)]);

        $this->assertProblem($response, AuthError::InvalidCode);
        self::assertSame(1, $this->codeRow($user, OneTimeCodePurpose::Login2fa)?->attempts);
    }

    public function testPlainEightCharCodeCanBeInsertedIntoCodeHashSuccess(): void
    {
        $user = $this->createUnverifiedUser();
        $em = $this->em();
        $em->persist(new OneTimeCode(
            $this->reloadUser($user),
            OneTimeCodePurpose::EmailVerification,
            'AB12CD34',
            null,
            new \DateTimeImmutable(),
        ));
        $em->flush();

        self::assertSame(
            'AB12CD34',
            $this->em()->getConnection()->fetchOne('SELECT code_hash FROM one_time_code WHERE code_hash = :c', ['c' => 'AB12CD34']),
        );
        self::assertSame(
            0,
            $this->scalarInt("SELECT COUNT(*) FROM pg_constraint WHERE conname = 'chk_one_time_code__code_hash'"),
        );
    }
}
