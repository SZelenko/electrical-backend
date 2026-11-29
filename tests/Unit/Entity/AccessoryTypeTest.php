<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\Panel\AccessoryType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The terminal table of the accessories (`panel-domain`, "Accessories"): role index 0 = L/L1, 1 = L2, 2 = L3, 3 = N, 4 = PE. */
#[CoversClass(AccessoryType::class)]
final class AccessoryTypeTest extends TestCase
{
    /** @return iterable<string, array{AccessoryType, ?int, list<int>, list<int>}> */
    public static function terminalTable(): iterable
    {
        yield 'spd 1 phase' => [AccessoryType::Spd, 1, [0, 3], [4]];
        yield 'spd 3 phases' => [AccessoryType::Spd, 3, [0, 1, 2, 3], [4]];
        yield 'socket' => [AccessoryType::Socket, null, [0, 3, 4], []];
        yield 'lamp 1 phase' => [AccessoryType::Lamp, 1, [0, 3], []];
        yield 'lamp 3 phases' => [AccessoryType::Lamp, 3, [0, 1, 2, 3], []];
    }

    /**
     * @param list<int> $input
     * @param list<int> $output
     */
    #[DataProvider('terminalTable')]
    public function testTerminalsSuccess(AccessoryType $type, ?int $phases, array $input, array $output): void
    {
        self::assertSame(['input' => $input, 'output' => $output], $type->terminals($phases));
    }

    public function testSocketIgnoresPhasesSuccess(): void
    {
        self::assertSame(AccessoryType::Socket->terminals(null), AccessoryType::Socket->terminals(3));
    }

    /** @return iterable<string, array{AccessoryType, ?int}> */
    public static function singlePhaseFallbacks(): iterable
    {
        yield 'spd null' => [AccessoryType::Spd, null];
        yield 'spd 2' => [AccessoryType::Spd, 2];
        yield 'lamp null' => [AccessoryType::Lamp, null];
        yield 'lamp 0' => [AccessoryType::Lamp, 0];
    }

    #[DataProvider('singlePhaseFallbacks')]
    public function testUnknownPhasesFallBackToSinglePhaseError(AccessoryType $type, ?int $phases): void
    {
        self::assertSame($type->terminals(1), $type->terminals($phases));
    }

    public function testHasPhasesSuccess(): void
    {
        self::assertTrue(AccessoryType::Spd->hasPhases());
        self::assertTrue(AccessoryType::Lamp->hasPhases());
        self::assertFalse(AccessoryType::Socket->hasPhases());
    }

    public function testWireValuesSuccess(): void
    {
        self::assertSame(['spd', 'socket', 'lamp'], array_map(static fn(AccessoryType $t): string => $t->value, AccessoryType::cases()));
    }

    /** @return iterable<string, array{string}> */
    public static function unknownValues(): iterable
    {
        yield 'unknown' => ['fuse'];
        yield 'wrong case' => ['SPD'];
        yield 'empty' => [''];
    }

    #[DataProvider('unknownValues')]
    public function testUnknownWireValueError(string $value): void
    {
        self::assertNull(AccessoryType::tryFrom($value));
    }

    public function testNoTerminalIsListedOnBothSidesError(): void
    {
        foreach (AccessoryType::cases() as $type) {
            foreach ([1, 3] as $phases) {
                $terminals = $type->terminals($phases);
                self::assertSame([], array_intersect($terminals['input'], $terminals['output']), $type->value);
            }
        }
    }
}
