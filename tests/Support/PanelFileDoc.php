<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * A decoded panel file (or any JSON tree) with path access, so tests can read and change deep members without
 * untyped nested array offsets. Paths are the violation paths of the API: `content.rails[0].elements[7].phases`;
 * the key order of the document is kept. Immutable: every change returns a new document.
 */
final readonly class PanelFileDoc
{
    /** Passed as a value to with(): the member is removed instead of set. */
    public const string REMOVE = "\0remove";

    /** @param array<array-key, mixed> $data */
    private function __construct(private array $data) {}

    public static function fixture(string $relative): self
    {
        return self::parse(PanelExchangeFixtures::raw($relative));
    }

    public static function parse(string $json): self
    {
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        if (!\is_array($data)) {
            throw new \InvalidArgumentException('The JSON is not an object or a list.');
        }

        return new self($data);
    }

    /** @param array<array-key, mixed> $data */
    public static function of(array $data): self
    {
        return new self($data);
    }

    public function get(string $path): mixed
    {
        $node = $this->data;
        foreach (self::segments($path) as $key) {
            if (!\is_array($node) || !\array_key_exists($key, $node)) {
                throw new \OutOfBoundsException(\sprintf('No member "%s" (at "%s").', $path, $key));
            }
            $node = $node[$key];
        }

        return $node;
    }

    /** The string member at the path (fails when it is not a string). */
    public function string(string $path): string
    {
        $value = $this->get($path);

        return \is_string($value) ? $value : throw new \InvalidArgumentException(\sprintf('"%s" is not a string.', $path));
    }

    /**
     * The string values of one member of every item of the list at the path.
     *
     * @return list<string>
     */
    public function strings(string $path, string $member): array
    {
        return array_map(
            static fn(mixed $value): string => \is_string($value) ? $value : throw new \InvalidArgumentException('Not a string.'),
            $this->column($path, $member),
        );
    }

    public function has(string $path): bool
    {
        try {
            $this->get($path);

            return true;
        } catch (\OutOfBoundsException) {
            return false;
        }
    }

    /** The sub-document at the path (an object or a list). */
    public function at(string $path): self
    {
        $node = '' === $path ? $this->data : $this->get($path);
        if (!\is_array($node)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not an object or a list.', $path));
        }

        return new self($node);
    }

    public function count(string $path = ''): int
    {
        return \count($this->at($path)->data);
    }

    /** @return list<array-key> */
    public function keys(string $path = ''): array
    {
        return array_keys($this->at($path)->data);
    }

    /**
     * The values of one member of every item of the list at the path.
     *
     * @return list<mixed>
     */
    public function column(string $path, string $member): array
    {
        $values = [];
        foreach ($this->at($path)->data as $item) {
            if (!\is_array($item)) {
                throw new \InvalidArgumentException('Not a list of objects.');
            }
            $values[] = $item[$member] ?? null;
        }

        return $values;
    }

    /** Sets the member (adds it when it is new) or removes it when the value is REMOVE; `path[]` appends to a list. */
    public function with(string $path, mixed $value): self
    {
        return new self(self::change($this->data, self::segments($path), $value));
    }

    /**
     * @param list<array{string, mixed}> $changes path => value pairs
     */
    public function withAll(array $changes): self
    {
        $doc = $this;
        foreach ($changes as [$path, $value]) {
            $doc = $doc->with($path, $value);
        }

        return $doc;
    }

    public function without(string $path): self
    {
        return $this->with($path, self::REMOVE);
    }

    /** @return array<array-key, mixed> */
    public function toArray(): array
    {
        return $this->data;
    }

    public function json(): string
    {
        return json_encode($this->data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function pretty(): string
    {
        return json_encode($this->data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return list<int|string> */
    private static function segments(string $path): array
    {
        $segments = [];
        foreach (explode('.', $path) as $part) {
            if ('' === $part) {
                continue;
            }
            if (1 !== preg_match('/^([^\[\]]*)((?:\[\d*\])*)$/', $part, $m)) {
                throw new \InvalidArgumentException('Bad path ' . $path);
            }
            if ('' !== $m[1]) {
                $segments[] = $m[1];
            }
            preg_match_all('/\[(\d*)\]/', $m[2], $indexes);
            foreach ($indexes[1] as $index) {
                $segments[] = '' === $index ? '[]' : (int) $index;
            }
        }

        return $segments;
    }

    /**
     * @param array<array-key, mixed> $node
     * @param list<int|string>        $segments
     *
     * @return array<array-key, mixed>
     */
    private static function change(array $node, array $segments, mixed $value): array
    {
        $key = array_shift($segments);
        if (null === $key) {
            throw new \InvalidArgumentException('Empty path.');
        }
        if ('[]' === $key) {
            if ([] !== $segments) {
                throw new \InvalidArgumentException('Append (`[]`) must be the last segment.');
            }
            $node[] = $value;

            return $node;
        }
        if ([] === $segments) {
            if (self::REMOVE === $value) {
                $wasList = array_is_list($node);
                unset($node[$key]);

                return $wasList ? array_values($node) : $node;
            }
            $node[$key] = $value;

            return $node;
        }
        $child = $node[$key] ?? null;
        if (!\is_array($child)) {
            throw new \OutOfBoundsException(\sprintf('No object or list at "%s".', (string) $key));
        }
        $node[$key] = self::change($child, $segments, $value);

        return $node;
    }
}
