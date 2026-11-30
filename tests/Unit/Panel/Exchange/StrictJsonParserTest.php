<?php

declare(strict_types=1);

namespace App\Tests\Unit\Panel\Exchange;

use App\Panel\Exchange\JsonBigInteger;
use App\Panel\Exchange\JsonObject;
use App\Panel\Exchange\StrictJsonParser;
use App\Panel\PanelValidationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(StrictJsonParser::class)]
final class StrictJsonParserTest extends TestCase
{
    private function parse(string $json): mixed
    {
        return new StrictJsonParser()->parse($json);
    }

    private function assertInvalidJson(string $json, string $message = ''): void
    {
        try {
            $this->parse($json);
            self::fail('Expected an import.invalid_json violation. ' . $message);
        } catch (PanelValidationException $e) {
            self::assertCount(1, $e->violations);
            self::assertSame('import.invalid_json', $e->violations[0]->code, $message);
            self::assertSame('', $e->violations[0]->propertyPath, $message);
            self::assertSame([], $e->violations[0]->parameters, $message);
        }
    }

    // ---- Success

    public function testObjectKeepsMembersInDocumentOrderSuccess(): void
    {
        $value = $this->parse('{"b": 1, "a": {"c": [1, 2, {"d": null}]}, "e": true, "f": false}');

        self::assertInstanceOf(JsonObject::class, $value);
        self::assertSame(['b', 'a', 'e', 'f'], array_keys($value->members));
        self::assertSame(1, $value->members['b']);
        self::assertTrue($value->members['e']);
        self::assertFalse($value->members['f']);
        $a = $value->members['a'];
        self::assertInstanceOf(JsonObject::class, $a);
        $c = $a->members['c'];
        self::assertIsArray($c);
        self::assertSame(1, $c[0]);
        self::assertInstanceOf(JsonObject::class, $c[2]);
        self::assertNull($c[2]->members['d']);
    }

    public function testEmptyObjectAndEmptyArrayAreDistinctSuccess(): void
    {
        $object = $this->parse('{ }');
        $list = $this->parse('[ ]');

        self::assertInstanceOf(JsonObject::class, $object);
        self::assertSame([], $object->members);
        self::assertSame([], $list);
    }

    public function testNumbersSuccess(): void
    {
        self::assertSame(0, $this->parse('0'));
        self::assertSame(0, $this->parse('-0'));
        self::assertSame(42, $this->parse('42'));
        self::assertSame(-7, $this->parse('-7'));
        self::assertSame(PHP_INT_MAX, $this->parse((string) PHP_INT_MAX));
        self::assertSame(PHP_INT_MIN, $this->parse((string) PHP_INT_MIN));
        self::assertSame(2.5, $this->parse('2.5'));
        self::assertSame(1000.0, $this->parse('1e3'));
        self::assertSame(1000.0, $this->parse('1E+3'));
        self::assertSame(0.01, $this->parse('1e-2'));
        self::assertSame(20.0, $this->parse('20.0'));
    }

    public function testBigIntegersAreKeptApartFromDecimalsSuccess(): void
    {
        $positive = $this->parse('99999999999999999999');
        $negative = $this->parse('-99999999999999999999');
        $justOver = $this->parse((string) PHP_INT_MAX . '0');

        self::assertInstanceOf(JsonBigInteger::class, $positive);
        self::assertFalse($positive->negative);
        self::assertInstanceOf(JsonBigInteger::class, $negative);
        self::assertTrue($negative->negative);
        self::assertInstanceOf(JsonBigInteger::class, $justOver);
    }

    public function testStringEscapesSuccess(): void
    {
        self::assertSame("a\"b\\c/d\x08\x0c\n\r\t", $this->parse('"a\"b\\\\c\/d\b\f\n\r\t"'));
        self::assertSame('é', $this->parse('"\u00e9"'));
        self::assertSame('é', $this->parse('"\u00E9"'));
        self::assertSame("\0", $this->parse('"\u0000"'));
    }

    public function testValidSurrogatePairBecomesOneCharacterSuccess(): void
    {
        self::assertSame('😀', $this->parse('"\ud83d\ude00"'));
        self::assertSame('a😀b', $this->parse('"a\uD83D\uDE00b"'));
    }

    public function testUnescapedUnicodeAndSlashesSuccess(): void
    {
        self::assertSame('Щит №1 😀 a/b', $this->parse('"Щит №1 😀 a/b"'));
    }

    public function testSurroundingWhitespaceIsAllowedSuccess(): void
    {
        self::assertSame([1], $this->parse(" \t\r\n[ 1 ]\n\n "));
    }

    public function testScalarRootsSuccess(): void
    {
        self::assertNull($this->parse('null'));
        self::assertTrue($this->parse('true'));
        self::assertSame('x', $this->parse('"x"'));
    }

    public function testSameKeyInDifferentObjectsIsNotADuplicateSuccess(): void
    {
        $value = $this->parse('{"a": {"x": 1}, "b": {"x": 2}, "c": [{"x": 3}, {"x": 4}]}');

        self::assertInstanceOf(JsonObject::class, $value);
    }

    public function testNestingAtTheLimitIsAcceptedSuccess(): void
    {
        $arrays = str_repeat('[', StrictJsonParser::MAX_DEPTH) . str_repeat(']', StrictJsonParser::MAX_DEPTH);
        $objects = str_repeat('{"a":', StrictJsonParser::MAX_DEPTH - 1) . '1' . str_repeat('}', StrictJsonParser::MAX_DEPTH - 1);
        $mixed = str_repeat('[{"a":', 16) . '1' . str_repeat('}]', 16);

        self::assertIsArray($this->parse($arrays));
        self::assertInstanceOf(JsonObject::class, $this->parse($objects));
        self::assertIsArray($this->parse($mixed));
    }

    // ---- Error

    public function testNestingBeyondTheLimitError(): void
    {
        $deep = StrictJsonParser::MAX_DEPTH + 1;

        $this->assertInvalidJson(str_repeat('[', $deep) . str_repeat(']', $deep), 'arrays');
        $this->assertInvalidJson(str_repeat('{"a":', $deep) . '1' . str_repeat('}', $deep), 'objects');
        $this->assertInvalidJson(str_repeat('[{"a":', 17) . '1' . str_repeat('}]', 17), 'mixed, 34 levels');
    }

    public function testVeryDeepNestingFailsFastWithoutExhaustingTheStackError(): void
    {
        $this->assertInvalidJson(str_repeat('[', 200000));
    }

    public function testDuplicateKeyError(): void
    {
        $this->assertInvalidJson('{"a": 1, "a": 2}', 'top level');
        $this->assertInvalidJson('{"a": {"b": 1, "c": 2, "b": 3}}', 'nested');
        $this->assertInvalidJson('[{"x": 1, "x": 1}]', 'in a list');
        $this->assertInvalidJson('{"é": 1, "\u00e9": 2}', 'the same key written two ways');
    }

    public function testVeryLongDuplicateKeyIsReportedWithoutEchoingItError(): void
    {
        $key = str_repeat('k', 100000);
        try {
            $this->parse('{"' . $key . '": 1, "' . $key . '": 2}');
            self::fail('Expected a violation.');
        } catch (PanelValidationException $e) {
            self::assertLessThan(300, \strlen($e->violations[0]->message));
        }
    }

    /** @return iterable<string, array{string}> */
    public static function trailingData(): iterable
    {
        yield 'second object' => ['{} {}'];
        yield 'garbage' => ['{} x'];
        yield 'comma' => ['[1],'];
        yield 'two numbers' => ['1 2'];
        yield 'closing brace' => ['{}}'];
        yield 'NUL byte' => ["{}\0"];
        yield 'second document on a new line' => ["{\"a\":1}\n{\"a\":2}\n"];
    }

    #[DataProvider('trailingData')]
    public function testTrailingDataError(string $json): void
    {
        $this->assertInvalidJson($json);
    }

    public function testByteOrderMarkError(): void
    {
        $this->assertInvalidJson("\xEF\xBB\xBF{}");
        $this->assertInvalidJson("\xEF\xBB\xBF[1]");
    }

    /** @return iterable<string, array{string}> */
    public static function invalidUtf8(): iterable
    {
        yield 'lone continuation byte' => ["\"\x80\""];
        yield 'invalid byte' => ["\"\xff\""];
        yield 'truncated sequence' => ["\"\xd0\""];
        yield 'overlong NUL' => ["\"\xc0\x80\""];
        yield 'UTF-16 surrogate encoded in UTF-8' => ["\"\xed\xa0\x80\""];
        yield 'above U+10FFFF' => ["\"\xf4\x90\x80\x80\""];
        yield 'outside any string' => ["{\"a\": 1}\xff"];
        yield 'in a key' => ["{\"\xc3\": 1}"];
    }

    #[DataProvider('invalidUtf8')]
    public function testInvalidUtf8Error(string $json): void
    {
        $this->assertInvalidJson($json);
    }

    /** @return iterable<string, array{string}> */
    public static function loneSurrogates(): iterable
    {
        yield 'lone high' => ['"\ud800"'];
        yield 'lone high at the end of a string' => ['"abc\udbff"'];
        yield 'lone low' => ['"\udc00"'];
        yield 'lone low after a pair' => ['"\ud83d\ude00\ude00"'];
        yield 'high followed by a non-surrogate escape' => ['"\ud800\u0041"'];
        yield 'high followed by another high' => ['"\ud800\ud800"'];
        yield 'high followed by a plain character' => ['"\ud800a"'];
        yield 'reversed pair' => ['"\ude00\ud83d"'];
        yield 'in a key' => ['{"\ud800": 1}'];
    }

    #[DataProvider('loneSurrogates')]
    public function testLoneSurrogateError(string $json): void
    {
        $this->assertInvalidJson($json);
    }

    /** @return iterable<string, array{string}> */
    public static function badNumbers(): iterable
    {
        yield 'leading zero' => ['01'];
        yield 'leading zeros' => ['007'];
        yield 'negative leading zero' => ['-01'];
        yield 'leading zero in a member' => ['{"a": 020}'];
        yield 'plus sign' => ['+1'];
        yield 'bare dot' => ['.5'];
        yield 'trailing dot' => ['1.'];
        yield 'bare exponent' => ['1e'];
        yield 'exponent sign only' => ['1e+'];
        yield 'minus only' => ['-'];
        yield 'hex' => ['0x10'];
        yield 'NaN' => ['NaN'];
        yield 'Infinity' => ['Infinity'];
        yield 'minus Infinity' => ['-Infinity'];
    }

    #[DataProvider('badNumbers')]
    public function testMalformedNumberError(string $json): void
    {
        $this->assertInvalidJson($json);
    }

    /** @return iterable<string, array{string}> */
    public static function malformed(): iterable
    {
        yield 'empty' => [''];
        yield 'only whitespace' => [" \n\t "];
        yield 'unterminated object' => ['{'];
        yield 'unterminated object after a member' => ['{"a": 1'];
        yield 'unterminated list' => ['[1, 2'];
        yield 'unterminated string' => ['"abc'];
        yield 'trailing comma in an object' => ['{"a": 1,}'];
        yield 'trailing comma in a list' => ['[1,]'];
        yield 'leading comma' => ['[,1]'];
        yield 'missing comma' => ['[1 2]'];
        yield 'missing colon' => ['{"a" 1}'];
        yield 'missing value' => ['{"a": }'];
        yield 'unquoted key' => ['{a: 1}'];
        yield 'single quotes' => ["{'a': 1}"];
        yield 'numeric key' => ['{1: 1}'];
        yield 'comment' => ['{"a": 1} // x'];
        yield 'block comment' => ['/* x */ {}'];
        yield 'truncated literal' => ['nul'];
        yield 'wrong case literal' => ['True'];
        yield 'literal prefix' => ['nullx'];
        yield 'raw newline in a string' => ["\"a\nb\""];
        yield 'raw tab in a string' => ["\"a\tb\""];
        yield 'raw control character in a string' => ["\"a\x01b\""];
        yield 'invalid escape' => ['"\x41"'];
        yield 'escape of a single quote' => ["\"\\'\""];
        yield 'short unicode escape' => ['"\u12"'];
        yield 'non hex unicode escape' => ['"\u12zz"'];
        yield 'unfinished escape' => ['"abc\\'];
        yield 'not json' => ['hello'];
    }

    #[DataProvider('malformed')]
    public function testMalformedDocumentError(string $json): void
    {
        $this->assertInvalidJson($json);
    }
}
