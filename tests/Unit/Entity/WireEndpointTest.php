<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\Panel\ContactSide;
use App\Entity\Panel\EndpointKind;
use App\Entity\Panel\TerminalSide;
use App\Entity\Panel\WireEndpoint;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(WireEndpoint::class)]
final class WireEndpointTest extends TestCase
{
    /** @return iterable<string, array{WireEndpoint, array<string, int|string>}> */
    public static function endpoints(): iterable
    {
        yield 'pole' => [
            WireEndpoint::pole('e1', 3, TerminalSide::Output),
            ['kind' => 'pole', 'elementId' => 'e1', 'poleIndex' => 3, 'side' => 'output'],
        ];
        yield 'coil pole' => [
            WireEndpoint::pole('e1', 1, TerminalSide::Coil),
            ['kind' => 'pole', 'elementId' => 'e1', 'poleIndex' => 1, 'side' => 'coil'],
        ];
        yield 'terminal' => [
            WireEndpoint::terminal('b1', 0, ContactSide::Left),
            ['kind' => 'terminal', 'terminalBlockId' => 'b1', 'terminalIndex' => 0, 'contactSide' => 'left'],
        ];
        yield 'cable wire' => [
            WireEndpoint::cableWire('w1'),
            ['kind' => 'cableWire', 'cableWireId' => 'w1'],
        ];
        yield 'busbar' => [
            WireEndpoint::busbar('bb1', 2),
            ['kind' => 'busbar', 'busbarId' => 'bb1', 'feedIndex' => 2],
        ];
    }

    /** @param array<string, int|string> $expected */
    #[DataProvider('endpoints')]
    public function testToArrayAndFromArrayRoundTripSuccess(WireEndpoint $endpoint, array $expected): void
    {
        self::assertSame($expected, $endpoint->toArray());
        self::assertEquals($endpoint, WireEndpoint::fromArray($expected));
        self::assertSame($expected, WireEndpoint::fromArray($expected)->toArray());
    }

    public function testFromArrayIgnoresKeyOrderSuccess(): void
    {
        // jsonb returns keys in its own order.
        $endpoint = WireEndpoint::fromArray(['side' => 'input', 'poleIndex' => 0, 'kind' => 'pole', 'elementId' => 'e1']);

        self::assertSame(EndpointKind::Pole, $endpoint->kind);
        self::assertSame(['kind' => 'pole', 'elementId' => 'e1', 'poleIndex' => 0, 'side' => 'input'], $endpoint->toArray());
    }

    /** @return iterable<string, array{mixed}> */
    public static function corruptShapes(): iterable
    {
        yield 'null' => [null];
        yield 'string' => ['pole'];
        yield 'int' => [5];
        yield 'empty array' => [[]];
        yield 'missing kind' => [['elementId' => 'e1', 'poleIndex' => 0, 'side' => 'input']];
        yield 'kind not a string' => [['kind' => 1, 'cableWireId' => 'w1']];
        yield 'unknown kind' => [['kind' => 'wire', 'cableWireId' => 'w1']];
        yield 'pole missing side' => [['kind' => 'pole', 'elementId' => 'e1', 'poleIndex' => 0]];
        yield 'pole missing elementId' => [['kind' => 'pole', 'poleIndex' => 0, 'side' => 'input']];
        yield 'terminal missing contactSide' => [['kind' => 'terminal', 'terminalBlockId' => 'b1', 'terminalIndex' => 0]];
        yield 'cableWire missing id' => [['kind' => 'cableWire']];
        yield 'busbar missing feedIndex' => [['kind' => 'busbar', 'busbarId' => 'bb1']];
        yield 'extra key' => [['kind' => 'cableWire', 'cableWireId' => 'w1', 'contactSide' => null]];
        yield 'foreign key instead of own' => [['kind' => 'busbar', 'busbarId' => 'bb1', 'feedIndex' => 0, 'side' => 'input']];
        yield 'pole with terminal keys' => [['kind' => 'pole', 'terminalBlockId' => 'b1', 'terminalIndex' => 0, 'contactSide' => 'left']];
        yield 'string index' => [['kind' => 'pole', 'elementId' => 'e1', 'poleIndex' => '0', 'side' => 'input']];
        yield 'float index' => [['kind' => 'busbar', 'busbarId' => 'bb1', 'feedIndex' => 1.0]];
        yield 'null index' => [['kind' => 'busbar', 'busbarId' => 'bb1', 'feedIndex' => null]];
        yield 'id not a string' => [['kind' => 'cableWire', 'cableWireId' => 7]];
        yield 'null id' => [['kind' => 'cableWire', 'cableWireId' => null]];
    }

    #[DataProvider('corruptShapes')]
    public function testFromArrayCorruptShapeError(mixed $data): void
    {
        $this->expectException(\LogicException::class);

        WireEndpoint::fromArray($data);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function unknownEnumValues(): iterable
    {
        yield 'unknown pole side' => [['kind' => 'pole', 'elementId' => 'e1', 'poleIndex' => 0, 'side' => 'middle']];
        yield 'contact side of a pole' => [['kind' => 'pole', 'elementId' => 'e1', 'poleIndex' => 0, 'side' => 'left']];
        yield 'unknown contact side' => [['kind' => 'terminal', 'terminalBlockId' => 'b1', 'terminalIndex' => 0, 'contactSide' => 'middle']];
        yield 'pole side as contact side' => [['kind' => 'terminal', 'terminalBlockId' => 'b1', 'terminalIndex' => 0, 'contactSide' => 'input']];
    }

    /** @param array<string, mixed> $data */
    #[DataProvider('unknownEnumValues')]
    public function testFromArrayUnknownEnumValueError(array $data): void
    {
        $this->expectException(\LogicException::class);

        WireEndpoint::fromArray($data);
    }
}
