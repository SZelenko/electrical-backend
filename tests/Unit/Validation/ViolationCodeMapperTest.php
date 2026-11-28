<?php

declare(strict_types=1);

namespace App\Tests\Unit\Validation;

use App\Validation\ViolationCodeMapper;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\PasswordStrength;
use Symfony\Component\Validator\Constraints\Type;
use Symfony\Component\Validator\ConstraintViolation;

#[CoversClass(ViolationCodeMapper::class)]
final class ViolationCodeMapperTest extends TestCase
{
    /**
     * @param array<string, mixed>  $placeholders
     * @param array<string, scalar> $expectedParameters
     */
    #[DataProvider('mappedConstraints')]
    public function testMapKnownConstraintCodeSuccess(?string $symfonyCode, array $placeholders, string $expectedCode, array $expectedParameters): void
    {
        $result = new ViolationCodeMapper()->map($this->violation($symfonyCode, $placeholders));

        self::assertSame(['code' => $expectedCode, 'parameters' => $expectedParameters], $result);
    }

    /** @return iterable<string, array{?string, array<string, mixed>, string, array<string, scalar>}> */
    public static function mappedConstraints(): iterable
    {
        yield 'NotBlank' => [NotBlank::IS_BLANK_ERROR, [], 'value.blank', []];
        yield 'NotNull' => [NotNull::IS_NULL_ERROR, [], 'value.required', []];
        yield 'Email' => [Email::INVALID_FORMAT_ERROR, [], 'email.invalid', []];
        yield 'PasswordStrength' => [PasswordStrength::PASSWORD_STRENGTH_ERROR, [], 'password.too_weak', []];
        yield 'Type' => [Type::INVALID_TYPE_ERROR, ['{{ type }}' => 'int'], 'value.invalid_type', []];
        yield 'Length too long' => [Length::TOO_LONG_ERROR, ['{{ limit }}' => 254], 'value.too_long', ['max' => 254]];
        yield 'Length too long, string limit' => [Length::TOO_LONG_ERROR, ['{{ limit }}' => '16'], 'value.too_long', ['max' => 16]];
        yield 'Length too short' => [Length::TOO_SHORT_ERROR, ['{{ limit }}' => 8], 'value.too_short', ['min' => 8]];
        yield 'Length too long without a limit' => [Length::TOO_LONG_ERROR, [], 'value.too_long', []];
    }

    /**
     * @param array<string, mixed>  $parameters
     * @param array<string, scalar> $expectedParameters
     */
    #[DataProvider('ownCodes')]
    public function testMapOwnDottedCodePassesThroughSuccess(string $code, array $parameters, array $expectedParameters): void
    {
        $result = new ViolationCodeMapper()->map($this->violation($code, $parameters));

        self::assertSame(['code' => $code, 'parameters' => $expectedParameters], $result);
    }

    /** @return iterable<string, array{string, array<string, mixed>, array<string, scalar>}> */
    public static function ownCodes(): iterable
    {
        yield 'no parameters' => ['email.already_registered', [], []];
        yield 'three segments' => ['a.b.c', [], []];
        yield 'scalar parameters are kept' => ['row.overlap', ['row' => 'top', 'max' => 3, 'ok' => true], ['row' => 'top', 'max' => 3, 'ok' => true]];
        yield 'Symfony placeholders are dropped' => ['value.too_long', ['{{ value }}' => 'x', 'max' => 5], ['max' => 5]];
        yield 'non-scalar parameters are dropped' => ['row.overlap', ['row' => 'top', 'list' => [1, 2], 'obj' => new \stdClass()], ['row' => 'top']];
    }

    #[DataProvider('unmappedCodes')]
    public function testMapUnknownCodeFallsBackToGenericError(?string $code): void
    {
        $result = new ViolationCodeMapper()->map($this->violation($code, ['max' => 5]));

        self::assertSame(['code' => 'value.invalid', 'parameters' => []], $result);
    }

    /** @return iterable<string, array{?string}> */
    public static function unmappedCodes(): iterable
    {
        yield 'null' => [null];
        yield 'unmapped Symfony UUID' => [Choice::NO_SUCH_CHOICE_ERROR];
        yield 'empty' => [''];
        yield 'no dot' => ['blank'];
        yield 'uppercase' => ['Value.Invalid'];
        yield 'trailing dot' => ['value.'];
        yield 'leading digit' => ['1value.invalid'];
        yield 'with a space' => ['value. invalid'];
    }

    /** @param array<string, mixed> $parameters */
    private function violation(?string $code, array $parameters): ConstraintViolation
    {
        return new ConstraintViolation('English message', null, $parameters, null, 'path', 'invalid', null, $code);
    }
}
