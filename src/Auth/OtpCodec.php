<?php

declare(strict_types=1);

namespace App\Auth;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Generation, normalisation and (optionally) hashing of one-time codes and hashing of pending 2FA
 * login tokens. Codes are hashed only when HASH_ONE_TIME_CODE is true; login tokens always are.
 * The bool form and the `= true` default of the flag exist only for direct construction in tests; DI always
 * passes the env string, and a missing variable fails with EnvNotFoundException.
 */
final readonly class OtpCodec
{
    private const string ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
    public const int CODE_LENGTH = 8;

    private bool $hashCodes;

    public function __construct(
        #[Autowire(env: 'OTP_HMAC_KEY')]
        #[\SensitiveParameter]
        private string $hmacKey,
        #[Autowire(env: 'HASH_ONE_TIME_CODE')]
        bool|string $hashOneTimeCode = true,
    ) {
        if ('' === $hmacKey) {
            throw new \LogicException('The OTP_HMAC_KEY environment variable must not be empty.');
        }

        $this->hashCodes = self::parseFlag($hashOneTimeCode);
    }

    /** Strict parsing: the "bool:" env processor would turn a typo into false (plain-text codes). */
    private static function parseFlag(bool|string $value): bool
    {
        if (\is_bool($value)) {
            return $value;
        }

        return match (strtolower(trim($value))) {
            'true', '1' => true,
            'false', '0' => false,
            default => throw new \InvalidArgumentException(
                \sprintf('HASH_ONE_TIME_CODE must be true or false, got "%s".', $value),
            ),
        };
    }

    public function generateCode(): string
    {
        $max = \strlen(self::ALPHABET) - 1;
        $code = '';
        for ($i = 0; $i < self::CODE_LENGTH; ++$i) {
            $code .= self::ALPHABET[random_int(0, $max)];
        }

        return $code;
    }

    /**
     * The value stored in one_time_code.code_hash for a code.
     *
     * With HASH_ONE_TIME_CODE=true: HMAC-SHA256 of the normalised code, lowercase hex (64 chars).
     * With HASH_ONE_TIME_CODE=false: the normalised code itself, in PLAIN TEXT (8 chars) - despite
     * the column name. Codes issued under the other mode do not match (they are short-lived).
     */
    public function hashCode(string $code): string
    {
        $normalized = self::normalizeCode($code);

        return $this->hashCodes ? hash_hmac('sha256', $normalized, $this->hmacKey) : $normalized;
    }

    /** Constant-time comparison of the stored value with the stored form of the submitted code. */
    public function codeMatches(string $storedHash, string $submittedCode): bool
    {
        return hash_equals($storedHash, $this->hashCode($submittedCode));
    }

    public static function normalizeCode(string $code): string
    {
        return strtoupper(trim($code));
    }

    /** 32 random bytes, base64url without padding. */
    public function generateLoginToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public function hashLoginToken(string $token): string
    {
        return hash('sha256', $token);
    }
}
