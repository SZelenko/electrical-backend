<?php

declare(strict_types=1);

namespace App\Tests\Functional\Panel;

use App\Entity\Panel\PanelWire;
use App\Tests\Support\PanelContentBuilder as B;
use Doctrine\DBAL\Exception\DriverException;
use App\Tests\Support\PanelShapes;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The `panel_wire.params` JSONB column: the DB shape CHECK and the save / GET round trip.
 * JSONB reorders keys, so decoded arrays are compared, never the raw JSON text.
 */
/**
 * @phpstan-import-type Content from PanelShapes
 */
final class PanelWireParamsTest extends PanelApiTestCase
{
    private const string CHECK = 'chk_panel_wire__params_shape';

    /** @return array<string, mixed> */
    private static function validParams(): array
    {
        return [
            'colour' => 'brown',
            'crossSection' => '2.5',
            'start' => ['kind' => 'cableWire', 'cableWireId' => B::uuid(11)],
            'end' => ['kind' => 'cableWire', 'cableWireId' => B::uuid(12)],
            'bends' => [],
        ];
    }

    /**
     * The sample content with a busbar (feeds 0/1 on element 31) and the given wires.
     *
     * @param list<array<string, mixed>> $wires
     *
     * @return Content
     */
    private static function content(array $wires): array
    {
        $content = B::sample();
        $content['rails'] = [B::rail(30, [B::element(31, 0, 2, 2), B::element(34, 2, 2, 2)], [B::block(32, 5, 1, 4)], 12.5, [B::busbar(60, 31, 2, 'LN')])];
        /** @var Content $content */
        $content = B::with($content, ['wires' => $wires]);

        return $content;
    }

    private function insertWire(string $panelId, string $paramsJson, int $position = 0): int
    {
        return (int) $this->connection()->executeStatement(
            'INSERT INTO panel_wire (id, panel_id, position, params) VALUES (?, ?, ?, ?::jsonb)',
            [B::uuid(900 + $position), $panelId, $position, $paramsJson],
        );
    }

    /** @return array<string, mixed> */
    private function storedParams(string $wireId): array
    {
        $json = $this->connection()->fetchOne('SELECT params FROM panel_wire WHERE id = ?', [$wireId]);
        self::assertIsString($json);
        $decoded = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    public function testDatabaseAcceptsValidParamsSuccess(): void
    {
        $panel = $this->createPanel($this->createVerifiedUser());

        self::assertSame(1, $this->insertWire($panel['id'], json_encode(self::validParams(), \JSON_THROW_ON_ERROR)));

        $bends = array_fill(0, PanelWire::MAX_BENDS, ['x' => 1.5, 'y' => 2.5]);
        self::assertSame(1, $this->insertWire($panel['id'], json_encode(['bends' => $bends] + self::validParams(), \JSON_THROW_ON_ERROR), 1), '50 bends is the limit.');
        self::assertSame(PanelWire::MAX_BENDS, $this->bendCount($panel['id']));
    }

    /** @return iterable<string, array{string}> */
    public static function badParams(): iterable
    {
        $valid = self::validParams();
        yield 'params is an array' => ['[]'];
        yield 'params is a string' => ['"x"'];
        yield 'params is a number' => ['5'];
        yield 'params is null' => ['null'];
        yield 'missing start' => [json_encode(array_diff_key($valid, ['start' => 1]), \JSON_THROW_ON_ERROR)];
        yield 'missing end' => [json_encode(array_diff_key($valid, ['end' => 1]), \JSON_THROW_ON_ERROR)];
        yield 'start not an object' => [json_encode(['start' => 'x'] + $valid, \JSON_THROW_ON_ERROR)];
        yield 'start null' => [json_encode(['start' => null] + $valid, \JSON_THROW_ON_ERROR)];
        yield 'start an array' => [json_encode(['start' => [1]] + $valid, \JSON_THROW_ON_ERROR)];
        yield 'end not an object' => [json_encode(['end' => 7] + $valid, \JSON_THROW_ON_ERROR)];
        yield 'missing bends' => [json_encode(array_diff_key($valid, ['bends' => 1]), \JSON_THROW_ON_ERROR)];
        yield 'bends not an array' => [json_encode(['bends' => 'none'] + $valid, \JSON_THROW_ON_ERROR)];
        yield 'bends an object' => [json_encode(['bends' => ['a' => 1]] + $valid, \JSON_THROW_ON_ERROR)];
        yield 'bends null' => [json_encode(['bends' => null] + $valid, \JSON_THROW_ON_ERROR)];
        yield 'MAX_BENDS + 1 bends' => [json_encode(['bends' => array_fill(0, PanelWire::MAX_BENDS + 1, ['x' => 1.0, 'y' => 2.0])] + $valid, \JSON_THROW_ON_ERROR)];
    }

    #[DataProvider('badParams')]
    public function testDatabaseRejectsBadParamsOnInsertError(string $paramsJson): void
    {
        $panel = $this->createPanel($this->createVerifiedUser());

        try {
            $this->insertWire($panel['id'], $paramsJson);
            self::fail(self::CHECK . ' must reject: ' . $paramsJson);
        } catch (DriverException $e) {
            self::assertStringContainsString(self::CHECK, $e->getMessage());
        }
    }

    /** @return iterable<string, array{string}> */
    public static function badUpdates(): iterable
    {
        yield 'start removed' => ["UPDATE panel_wire SET params = params - 'start'"];
        yield 'end replaced by a number' => ["UPDATE panel_wire SET params = jsonb_set(params, '{end}', '1')"];
        yield 'bends replaced by a string' => ["UPDATE panel_wire SET params = jsonb_set(params, '{bends}', '\"x\"')"];
        yield 'bends grown to 51' => ["UPDATE panel_wire SET params = jsonb_set(params, '{bends}', (SELECT jsonb_agg('{\"x\":1.0,\"y\":2.0}'::jsonb) FROM generate_series(1, " . (PanelWire::MAX_BENDS + 1) . ")))"];
        yield 'params replaced by an array' => ["UPDATE panel_wire SET params = '[]'::jsonb"];
    }

    #[DataProvider('badUpdates')]
    public function testDatabaseRejectsBadParamsOnUpdateError(string $sql): void
    {
        $panel = $this->createPanel($this->createVerifiedUser());
        $this->insertWire($panel['id'], json_encode(self::validParams(), \JSON_THROW_ON_ERROR));

        try {
            $this->connection()->executeStatement($sql . ' WHERE id = ?', [B::uuid(900)]);
            self::fail(self::CHECK . ' must reject: ' . $sql);
        } catch (DriverException $e) {
            self::assertStringContainsString(self::CHECK, $e->getMessage());
        }
    }

    public function testSaveThenGetKeepsEndpointsAndBendsExactSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $bends = [['x' => 256.3, 'y' => 222.0], ['x' => 99999.9, 'y' => 0.1], ['x' => 222.0, 'y' => 99999.9], ['x' => 0.1, 'y' => 0.1]];
        $content = self::content([
            B::wire(40, B::cableWireEnd(11), B::poleEnd(31, 1, 'input'), $bends),
            B::wire(41, B::poleEnd(31, 0, 'output'), B::terminalEnd(32, 2, 'right'), [['x' => 10.5, 'y' => 20.0]]),
            B::wire(42, B::busbarEnd(60, 1), B::cableWireEnd(21)),
            B::wire(43, B::terminalEnd(32, 0, 'left'), B::cableWireEnd(12)),
        ]);

        $put = $this->saveContent($user, $panel['id'], $content);
        $get = $this->panelBody($this->panelApi('GET', '/panels/' . $panel['id'], $user));

        foreach ([$put, $get] as $body) {
            $wires = $body['content']['wires'];
            self::assertSame([B::uuid(40), B::uuid(41), B::uuid(42), B::uuid(43)], array_column($wires, 'id'), 'draw order');
            self::assertEquals($bends, $wires[0]['bends'], 'bend values and order');
            self::assertEquals([['x' => 10.5, 'y' => 20.0]], $wires[1]['bends']);
            self::assertSame([], $wires[2]['bends']);
            self::assertSame('pole', $wires[0]['end']['kind']);
            self::assertSame([B::uuid(31), 1, 'input'], [$wires[0]['end']['elementId'] ?? null, $wires[0]['end']['poleIndex'] ?? null, $wires[0]['end']['side'] ?? null]);
            self::assertSame(['terminal', B::uuid(32), 2, 'right'], [$wires[1]['end']['kind'], $wires[1]['end']['terminalBlockId'] ?? null, $wires[1]['end']['terminalIndex'] ?? null, $wires[1]['end']['contactSide'] ?? null]);
            self::assertSame(['busbar', B::uuid(60), 1], [$wires[2]['start']['kind'], $wires[2]['start']['busbarId'] ?? null, $wires[2]['start']['feedIndex'] ?? null]);
            self::assertSame(['cableWire', B::uuid(21)], [$wires[2]['end']['kind'], $wires[2]['end']['cableWireId'] ?? null]);
        }
        self::assertEquals($put['content'], $get['content']);
        self::assertSame(5, $this->bendCount($panel['id']));
    }

    public function testStoredParamsHaveExactlyTheDocumentedKeysSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $content = self::content([
            B::wire(40, B::cableWireEnd(11), B::poleEnd(31, 1, 'input'), [['x' => 256.3, 'y' => 222.0]]),
            B::wire(41, B::poleEnd(31, 0, 'output'), B::terminalEnd(32, 2, 'right')),
            B::wire(42, B::busbarEnd(60, 1), B::cableWireEnd(21)),
        ]);
        $this->saveContent($user, $panel['id'], $content);

        self::assertEquals(
            [
                'colour' => 'brown',
                'crossSection' => '2.5',
                'start' => ['kind' => 'cableWire', 'cableWireId' => B::uuid(11)],
                'end' => ['kind' => 'pole', 'elementId' => B::uuid(31), 'poleIndex' => 1, 'side' => 'input'],
                'bends' => [['x' => 256.3, 'y' => 222.0]],
            ],
            $this->storedParams(B::uuid(40)),
        );
        self::assertEquals(
            [
                'colour' => 'brown',
                'crossSection' => '2.5',
                'start' => ['kind' => 'pole', 'elementId' => B::uuid(31), 'poleIndex' => 0, 'side' => 'output'],
                'end' => ['kind' => 'terminal', 'terminalBlockId' => B::uuid(32), 'terminalIndex' => 2, 'contactSide' => 'right'],
                'bends' => [],
            ],
            $this->storedParams(B::uuid(41)),
        );
        self::assertEquals(
            [
                'colour' => 'brown',
                'crossSection' => '2.5',
                'start' => ['kind' => 'busbar', 'busbarId' => B::uuid(60), 'feedIndex' => 1],
                'end' => ['kind' => 'cableWire', 'cableWireId' => B::uuid(21)],
                'bends' => [],
            ],
            $this->storedParams(B::uuid(42)),
        );
        // No null anywhere: the key sets are exact (assertEquals above) and no wire holds a null value.
        self::assertSame(0, $this->sqlInt("SELECT COUNT(*) FROM panel_wire WHERE params::text LIKE '%null%'"));
    }

    public function testSaveWithTooManyBendsIsRejectedAndNothingStoredError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $content = B::sample();
        $content['wires'][0]['bends'] = array_fill(0, PanelWire::MAX_BENDS + 1, ['x' => 1.0, 'y' => 2.0]);

        $response = $this->putContent($user, $panel['id'], $content);

        self::assertSame(422, $response->getStatusCode(), $response->getContent(false));
        self::assertSame(0, $this->countRows('panel_wire', $panel['id']));
        self::assertSame(1, $this->storedVersion($panel['id']));
    }
}
