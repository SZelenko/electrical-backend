<?php

declare(strict_types=1);

namespace App\Tests\Unit\Auth;

use App\Auth\OtpCodec;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(OtpCodec::class)]
final class OtpCodecModesTest extends TestCase
{
    private const string KEY = 'unit-test-key';

    private OtpCodec $plain;
    private OtpCodec $hashed;

    protected function setUp(): void
    {
        $this->plain = new OtpCodec(self::KEY, false);
        $this->hashed = new OtpCodec(self::KEY, true);
    }

    public function testDefaultIsHashedSuccess(): void
    {
        self::assertSame($this->hashed->hashCode('ABCD1234'), new OtpCodec(self::KEY)->hashCode('ABCD1234'));
    }

    public function testPlainModeStoresNormalisedCodeSuccess(): void
    {
        self::assertSame('ABCD1234', $this->plain->hashCode('ABCD1234'));
        self::assertSame('ABCD1234', $this->plain->hashCode('  abcd1234 '));
        self::assertSame(OtpCodec::normalizeCode("\tabCD1234\n"), $this->plain->hashCode("\tabCD1234\n"));
    }

    /** @return iterable<string, array{string}> */
    public static function equivalentInputs(): iterable
    {
        yield 'exact' => ['ABCD1234'];
        yield 'lowercase' => ['abcd1234'];
        yield 'padded' => ['  ABCD1234 '];
        yield 'mixed case padded' => ["\tabCD1234\n"];
    }

    #[DataProvider('equivalentInputs')]
    public function testPlainModeMatchesNormalisedInputSuccess(string $submitted): void
    {
        self::assertTrue($this->plain->codeMatches('ABCD1234', $submitted));
    }

    #[DataProvider('equivalentInputs')]
    public function testHashedModeMatchesNormalisedInputSuccess(string $submitted): void
    {
        self::assertTrue($this->hashed->codeMatches($this->hashed->hashCode('ABCD1234'), $submitted));
    }

    public function testPlainModeMismatchError(): void
    {
        self::assertFalse($this->plain->codeMatches('ABCD1234', 'ABCD1235'));
        self::assertFalse($this->plain->codeMatches('ABCD1234', ''));
        self::assertFalse($this->plain->codeMatches('ABCD1234', 'ABCD12345'));
    }

    public function testHashedModeUnchangedSuccess(): void
    {
        $hash = $this->hashed->hashCode('ABCD1234');

        self::assertSame(hash_hmac('sha256', 'ABCD1234', self::KEY), $hash);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $hash);
    }

    public function testHashStoredInHashedModeDoesNotMatchInPlainModeError(): void
    {
        $storedHashed = $this->hashed->hashCode('ABCD1234');

        self::assertFalse($this->plain->codeMatches($storedHashed, 'ABCD1234'));
    }

    public function testPlainValueStoredInPlainModeDoesNotMatchInHashedModeError(): void
    {
        $storedPlain = $this->plain->hashCode('ABCD1234');

        self::assertFalse($this->hashed->codeMatches($storedPlain, 'ABCD1234'));
    }

    public function testHashLoginTokenIdenticalInBothModesSuccess(): void
    {
        $expected = hash('sha256', 'token');

        self::assertSame($expected, $this->plain->hashLoginToken('token'));
        self::assertSame($expected, $this->hashed->hashLoginToken('token'));
    }

    public function testPlainModeStillRequiresKeyError(): void
    {
        $this->expectException(\LogicException::class);

        new OtpCodec('', false);
    }

    /** @return iterable<string, array{bool|string, bool}> */
    public static function validModeValues(): iterable
    {
        yield 'TRUE' => ['TRUE', true];
        yield 'true' => ['true', true];
        yield '1' => ['1', true];
        yield 'padded 0' => [' 0 ', false];
        yield 'False' => ['False', false];
        yield '0' => ['0', false];
        yield 'bool true' => [true, true];
        yield 'bool false' => [false, false];
    }

    #[DataProvider('validModeValues')]
    public function testModeParsingSuccess(bool|string $value, bool $hashed): void
    {
        $expected = $hashed ? hash_hmac('sha256', 'ABCD1234', self::KEY) : 'ABCD1234';

        self::assertSame($expected, new OtpCodec(self::KEY, $value)->hashCode('abcd1234'));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidModeValues(): iterable
    {
        foreach (['ture', 'enabled', 'yes', 'no', '', '2'] as $value) {
            yield '"' . $value . '"' => [$value];
        }
    }

    #[DataProvider('invalidModeValues')]
    public function testModeParsingInvalidError(string $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(sprintf('HASH_ONE_TIME_CODE must be true or false, got "%s".', $value));

        new OtpCodec(self::KEY, $value);
    }
}
