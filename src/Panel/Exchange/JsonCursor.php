<?php

declare(strict_types=1);

namespace App\Panel\Exchange;

use App\Panel\PanelValidationException;
use App\Panel\Violation;

/**
 * A parsed JSON value together with its path (`content.rails[0].id`), with typed accessors that fail
 * with a violation carrying the path. Mirrors the reading rules of the Java edition (`JsonNodes`): an
 * object read with object() fails on every member the reader did not ask for.
 */
final class JsonCursor
{
    private const int INT_MIN = -2147483648;
    private const int INT_MAX = 2147483647;
    /** Longest member name echoed back in a violation path (a hostile file may use a huge key). */
    private const int MAX_KEY_ECHO = 60;

    /** @var array<string, true> */
    private array $read = [];

    public function __construct(
        private readonly mixed $value,
        private readonly string $path = '',
    ) {}

    public function field(string $name): self
    {
        $members = $this->members();
        if (!\array_key_exists($name, $members)) {
            throw $this->violation($this->childPath($name), 'import.missing_property', 'The property is missing.');
        }
        $this->read[$name] = true;

        return new self($members[$name], $this->childPath($name));
    }

    public function has(string $name): bool
    {
        return $this->value instanceof JsonObject && \array_key_exists($name, $this->value->members);
    }

    /**
     * @template T
     *
     * @param callable(self): T $reader
     *
     * @return T
     */
    public function object(callable $reader): mixed
    {
        $this->members();
        $result = $reader($this);
        foreach (array_keys($this->members()) as $name) {
            if (!isset($this->read[(string) $name])) {
                throw $this->violation($this->childPath(mb_strimwidth((string) $name, 0, self::MAX_KEY_ECHO, '…')), 'import.unknown_property', 'Unknown property.');
            }
        }

        return $result;
    }

    /**
     * @template T
     *
     * @param callable(self): T $reader
     *
     * @return list<T>
     */
    public function objects(callable $reader): array
    {
        return $this->list(static fn(self $item): mixed => $item->object($reader));
    }

    /**
     * @template T
     *
     * @param callable(self): T $reader
     *
     * @return list<T>
     */
    public function list(callable $reader): array
    {
        if (!\is_array($this->value)) {
            throw $this->typeViolation('array');
        }
        $result = [];
        foreach ($this->value as $i => $item) {
            $result[] = $reader(new self($item, \sprintf('%s[%d]', $this->path, $i)));
        }

        return $result;
    }

    public function isNull(): bool
    {
        return null === $this->value;
    }

    public function string(): string
    {
        return \is_string($this->value) ? $this->value : throw $this->typeViolation('string');
    }

    public function integer(): int
    {
        $value = $this->value;
        if (!\is_int($value) || $value < self::INT_MIN || $value > self::INT_MAX) {
            if (\is_int($value) || \is_float($value) || $value instanceof JsonBigInteger) {
                throw $this->violation($this->path, 'import.invalid_number', 'Must be an integer within the 32-bit range (no decimals or exponents).');
            }

            throw $this->typeViolation('integer');
        }

        return $value;
    }

    public function bool(): bool
    {
        return \is_bool($this->value) ? $this->value : throw $this->typeViolation('boolean');
    }

    /**
     * @template E of \BackedEnum
     *
     * @param class-string<E> $enum
     *
     * @return E
     */
    public function enum(string $enum): \BackedEnum
    {
        $text = $this->string();

        return $enum::tryFrom($text) ?? throw $this->violation($this->path, 'import.invalid_value', 'Unknown value.');
    }

    /** A UTC timestamp with whole-second precision, e.g. `2026-11-29T10:15:30Z`. */
    public function timestamp(): void
    {
        $text = $this->string();
        if (1 !== preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.0{1,9})?Z$/D', $text, $m)
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])
            || (int) $m[4] > 23 || (int) $m[5] > 59 || (int) $m[6] > 59) {
            throw $this->violation($this->path, 'import.invalid_value', 'Must be an ISO-8601 UTC timestamp with whole-second precision.');
        }
    }

    /** `1` or `3`. */
    public function phases(): int
    {
        $count = $this->integer();

        return 1 === $count || 3 === $count ? $count : throw $this->violation($this->path, 'import.invalid_value', 'Must be 1 or 3.');
    }

    public function path(): string
    {
        return $this->path;
    }

    public function value(): mixed
    {
        return $this->value;
    }

    /** @param array<string, scalar> $parameters */
    public function fail(string $code, string $message, array $parameters = []): PanelValidationException
    {
        return new PanelValidationException([new Violation($this->path, $code, $message, $parameters)]);
    }

    /** @return array<array-key, mixed> */
    private function members(): array
    {
        return $this->value instanceof JsonObject ? $this->value->members : throw $this->typeViolation('object');
    }

    private function childPath(string $name): string
    {
        return '' === $this->path ? $name : $this->path . '.' . $name;
    }

    private function typeViolation(string $expected): PanelValidationException
    {
        return new PanelValidationException([new Violation(
            $this->path,
            'import.invalid_type',
            \sprintf('Must be of type %s.', $expected),
            ['expected' => $expected],
        )]);
    }

    private function violation(string $path, string $code, string $message): PanelValidationException
    {
        return new PanelValidationException([new Violation($path, $code, $message)]);
    }
}
