<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\Panel\Panel;
use App\Entity\Panel\PanelWire;
use App\Entity\Panel\TerminalSide;
use App\Entity\Panel\WireColour;
use App\Entity\Panel\WireCrossSection;
use App\Entity\Panel\WireEndpoint;
use App\Entity\User;
use App\Panel\PanelName;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(PanelWire::class)]
final class PanelWireTest extends TestCase
{
    /** @param list<array{x: float, y: float}> $bends */
    private function wire(array $bends = []): PanelWire
    {
        $now = new \DateTimeImmutable('2026-11-29 12:00:00');
        $panel = new Panel(new User('a@example.com', 'hash', $now), new PanelName('Main', 'main'), $now);

        return new PanelWire(
            Uuid::v7(),
            $panel,
            0,
            WireColour::GreenYellow,
            WireCrossSection::Mm2_5,
            WireEndpoint::pole('e1', 1, TerminalSide::Output),
            WireEndpoint::cableWire('w1'),
            $bends,
        );
    }

    /** @return array<string, mixed> */
    private function params(PanelWire $wire): array
    {
        /** @var array<string, mixed> $params */
        $params = new \ReflectionProperty(PanelWire::class, 'params')->getValue($wire);

        return $params;
    }

    private function corrupt(PanelWire $wire, string $key, mixed $value): void
    {
        $params = $this->params($wire);
        $params[$key] = $value;
        new \ReflectionProperty(PanelWire::class, 'params')->setValue($wire, $params);
    }

    public function testConstructorBuildsDocumentedParamsShapeSuccess(): void
    {
        $wire = $this->wire([['x' => 256.3, 'y' => 222.0], ['x' => 0.1, 'y' => 99999.9]]);

        self::assertSame(
            [
                'colour' => 'green-yellow',
                'crossSection' => '2.5',
                'start' => ['kind' => 'pole', 'elementId' => 'e1', 'poleIndex' => 1, 'side' => 'output'],
                'end' => ['kind' => 'cableWire', 'cableWireId' => 'w1'],
                'bends' => [['x' => 256.3, 'y' => 222.0], ['x' => 0.1, 'y' => 99999.9]],
            ],
            $this->params($wire),
        );
        self::assertNotContains(null, array_merge($this->params($wire), $this->params($wire)['start'], $this->params($wire)['end']));
    }

    public function testReadersReturnTypedValuesSuccess(): void
    {
        $wire = $this->wire([['x' => 1.5, 'y' => 2.5]]);

        self::assertSame(WireColour::GreenYellow, $wire->colour());
        self::assertSame(WireCrossSection::Mm2_5, $wire->crossSection());
        self::assertEquals(WireEndpoint::pole('e1', 1, TerminalSide::Output), $wire->start());
        self::assertEquals(WireEndpoint::cableWire('w1'), $wire->end());
        self::assertSame([['x' => 1.5, 'y' => 2.5]], $wire->bends());
    }

    public function testNoBendsIsAnEmptyArraySuccess(): void
    {
        $wire = $this->wire();

        self::assertSame([], $this->params($wire)['bends']);
        self::assertSame([], $wire->bends());
    }

    /** @return iterable<string, array{float, float}> */
    public static function roundedBends(): iterable
    {
        yield 'two decimals up' => [10.26, 10.3];
        yield 'two decimals down' => [10.24, 10.2];
        yield 'float noise' => [0.1 + 0.2, 0.3];
        yield 'many decimals' => [99999.8999999, 99999.9];
    }

    #[DataProvider('roundedBends')]
    public function testBendsAreRoundedToOneDecimalSuccess(float $given, float $stored): void
    {
        $wire = $this->wire([['x' => $given, 'y' => $given]]);

        self::assertSame([['x' => $stored, 'y' => $stored]], $this->params($wire)['bends']);
        self::assertSame([['x' => $stored, 'y' => $stored]], $wire->bends());
    }

    public function testExactlyMaxBendsSuccess(): void
    {
        $wire = $this->wire(array_fill(0, PanelWire::MAX_BENDS, ['x' => 1.0, 'y' => 2.0]));

        self::assertCount(50, $wire->bends());
    }

    public function testTooManyBendsError(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->wire(array_fill(0, PanelWire::MAX_BENDS + 1, ['x' => 1.0, 'y' => 2.0]));
    }

    public function testBendsReturnsFloatsEvenIfStoredAsIntSuccess(): void
    {
        $wire = $this->wire();
        $this->corrupt($wire, 'bends', [['x' => 222, 'y' => 0]]);

        $bends = $wire->bends();

        self::assertSame([['x' => 222.0, 'y' => 0.0]], $bends);
    }

    /** @return iterable<string, array{string, mixed, string}> */
    public static function corruptParams(): iterable
    {
        yield 'colour missing' => ['colour', null, 'colour'];
        yield 'colour not a string' => ['colour', 5, 'colour'];
        yield 'crossSection missing' => ['crossSection', null, 'crossSection'];
        yield 'crossSection not a string' => ['crossSection', 2.5, 'crossSection'];
        yield 'start missing' => ['start', null, 'start'];
        yield 'start not an object' => ['start', 'pole', 'start'];
        yield 'end missing' => ['end', null, 'end'];
        yield 'end with extra key' => ['end', ['kind' => 'cableWireId', 'x' => 1], 'end'];
        yield 'colour unknown' => ['colour', 'pink', 'colour'];
        yield 'crossSection unknown' => ['crossSection', '3', 'crossSection'];
        yield 'start side unknown' => ['start', ['kind' => 'pole', 'elementId' => 'e1', 'poleIndex' => 0, 'side' => 'middle'], 'start'];
        yield 'end contactSide unknown' => ['end', ['kind' => 'terminal', 'terminalBlockId' => 'b1', 'terminalIndex' => 0, 'contactSide' => 'middle'], 'end'];
        yield 'bends missing' => ['bends', null, 'bends'];
        yield 'bends not an array' => ['bends', 'none', 'bends'];
        yield 'bend not an object' => ['bends', [5], 'bends'];
        yield 'bend without y' => ['bends', [['x' => 1.0]], 'bends'];
        yield 'bend with string x' => ['bends', [['x' => '1', 'y' => 1.0]], 'bends'];
    }

    #[DataProvider('corruptParams')]
    public function testReadersOnCorruptParamsError(string $key, mixed $value, string $reader): void
    {
        $wire = $this->wire();
        $this->corrupt($wire, $key, $value);

        $this->expectException(\LogicException::class);

        match ($reader) {
            'colour' => $wire->colour(),
            'crossSection' => $wire->crossSection(),
            'start' => $wire->start(),
            'end' => $wire->end(),
            default => $wire->bends(),
        };
    }
}
