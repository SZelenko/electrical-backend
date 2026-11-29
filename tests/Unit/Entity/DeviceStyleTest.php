<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\Panel\DeviceStyle;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(DeviceStyle::class)]
final class DeviceStyleTest extends TestCase
{
    /** @return iterable<string, array{DeviceStyle, bool}> */
    public static function styles(): iterable
    {
        yield 'breaker' => [DeviceStyle::Breaker, false];
        yield 'rcd' => [DeviceStyle::Rcd, false];
        yield 'voltageRelay' => [DeviceStyle::VoltageRelay, false];
        yield 'rcbo' => [DeviceStyle::Rcbo, false];
        yield 'switch' => [DeviceStyle::Switch, false];
        yield 'contactor' => [DeviceStyle::Contactor, true];
        yield 'impulseRelay' => [DeviceStyle::ImpulseRelay, true];
    }

    #[DataProvider('styles')]
    public function testHasCoilSuccess(DeviceStyle $style, bool $coil): void
    {
        self::assertSame($coil, $style->hasCoil());
    }

    public function testEveryStyleIsCoveredAndWireValuesAreStableSuccess(): void
    {
        self::assertCount(\count(DeviceStyle::cases()), iterator_to_array(self::styles()));
        self::assertSame(
            ['breaker', 'rcd', 'voltageRelay', 'rcbo', 'switch', 'contactor', 'impulseRelay'],
            array_map(static fn(DeviceStyle $s): string => $s->value, DeviceStyle::cases()),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function unknownValues(): iterable
    {
        yield 'unknown' => ['fuse'];
        yield 'wrong case' => ['Contactor'];
    }

    #[DataProvider('unknownValues')]
    public function testUnknownStyleIsRejectedError(string $value): void
    {
        self::assertNull(DeviceStyle::tryFrom($value));
    }
}
