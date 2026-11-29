<?php

declare(strict_types=1);

namespace App\Tests\Unit\Panel;

use App\Entity\Panel\AccessoryType;
use App\Entity\Panel\AtsState;
use App\Entity\Panel\DeviceStyle;
use App\Entity\Panel\ElementKind;
use App\Panel\Content\ElementDto;
use App\Panel\Content\PoleDto;
use App\Panel\ElementTerminals;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Terminal counts per element: an ATS has 4 / 2 (1 phase) or 8 / 4 (3 phases) inputs / outputs. */
#[CoversClass(ElementTerminals::class)]
final class ElementTerminalsTest extends TestCase
{
    private static function ats(?int $phases): ElementDto
    {
        return new ElementDto(ElementKind::Ats, 'a', 0, 4, '', '', false, null, null, AtsState::A, null, null, $phases);
    }

    /** @return iterable<string, array{?int, int, int}> */
    public static function atsCounts(): iterable
    {
        yield 'phases 1' => [1, 4, 2];
        yield 'phases absent / null is 1' => [null, 4, 2];
        yield 'phases 3' => [3, 8, 4];
    }

    #[DataProvider('atsCounts')]
    public function testAtsCountsByPhasesSuccess(?int $phases, int $inputs, int $outputs): void
    {
        $terminals = ElementTerminals::of(self::ats($phases));

        self::assertSame($inputs, $terminals->inputs);
        self::assertSame($outputs, $terminals->outputs);
        self::assertFalse($terminals->coil);
        self::assertNull($terminals->accessory);
    }

    public function testAtsConstantsSuccess(): void
    {
        self::assertSame([4, 2, 8, 4], [ElementTerminals::ATS_INPUTS, ElementTerminals::ATS_OUTPUTS, ElementTerminals::ATS_INPUTS_3P, ElementTerminals::ATS_OUTPUTS_3P]);
    }

    /** @return iterable<string, array{int}> */
    public static function invalidPhases(): iterable
    {
        yield '0' => [0];
        yield '2' => [2];
        yield '5' => [5];
        yield 'negative' => [-1];
    }

    /** An invalid `phases` is reported on the element only: it gets the wide 3-phase ranges so no terminal violation piles on. */
    #[DataProvider('invalidPhases')]
    public function testAtsWithInvalidPhasesGetsTheWideRangesError(int $phases): void
    {
        $terminals = ElementTerminals::of(self::ats($phases));

        self::assertSame([8, 4], [$terminals->inputs, $terminals->outputs]);
    }

    public function testDeviceAndAccessoryAreIndependentOfAtsPhasesSuccess(): void
    {
        $device = new ElementDto(ElementKind::Device, 'd', 0, 1, '', '', false, true, [new PoleDto(false), new PoleDto(false)], null, DeviceStyle::Contactor);
        $terminals = ElementTerminals::of($device);
        self::assertSame([2, 2, true], [$terminals->inputs, $terminals->outputs, $terminals->coil]);

        $spd = new ElementDto(ElementKind::Accessory, 's', 0, 4, '', '', false, null, null, null, null, AccessoryType::Spd, 3);
        $terminals = ElementTerminals::of($spd);
        self::assertSame([0, 0], [$terminals->inputs, $terminals->outputs]);
        self::assertSame(['input' => [0, 1, 2, 3], 'output' => [4]], $terminals->accessory);
    }
}
