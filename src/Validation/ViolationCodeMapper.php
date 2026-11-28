<?php

declare(strict_types=1);

namespace App\Validation;

use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\PasswordStrength;
use Symfony\Component\Validator\Constraints\Type;
use Symfony\Component\Validator\ConstraintViolationInterface;

/**
 * The single place that turns a Symfony constraint violation into the API contract of a violation:
 * a stable `code` (`<area>.<rule>`) plus flat camelCase `parameters` (see "Violation codes" in
 * panel-domain). Known Symfony error codes (UUIDs) are mapped explicitly; a violation that already
 * carries one of our own dotted codes passes through with its scalar, non-placeholder parameters;
 * anything else becomes the generic `value.invalid`.
 */
final readonly class ViolationCodeMapper
{
    public const string GENERIC_CODE = 'value.invalid';

    private const string OWN_CODE_PATTERN = '/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/';

    /** @return array{code: string, parameters: array<string, scalar>} */
    public function map(ConstraintViolationInterface $violation): array
    {
        $code = $violation->getCode();

        return match ($code) {
            NotBlank::IS_BLANK_ERROR => self::result('value.blank'),
            NotNull::IS_NULL_ERROR => self::result('value.required'),
            Email::INVALID_FORMAT_ERROR => self::result('email.invalid'),
            Length::TOO_LONG_ERROR => self::result('value.too_long', self::limit($violation, 'max')),
            Length::TOO_SHORT_ERROR => self::result('value.too_short', self::limit($violation, 'min')),
            PasswordStrength::PASSWORD_STRENGTH_ERROR => self::result('password.too_weak'),
            Type::INVALID_TYPE_ERROR => self::result('value.invalid_type'),
            default => null !== $code && 1 === preg_match(self::OWN_CODE_PATTERN, $code)
                ? self::result($code, self::ownParameters($violation))
                : self::result(self::GENERIC_CODE),
        };
    }

    /**
     * @param array<string, scalar> $parameters
     *
     * @return array{code: string, parameters: array<string, scalar>}
     */
    private static function result(string $code, array $parameters = []): array
    {
        return ['code' => $code, 'parameters' => $parameters];
    }

    /** @return array<string, scalar> */
    private static function limit(ConstraintViolationInterface $violation, string $name): array
    {
        $limit = $violation->getParameters()['{{ limit }}'] ?? null;

        return is_numeric($limit) ? [$name => (int) $limit] : [];
    }

    /** @return array<string, scalar> */
    private static function ownParameters(ConstraintViolationInterface $violation): array
    {
        $parameters = [];
        foreach ($violation->getParameters() as $name => $value) {
            if (\is_string($name) && !str_starts_with($name, '{') && \is_scalar($value)) {
                $parameters[$name] = $value;
            }
        }

        return $parameters;
    }
}
