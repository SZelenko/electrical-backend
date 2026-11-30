<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * Reads `shared/fixtures/panel-exchange/` (the panel files shared with the offline Java edition's tests) and
 * compares panel files / contents modulo ids.
 */
final class PanelExchangeFixtures
{
    private const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    private function __construct() {}

    public static function dir(): string
    {
        return \dirname(__DIR__, 2) . '/../shared/fixtures/panel-exchange';
    }

    /** The raw bytes of a fixture, e.g. `valid/full.json`. */
    public static function raw(string $relative): string
    {
        $bytes = file_get_contents(self::dir() . '/' . $relative);
        if (false === $bytes) {
            throw new \RuntimeException('Cannot read the fixture ' . $relative);
        }

        return $bytes;
    }

    /**
     * The fixture as a nested array (objects as associative arrays: key order is kept).
     *
     * @return array<string, mixed>
     */
    public static function decode(string $relative): array
    {
        /** @var array<string, mixed> $data */
        $data = json_decode(self::raw($relative), true, 512, JSON_THROW_ON_ERROR);

        return $data;
    }

    /** @return list<string> file names (`valid/x.json`) */
    public static function validFiles(): array
    {
        $files = array_map(static fn(string $f): string => 'valid/' . basename($f), glob(self::dir() . '/valid/*.json') ?: []);
        sort($files);

        return $files;
    }

    /**
     * file name => expected backend violation, from `invalid/expected.json`.
     *
     * @return array<string, array{code: string, propertyPath: string, note: string}>
     */
    public static function expectedInvalid(): array
    {
        $data = self::decode('invalid/expected.json');
        unset($data['_comment']);

        /** @var array<string, array{code: string, propertyPath: string, note: string}> $data */
        return $data;
    }

    /**
     * The value with every UUID string replaced by `#n` (n = order of first appearance, depth first), so two
     * trees that differ only in their ids (and are otherwise identical, key order included) become equal.
     */
    public static function withoutIds(mixed $value): mixed
    {
        $seen = [];

        return self::canonical($value, $seen);
    }

    /**
     * @param array<string, string> $seen
     */
    private static function canonical(mixed $value, array &$seen): mixed
    {
        if (\is_string($value) && 1 === preg_match(self::UUID, $value)) {
            return '#' . ($seen[$value] ??= (string) \count($seen));
        }
        if (\is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) {
                $result[$key] = self::canonical($item, $seen);
            }

            return $result;
        }

        return $value;
    }

    /**
     * Every UUID string found anywhere in the value.
     *
     * @param array<array-key, mixed> $value
     *
     * @return list<string>
     */
    public static function idsIn(array $value): array
    {
        $ids = [];
        array_walk_recursive($value, static function (mixed $item) use (&$ids): void {
            if (\is_string($item) && 1 === preg_match(self::UUID, $item)) {
                $ids[] = $item;
            }
        });

        return $ids;
    }
}
