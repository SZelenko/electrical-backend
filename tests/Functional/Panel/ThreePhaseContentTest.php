<?php

declare(strict_types=1);

namespace App\Tests\Functional\Panel;

use App\Tests\Support\Doc;
use App\Tests\Support\PanelContentBuilder as B;
use App\Tests\Support\PanelContentCases;
use App\Tests\Support\PanelShapes;
use App\Tests\Unit\Panel\ViolationCodesTest;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The three-phase modules through `PUT /panels/{id}/content`: ATS `phases` (1 | 3, 3-phase terminals 0..7 / 0..3),
 * busbar types L3 / L3N with feeds by role (0, 2, 3 and 1 on L3N), the grey colour, the exact violations and the
 * CHECK constraints of migration Version20261129190000.
 *
 * @phpstan-import-type Content from PanelShapes
 */
final class ThreePhaseContentTest extends PanelApiTestCase
{
    /** @return Content */
    private static function boundary(string $name): array
    {
        /** @var array<string, array{Content}> $cases */
        $cases = iterator_to_array(PanelContentCases::validBoundaries());

        return ($cases[$name] ?? self::fail("Unknown boundary case \"$name\"."))[0];
    }

    /**
     * Sample + 3-phase ATS 33 (offset 10, 4 modules) with a wire (cable wire 11-13) on every input 0..7 (wires 60-67) and a wire on every output 0..3 (70-73).
     *
     * @return Content
     */
    private static function atsThreePhase(): array
    {
        return self::boundary('ATS three-phase wired on all terminals');
    }

    /**
     * Devices 33 (1 pole), 34 (4 poles), 35 (2 poles), 36 (3 poles), L3 busbar 60 over 33 and 34, grey L3N busbar 61 over 35 and 36, wires 80-86 on every feed.
     *
     * @return Content
     */
    private static function busbars(): array
    {
        return self::boundary('L3 and L3N busbars wired on every feed');
    }

    /** @return iterable<string, array{array<string, mixed>, int}> request ATS payload changes, expected phases in the response */
    public static function atsPhases(): iterable
    {
        yield 'phases 1' => [['phases' => 1], 1];
        yield 'phases 3' => [['phases' => 3], 3];
        yield 'phases null' => [['phases' => null], 1];
        yield 'phases absent' => [[], 1];
    }

    /** @param array<string, mixed> $extra */
    #[DataProvider('atsPhases')]
    public function testAtsPhasesRoundTripSuccess(array $extra, int $expected): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $ats = B::ats(33, 10, 4);
        unset($ats['phases']);
        $content = B::with(B::sample(), ['rails.0.elements[]' => $extra + $ats]);

        $put = $this->saveContent($user, $panel['id'], $content);
        $get = $this->panelBody($this->panelApi('GET', '/panels/' . $panel['id'], $user));

        foreach ([$put, $get] as $body) {
            $element = array_column($body['content']['rails'][0]['elements'], null, 'id')[B::uuid(33)];
            self::assertArrayHasKey('phases', $element);
            self::assertSame($expected, $element['phases'] ?? null, 'A response always carries 1 or 3 for an ATS.');
            self::assertSame('ats', $element['kind']);
            self::assertNull($element['poles']);
        }
        self::assertSame($expected, $this->sqlInt('SELECT phases FROM element WHERE id = ?', [B::uuid(33)]));
        // a device keeps null
        self::assertNull($this->connection()->fetchOne('SELECT phases FROM element WHERE id = ?', [B::uuid(31)]) ?: null);
    }

    public function testAtsPhasesAreResentUnchangedOnResaveSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $first = $this->saveContent($user, $panel['id'], self::atsThreePhase());

        $second = $this->saveContent($user, $panel['id'], $first['content']);

        self::assertSame(3, $this->sqlInt('SELECT phases FROM element WHERE id = ?', [B::uuid(33)]));
        self::assertSame(3, $second['version']);
    }

    public function testThreePhaseAtsTerminalsRoundTripSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);

        $put = $this->saveContent($user, $panel['id'], self::atsThreePhase());
        $get = $this->panelBody($this->panelApi('GET', '/panels/' . $panel['id'], $user));

        foreach ([$put, $get] as $body) {
            $wires = array_column($body['content']['wires'], null, 'id');
            foreach (range(0, 7) as $i) {
                $end = $wires[B::uuid(60 + $i)]['end'];
                self::assertSame(['pole', B::uuid(33), $i, 'input'], [$end['kind'], $end['elementId'] ?? null, $end['poleIndex'] ?? null, $end['side'] ?? null], "input $i");
            }
            foreach (range(0, 3) as $i) {
                $end = $wires[B::uuid(70 + $i)]['end'];
                self::assertSame(['pole', B::uuid(33), $i, 'output'], [$end['kind'], $end['elementId'] ?? null, $end['poleIndex'] ?? null, $end['side'] ?? null], "output $i");
            }
            self::assertSame([], $body['shortCircuits'], 'All wires start on the same cable wire.');
        }
        self::assertSame(
            [8, 4],
            [
                $this->sqlInt("SELECT COUNT(*) FROM panel_wire WHERE end_element_id = ? AND end_pole_side = 'input'", [B::uuid(33)]),
                $this->sqlInt("SELECT COUNT(*) FROM panel_wire WHERE end_element_id = ? AND end_pole_side = 'output'", [B::uuid(33)]),
            ],
        );
        self::assertSame(7, $this->sqlInt("SELECT MAX(end_pole_index) FROM panel_wire WHERE end_element_id = ? AND end_pole_side = 'input'", [B::uuid(33)]));
    }

    public function testOneAndThreePhaseAtsOnOneRailSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);

        $body = $this->saveContent($user, $panel['id'], self::boundary('ATS three-phase in each state'));

        $phases = [];
        foreach ($body['content']['rails'][0]['elements'] as $element) {
            if ('ats' === $element['kind']) {
                $phases[$element['id']] = [$element['phases'] ?? null, $element['state']];
            }
        }
        self::assertSame([B::uuid(33) => [3, 'A'], B::uuid(34) => [3, 'B'], B::uuid(35) => [3, 'off'], B::uuid(36) => [1, 'A']], $phases);
    }

    public function testBusbarsL3AndL3nRoundTripSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);

        $put = $this->saveContent($user, $panel['id'], self::busbars());
        $get = $this->panelBody($this->panelApi('GET', '/panels/' . $panel['id'], $user));

        foreach ([$put, $get] as $body) {
            $busbars = array_column($body['content']['rails'][0]['busbars'], null, 'id');
            self::assertSame(['L3', null, B::uuid(33), 2], [$busbars[B::uuid(60)]['type'], $busbars[B::uuid(60)]['colour'], $busbars[B::uuid(60)]['firstElementId'], $busbars[B::uuid(60)]['count']]);
            self::assertSame(['L3N', 'grey', B::uuid(35), 2], [$busbars[B::uuid(61)]['type'], $busbars[B::uuid(61)]['colour'], $busbars[B::uuid(61)]['firstElementId'], $busbars[B::uuid(61)]['count']]);

            $feeds = [];
            foreach ($body['content']['wires'] as $wire) {
                if ('busbar' === $wire['end']['kind']) {
                    $feeds[] = [$wire['end']['busbarId'] ?? null, $wire['end']['feedIndex'] ?? null];
                }
            }
            self::assertSame(
                [[B::uuid(60), 0], [B::uuid(60), 2], [B::uuid(60), 3], [B::uuid(61), 0], [B::uuid(61), 1], [B::uuid(61), 2], [B::uuid(61), 3]],
                $feeds,
            );
            self::assertSame([], $body['shortCircuits'], 'Every feed is wired from the same cable wire.');
        }
        self::assertSame(['L3', 'L3N'], $this->connection()->fetchFirstColumn('SELECT type FROM busbar ORDER BY type'));
        self::assertSame([0, 1, 2, 3], array_map(static fn(mixed $v): int => (int) (\is_scalar($v) ? $v : 0), $this->connection()->fetchFirstColumn('SELECT DISTINCT end_busbar_feed_index FROM panel_wire WHERE end_busbar_id IS NOT NULL ORDER BY 1')));
    }

    public function testBusbarTypeChangeBetweenL3AndL3nSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $this->saveContent($user, $panel['id'], self::busbars());

        // L3N 61 becomes L3 once its N feed wire (feed 1) is gone, then L3 60 becomes L3N
        $content = self::busbars();
        $content['wires'] = array_values(array_filter($content['wires'], static fn(array $w): bool => ($w['end']['feedIndex'] ?? null) !== 1));
        $content = B::with($content, ['rails.0.busbars.1.type' => 'L3']);
        $content = B::with($content, ['rails.0.busbars.0.type' => 'L3N']);
        $body = $this->saveContent($user, $panel['id'], $content);

        self::assertSame(['L3N', 'L3'], array_column($body['content']['rails'][0]['busbars'], 'type'));
        self::assertSame(['L3', 'L3N'], $this->connection()->fetchFirstColumn('SELECT type FROM busbar ORDER BY type'));
    }

    public function testL3BusbarShortCircuitIsAWarningSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        // L3 over two 1-pole devices; sources 11 / 12 on the L1 / L2 feeds, a wire bridges the outputs: L1 meets L2
        $content = [
            ...B::minimal(),
            'inputCables' => [B::inputCable(10, [B::uuid(11), B::uuid(12)])],
            'rails' => [B::rail(30, [B::element(31, 0, 1, 1), B::element(32, 1, 1, 1)], [], 0, [B::busbar(60, 31, 2, 'L3')])],
            'wires' => [
                B::wire(40, B::cableWireEnd(11), B::busbarEnd(60, 0)),
                B::wire(41, B::cableWireEnd(12), B::busbarEnd(60, 2)),
                B::wire(42, B::poleEnd(31, 0, 'output'), B::poleEnd(32, 0, 'output')),
            ],
        ];

        $body = $this->saveContent($user, $panel['id'], $content);

        self::assertCount(1, $body['shortCircuits']);
        self::assertSame([B::uuid(11), B::uuid(12)], $body['shortCircuits'][0]['sources']);
        self::assertSame([B::uuid(40), B::uuid(41), B::uuid(42)], $body['shortCircuits'][0]['wireIds']);

        // The same wires without the bridge, and the sources on the L1 / L3 feeds, are not a short circuit.
        $content['wires'] = [$content['wires'][0], B::wire(41, B::cableWireEnd(12), B::busbarEnd(60, 3))];
        self::assertSame([], $this->saveContent($user, $panel['id'], $content)['shortCircuits']);
    }

    public function testGreyAcceptedEverywhereSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);

        $put = $this->saveContent($user, $panel['id'], self::boundary('grey on every colour field'));
        $get = $this->panelBody($this->panelApi('GET', '/panels/' . $panel['id'], $user));

        foreach ([$put, $get] as $body) {
            $content = $body['content'];
            self::assertSame('grey', $content['inputCables'][0]['wires'][0]['colour'], 'input cable wire');
            self::assertSame('grey', $content['outputCables'][0]['wires'][0]['colour'], 'output cable wire');
            self::assertSame('grey', $content['rails'][0]['terminalBlocks'][0]['colour'], 'terminal block');
            self::assertSame('grey', $content['rails'][0]['busbars'][0]['colour'], 'busbar');
            self::assertSame('grey', $content['wires'][0]['colour'], 'panel wire');
        }
        foreach (['panel_wire', 'cable_wire', 'terminal_block', 'busbar'] as $table) {
            self::assertGreaterThanOrEqual(1, $this->sqlInt("SELECT COUNT(*) FROM $table WHERE colour = 'grey'"), $table);
        }
    }

    public function testGreyInTerminalRowBlockSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $content = B::with(B::sample(), ['terminalRow[]' => B::rowBlock(50, 0, 2, 'grey'), 'bottomTerminalRow[]' => B::rowBlock(51, 0, 2, 'grey')]);

        $body = $this->saveContent($user, $panel['id'], $content);

        self::assertSame('grey', $body['content']['terminalRow'][0]['colour']);
        self::assertSame('grey', $body['content']['bottomTerminalRow'][0]['colour']);
    }

    public function testExplicitNullColourIsStillDefaultNotGreySuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $content = self::busbars();
        $content = B::with($content, ['rails.0.busbars.1.colour' => null]);

        $body = $this->saveContent($user, $panel['id'], $content);

        self::assertNull($body['content']['rails'][0]['busbars'][1]['colour']);
        self::assertNull($this->connection()->fetchOne('SELECT colour FROM busbar WHERE id = ?', [B::uuid(61)]) ?: null);
    }

    /** @return iterable<string, array{string, string, array<string, scalar>}> */
    public static function threePhaseViolations(): iterable
    {
        foreach (ViolationCodesTest::representativeViolations() as $name => $row) {
            if (str_starts_with($name, 'three-phase: ')) {
                yield $name => $row;
            }
        }
    }

    /** @param array<string, scalar> $parameters */
    #[DataProvider('threePhaseViolations')]
    public function testThreePhaseViolationCodePathAndParametersError(string $caseName, string $code, array $parameters): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        [$content, $path, $id] = iterator_to_array(PanelContentCases::invalid())[$caseName] ?? self::fail("Unknown invalid case \"$caseName\".");

        $response = $this->putContent($user, $panel['id'], $content);

        $matching = array_values(array_filter(
            $this->violations($response),
            static fn(array $v): bool => $v['propertyPath'] === $path && $v['code'] === $code,
        ));
        self::assertCount(1, $matching, "Expected exactly one $code at $path.");
        self::assertEquals($parameters, $matching[0]['parameters']);
        self::assertSame($id, $matching[0]['id'] ?? null);
        self::assertSame(1, $this->storedVersion($panel['id']), 'A rejected save changes nothing.');
    }

    /** @return iterable<string, array{mixed}> */
    public static function badPhases(): iterable
    {
        yield 'phases 5' => [5];
        yield 'phases 4' => [4];
        yield 'phases 2' => [2];
        yield 'phases 0' => [0];
        yield 'phases negative' => [-3];
    }

    #[DataProvider('badPhases')]
    public function testAtsPhasesOutsideOneOrThreeError(mixed $phases): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $content = B::with(B::sample(), ['rails.0.elements[]' => B::ats(33, 10, 4, phases: 3)]);
        $content = B::with($content, ['rails.0.elements.1.phases' => $phases]);

        $response = $this->putContent($user, $panel['id'], $content);

        self::assertSame([['code' => 'ats.phases_invalid', 'parameters' => []]], $this->violationCodesAt($response, 'content.rails[0].elements[1].phases'));
        self::assertSame(1, $this->storedVersion($panel['id']));
        self::assertSame(0, $this->sqlInt('SELECT COUNT(*) FROM element WHERE id = ?', [B::uuid(33)]));
    }

    /** @return iterable<string, array{mixed}> */
    public static function nonIntegerPhases(): iterable
    {
        yield 'string' => ['three'];
        yield 'array' => [[3]];
        yield 'float' => [3.5];
    }

    #[DataProvider('nonIntegerPhases')]
    public function testAtsPhasesWithTheWrongTypeError(mixed $phases): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $content = B::with(B::sample(), ['rails.0.elements[]' => [...B::ats(33, 10, 4), 'phases' => $phases]]);

        $response = $this->putContent($user, $panel['id'], $content);

        self::assertSame(422, $response->getStatusCode(), $response->getContent(false));
        self::assertSame([['code' => 'value.invalid_type', 'parameters' => []]], $this->violationCodesAt($response, 'content.rails[0].elements[1].phases'));
        self::assertSame(1, $this->storedVersion($panel['id']));
    }

    public function testResaveThreePhaseAtsAsOnePhaseWithWiresOnTheExtraTerminalsError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $this->saveContent($user, $panel['id'], self::atsThreePhase());

        $response = $this->putContent($user, $panel['id'], B::with(self::atsThreePhase(), ['rails.0.elements.1.phases' => 1]));

        $found = array_map(static fn(array $v): array => [$v['propertyPath'], $v['code'], $v['parameters']], $this->violations($response));
        // inputs 4-7 (wires 60+4..60+7 are content.wires[7..10]) and outputs 2-3 (wires 70+2.. are content.wires[13..14])
        $paths = array_column($found, 0);
        foreach ([7, 8, 9, 10] as $w) {
            self::assertContains("content.wires[$w].end.poleIndex", $paths);
        }
        foreach ([13, 14] as $w) {
            self::assertContains("content.wires[$w].end.poleIndex", $paths);
        }
        self::assertContains(['content.wires[7].end.poleIndex', 'value.out_of_range', ['min' => 0, 'max' => 3]], $found);
        self::assertContains(['content.wires[13].end.poleIndex', 'value.out_of_range', ['min' => 0, 'max' => 1]], $found);
        self::assertSame(2, $this->storedVersion($panel['id']));
        self::assertSame(3, $this->sqlInt('SELECT phases FROM element WHERE id = ?', [B::uuid(33)]));
    }

    public function testResaveThreePhaseAtsAsOnePhaseWithoutTheExtraWiresSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $this->saveContent($user, $panel['id'], self::atsThreePhase());
        $content = B::with(self::atsThreePhase(), ['rails.0.elements.1.phases' => 1]);
        $drop = array_map(B::uuid(...), [64, 65, 66, 67, 72, 73]);
        $content['wires'] = array_values(array_filter($content['wires'], static fn(array $w): bool => !\in_array($w['id'], $drop, true)));

        $body = $this->saveContent($user, $panel['id'], $content);

        self::assertSame(1, $this->sqlInt('SELECT phases FROM element WHERE id = ?', [B::uuid(33)]));
        self::assertSame(3, $body['version']);
    }

    public function testResaveL3nBusbarAsLnWithWiresOnFeedsTwoAndThreeError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $this->saveContent($user, $panel['id'], self::busbars());

        // LN has the feeds 0 and 1: the wires on the feeds 2 and 3 of busbar 61 must go
        $content = self::busbars();
        $content = B::with($content, ['rails.0.busbars.1.type' => 'LN']);
        $response = $this->putContent($user, $panel['id'], $content);

        $paths = array_column(array_filter($this->violations($response), static fn(array $v): bool => 'value.out_of_range' === $v['code']), 'propertyPath');
        sort($paths);
        // the feeds 2 and 3 of busbar 61 are outside 0..1
        self::assertCount(2, $paths);
        self::assertSame(2, $this->storedVersion($panel['id']));
        self::assertSame('L3N', $this->connection()->fetchOne('SELECT type FROM busbar WHERE id = ?', [B::uuid(61)]));
    }

    /** @return iterable<string, array{string}> */
    public static function badBusbarTypes(): iterable
    {
        yield 'lower case l3' => ['l3'];
        yield 'L2' => ['L2'];
        yield 'LN3' => ['LN3'];
        yield 'three-phase word' => ['three-phase'];
    }

    #[DataProvider('badBusbarTypes')]
    public function testUnknownBusbarTypeError(string $type): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $content = self::busbars();
        $content = B::with($content, ['rails.0.busbars.0.type' => $type]);

        $response = $this->putContent($user, $panel['id'], $content);

        self::assertSame(422, $response->getStatusCode(), $response->getContent(false));
        self::assertSame([['code' => 'value.invalid_type', 'parameters' => []]], $this->violationCodesAt($response, 'content.rails[0].busbars[0].type'));
        self::assertSame(1, $this->storedVersion($panel['id']));
    }

    public function testBusbarFeedIndexAsStringError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $content = B::with(self::busbars(), ['wires.3.end.feedIndex' => '2']);

        $response = $this->putContent($user, $panel['id'], $content);

        self::assertSame(422, $response->getStatusCode(), $response->getContent(false));
        self::assertSame(1, $this->storedVersion($panel['id']));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function inconsistentUpdates(): iterable
    {
        yield 'ATS without phases' => ['UPDATE element SET phases = NULL WHERE id = ?', 'chk_element__', 'ats'];
        yield 'ATS with 2 phases' => ['UPDATE element SET phases = 2 WHERE id = ?', 'chk_element__', 'ats'];
        yield 'ATS with 0 phases' => ['UPDATE element SET phases = 0 WHERE id = ?', 'chk_element__', 'ats'];
        yield 'ATS with 4 phases' => ['UPDATE element SET phases = 4 WHERE id = ?', 'chk_element__', 'ats'];
        yield 'busbar type L2' => ["UPDATE busbar SET type = 'L2' WHERE id = ?", 'chk_busbar__type', 'busbar'];
        yield 'busbar type lower case' => ["UPDATE busbar SET type = 'l3' WHERE id = ?", 'chk_busbar__type', 'busbar'];
        yield 'busbar type LN3' => ["UPDATE busbar SET type = 'LN3' WHERE id = ?", 'chk_busbar__type', 'busbar'];
        yield 'end feed index 4' => ['UPDATE panel_wire SET end_busbar_feed_index = 4 WHERE id = ?', 'chk_panel_wire__end_busbar', 'feedWire'];
        yield 'end feed index -1' => ['UPDATE panel_wire SET end_busbar_feed_index = -1 WHERE id = ?', 'chk_panel_wire__end_busbar', 'feedWire'];
        yield 'end feed index without busbar' => ['UPDATE panel_wire SET end_busbar_id = NULL WHERE id = ?', 'chk_panel_wire__end_busbar', 'feedWire'];
        yield 'start feed index 4' => ["UPDATE panel_wire SET start_busbar_id = (SELECT id FROM busbar LIMIT 1), start_busbar_feed_index = 4, start_cable_wire_id = NULL WHERE id = ?", 'chk_panel_wire__', 'feedWire'];
        yield 'panel wire colour gray' => ["UPDATE panel_wire SET colour = 'gray' WHERE id = ?", 'chk_panel_wire__colour', 'feedWire'];
        yield 'cable wire colour gray' => ["UPDATE cable_wire SET colour = 'gray' WHERE id = ?", 'chk_cable_wire__colour', 'cableWire'];
        yield 'terminal block colour gray' => ["UPDATE terminal_block SET colour = 'gray' WHERE id = ?", 'chk_terminal_block__colour', 'block'];
        yield 'busbar colour gray' => ["UPDATE busbar SET colour = 'gray' WHERE id = ?", 'chk_busbar__colour', 'busbar'];
    }

    #[DataProvider('inconsistentUpdates')]
    public function testDatabaseRejectsInconsistentRowError(string $sql, string $constraint, string $target): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $content = self::busbars();
        $this->saveContent($user, $panel['id'], B::with($content, ['rails.0.elements[]' => B::ats(37, 12, 4, phases: 3)]));
        $id = match ($target) {
            'ats' => B::uuid(37),
            'busbar' => B::uuid(61),
            'feedWire' => B::uuid(80),
            'cableWire' => B::uuid(11),
            default => B::uuid(32),
        };

        try {
            $this->connection()->executeStatement($sql, [$id]);
            self::fail("A $constraint constraint must reject the row: $sql");
        } catch (DriverException $e) {
            self::assertStringContainsString($constraint, $e->getMessage());
        }
    }

    public function testDatabaseAcceptsThreePhaseValuesSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $this->saveContent($user, $panel['id'], B::with(self::busbars(), ['rails.0.elements[]' => B::ats(37, 12, 4, phases: 3)]));
        $db = $this->connection();

        self::assertSame(1, $db->executeStatement('UPDATE element SET phases = 1 WHERE id = ?', [B::uuid(37)]));
        self::assertSame(1, $db->executeStatement('UPDATE element SET phases = 3 WHERE id = ?', [B::uuid(37)]));
        foreach (['L', 'LN', 'L3', 'L3N'] as $type) {
            self::assertSame(1, $db->executeStatement('UPDATE busbar SET type = ? WHERE id = ?', [$type, B::uuid(61)]), $type);
        }
        foreach ([0, 1, 2, 3] as $feed) {
            self::assertSame(1, $db->executeStatement('UPDATE panel_wire SET end_busbar_feed_index = ? WHERE id = ?', [$feed, B::uuid(80)]), "feed $feed");
        }
        self::assertSame(1, $db->executeStatement("UPDATE panel_wire SET colour = 'grey' WHERE id = ?", [B::uuid(80)]));
        self::assertSame(1, $db->executeStatement("UPDATE cable_wire SET colour = 'grey' WHERE id = ?", [B::uuid(11)]));
        self::assertSame(1, $db->executeStatement("UPDATE terminal_block SET colour = 'grey' WHERE id = ?", [B::uuid(32)]));
        self::assertSame(1, $db->executeStatement("UPDATE busbar SET colour = 'grey' WHERE id = ?", [B::uuid(61)]));
    }
}
