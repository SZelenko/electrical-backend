<?php

declare(strict_types=1);

namespace App\Panel\Exchange;

use App\Panel\PanelValidationException;
use App\Panel\Violation;

/**
 * A strict JSON parser for the panel file: duplicate object keys, trailing data, a byte-order mark,
 * invalid UTF-8, unpaired surrogate escapes and nesting deeper than the limit are errors
 * (`import.invalid_json`). Objects become JsonObject, arrays lists, integers int (JsonBigInteger when
 * out of the int range), numbers with a fraction or an exponent float; the readers decide what is
 * acceptable where.
 */
final class StrictJsonParser
{
    public const int MAX_DEPTH = 32;

    private string $text = '';
    private int $length = 0;
    private int $pos = 0;

    /** @throws PanelValidationException */
    public function parse(string $text): mixed
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw self::fail('The document is not valid UTF-8.');
        }
        $this->text = $text;
        $this->length = \strlen($text);
        $this->pos = 0;

        $this->skipWhitespace();
        if ($this->pos >= $this->length) {
            throw self::fail('The document is empty.');
        }
        $value = $this->value(1);
        $this->skipWhitespace();
        if ($this->pos < $this->length) {
            throw $this->error('Unexpected data after the document.');
        }

        return $value;
    }

    private function value(int $depth): mixed
    {
        if ($this->pos >= $this->length) {
            throw $this->error('Unexpected end of the document.');
        }

        return match ($this->text[$this->pos]) {
            '{' => $this->object($depth),
            '[' => $this->list($depth),
            '"' => $this->string(),
            't' => $this->literal('true', true),
            'f' => $this->literal('false', false),
            'n' => $this->literal('null', null),
            default => $this->number(),
        };
    }

    private function object(int $depth): JsonObject
    {
        $this->enter($depth);
        ++$this->pos;
        $members = [];
        $this->skipWhitespace();
        if ($this->peek() === '}') {
            ++$this->pos;

            return new JsonObject($members);
        }
        while (true) {
            $this->skipWhitespace();
            if ($this->peek() !== '"') {
                throw $this->error('Expected a property name.');
            }
            $key = $this->string();
            if (\array_key_exists($key, $members)) {
                throw $this->error(\sprintf('Duplicate property "%s".', mb_strimwidth($key, 0, 60, '...')));
            }
            $this->skipWhitespace();
            $this->expect(':');
            $this->skipWhitespace();
            $members[$key] = $this->value($depth + 1);
            $this->skipWhitespace();
            if ($this->peek() === ',') {
                ++$this->pos;

                continue;
            }
            $this->expect('}');

            return new JsonObject($members);
        }
    }

    /** @return list<mixed> */
    private function list(int $depth): array
    {
        $this->enter($depth);
        ++$this->pos;
        $items = [];
        $this->skipWhitespace();
        if ($this->peek() === ']') {
            ++$this->pos;

            return $items;
        }
        while (true) {
            $this->skipWhitespace();
            $items[] = $this->value($depth + 1);
            $this->skipWhitespace();
            if ($this->peek() === ',') {
                ++$this->pos;

                continue;
            }
            $this->expect(']');

            return $items;
        }
    }

    private function enter(int $depth): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw $this->error(\sprintf('The document is nested deeper than %d levels.', self::MAX_DEPTH));
        }
    }

    private function string(): string
    {
        ++$this->pos; // opening quote
        $result = '';
        while (true) {
            $chunk = strcspn($this->text, "\"\\\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0a\x0b\x0c\x0d\x0e\x0f\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f", $this->pos);
            $result .= substr($this->text, $this->pos, $chunk);
            $this->pos += $chunk;
            if ($this->pos >= $this->length) {
                throw $this->error('Unterminated string.');
            }
            $char = $this->text[$this->pos];
            if ('"' === $char) {
                ++$this->pos;

                return $result;
            }
            if ('\\' !== $char) {
                throw $this->error('Unescaped control character in a string.');
            }
            ++$this->pos;
            $result .= $this->escape();
        }
    }

    private function escape(): string
    {
        $char = $this->text[$this->pos] ?? '';
        ++$this->pos;

        return match ($char) {
            '"' => '"',
            '\\' => '\\',
            '/' => '/',
            'b' => "\x08",
            'f' => "\x0c",
            'n' => "\n",
            'r' => "\r",
            't' => "\t",
            'u' => $this->unicodeEscape(),
            default => throw $this->error('Invalid escape sequence.'),
        };
    }

    private function unicodeEscape(): string
    {
        $code = $this->hex4();
        if ($code >= 0xD800 && $code <= 0xDBFF) {
            if (!str_starts_with(substr($this->text, $this->pos, 2), '\\u')) {
                throw $this->error('Unpaired surrogate escape.');
            }
            $this->pos += 2;
            $low = $this->hex4();
            if ($low < 0xDC00 || $low > 0xDFFF) {
                throw $this->error('Unpaired surrogate escape.');
            }
            $code = 0x10000 + (($code - 0xD800) << 10) + ($low - 0xDC00);
        } elseif ($code >= 0xDC00 && $code <= 0xDFFF) {
            throw $this->error('Unpaired surrogate escape.');
        }

        return mb_chr($code, 'UTF-8');
    }

    private function hex4(): int
    {
        $hex = substr($this->text, $this->pos, 4);
        if (1 !== preg_match('/^[0-9a-fA-F]{4}$/', $hex)) {
            throw $this->error('Invalid unicode escape.');
        }
        $this->pos += 4;

        return (int) hexdec($hex);
    }

    private function literal(string $word, ?bool $value): ?bool
    {
        if (substr($this->text, $this->pos, \strlen($word)) !== $word) {
            throw $this->error('Unexpected token.');
        }
        $this->pos += \strlen($word);

        return $value;
    }

    private function number(): int|float|JsonBigInteger
    {
        if (1 !== preg_match('/\G-?(?:0|[1-9][0-9]*)(\.[0-9]+)?([eE][+-]?[0-9]+)?/', $this->text, $m, 0, $this->pos)) {
            throw $this->error('Unexpected token.');
        }
        $token = $m[0];
        $this->pos += \strlen($token);
        if (1 === preg_match('/[.eE]/', $token)) {
            return (float) $token;
        }
        $int = (int) $token;
        if ((string) $int === $token || '-0' === $token) {
            return $int;
        }

        return new JsonBigInteger(str_starts_with($token, '-'));
    }

    private function skipWhitespace(): void
    {
        $this->pos += strspn($this->text, " \t\n\r", $this->pos);
    }

    private function peek(): string
    {
        return $this->text[$this->pos] ?? '';
    }

    private function expect(string $char): void
    {
        if ($this->peek() !== $char) {
            throw $this->error(\sprintf('Expected "%s".', $char));
        }
        ++$this->pos;
    }

    private function error(string $message): PanelValidationException
    {
        return self::fail(\sprintf('%s (at byte %d)', $message, $this->pos));
    }

    private static function fail(string $message): PanelValidationException
    {
        return new PanelValidationException([new Violation('', 'import.invalid_json', 'Malformed JSON: ' . $message)]);
    }
}
