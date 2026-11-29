<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\Panel\BusbarType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Feed roles per busbar type (`panel-domain`, "Busbars"): 0 = L/L1, 1 = N, 2 = L2, 3 = L3, in drawing order. */
#[CoversClass(BusbarType::class)]
final class BusbarTypeTest extends TestCase
{
    /** @return iterable<string, array{BusbarType, list<int>, bool, bool}> */
    public static function table(): iterable
    {
        yield 'L' => [BusbarType::L, [0], false, false];
        yield 'LN' => [BusbarType::LN, [0, 1], false, true];
        yield 'L3' => [BusbarType::L3, [0, 2, 3], true, false];
        yield 'L3N' => [BusbarType::L3N, [0, 2, 3, 1], true, true];
    }

    /** @param list<int> $feeds */
    #[DataProvider('table')]
    public function testFeedsRotatesAndNeutralSuccess(BusbarType $type, array $feeds, bool $rotates, bool $hasNeutral): void
    {
        self::assertSame($feeds, $type->feeds());
        self::assertSame($feeds, array_values(array_unique($feeds)));
        self::assertSame([0, 2, 3], $type->phaseFeeds(), 'Rotation order L1, L2, L3.');
        self::assertSame($rotates, $type->rotates());
        self::assertSame($hasNeutral, $type->hasNeutral());
    }

    public function testFeedsAreUniqueRolesWithinZeroToThreeSuccess(): void
    {
        foreach (BusbarType::cases() as $type) {
            self::assertSame($type->feeds(), array_values(array_unique($type->feeds())), $type->value);
            self::assertSame([], array_diff($type->feeds(), [0, 1, 2, 3]), $type->value);
            self::assertSame(0, $type->feeds()[0], 'Feed 0 (L / L1) is always the first drawn feed.');
        }
    }

    #[DataProvider('unknownValues')]
    public function testUnknownTypeError(string $value): void
    {
        self::assertNull(BusbarType::tryFrom($value));
    }

    /** @return iterable<string, array{string}> */
    public static function unknownValues(): iterable
    {
        yield 'lower case' => ['l3'];
        yield 'three-phase with N in front' => ['NL3'];
        yield 'L2' => ['L2'];
        yield 'empty' => [''];
    }
}
