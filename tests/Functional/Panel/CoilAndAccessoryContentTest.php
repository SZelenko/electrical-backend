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
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The four new device styles (rcbo, switch, contactor, impulseRelay: coil terminals A1/A2) and the
 * accessory element kind (spd, socket, lamp: terminals by role index) through
 * `PUT /panels/{id}/content`: round trips, persisted columns, the old-client payload, the exact
 * violations and the CHECK constraints of migration Version20261129152828.
 *
 * @phpstan-import-type Content from PanelShapes
 */
final class CoilAndAccessoryContentTest extends PanelApiTestCase
{
    /**
     * Sample (cable wires 11-13, element 31, block 32, wires 40-42) plus the four new device styles:
     * rcbo 51 (offset 8, 2 modules), switch 52 (10, 2 modules, 8 poles, off), contactor 53 (12, 1 module,
     * 3 poles), impulse relay 54 (13, 2 modules, 7 poles, off, pole 0 transit); the coils of 53 and 54 are
     * wired (wires 50-53).
     *
     * @return Content
     */
    private static function devices(): array
    {
        $doc = new Doc(B::with(B::sample(), ['railWidthModules' => 30]));
        $doc->append('rails.0.elements', B::element(51, 8, 2, 2, true, 'F1', 'A', 'rcbo'));
        $doc->append('rails.0.elements', B::element(52, 10, 2, 8, false, 'QS', '', 'switch'));
        $doc->append('rails.0.elements', B::element(53, 12, 1, 3, true, 'K1', 'K', 'contactor'));
        $doc->append('rails.0.elements', B::element(54, 13, 2, 7, false, 'K2', 'R', 'impulseRelay'));
        $doc->set('rails.0.elements.4.poles.0.transit', true);
        $doc->append('wires', B::wire(150, B::cableWireEnd(11), B::coilEnd(53, 0)));
        $doc->append('wires', B::wire(151, B::coilEnd(53, 1), B::cableWireEnd(12)));
        $doc->append('wires', B::wire(152, B::cableWireEnd(13), B::coilEnd(54, 0)));
        $doc->append('wires', B::wire(153, B::coilEnd(54, 1), B::terminalEnd(32, 3)));

        return $doc->content();
    }

    /**
     * Sample plus one accessory of every variant: spd 51 (1 phase, 2 modules), spd 52 (3 phases, 4 modules),
     * socket 53 (3 modules), lamp 54 (1 phase), lamp 55 (3 phases); one wire (100+) on every terminal.
     *
     * @return Content
     */
    private static function accessories(): array
    {
        $doc = new Doc(B::with(B::sample(), ['railWidthModules' => 30]));
        $doc->append('rails.0.elements', B::accessory(51, 8, 2, 'spd', 1, 'F2'));
        $doc->append('rails.0.elements', B::accessory(52, 10, 4, 'spd', 3, 'F3'));
        $doc->append('rails.0.elements', B::accessory(53, 14, 3, 'socket', null, 'XS1'));
        $doc->append('rails.0.elements', B::accessory(54, 17, 1, 'lamp', 1, 'HL1'));
        $doc->append('rails.0.elements', B::accessory(55, 18, 1, 'lamp', 3, 'HL2'));
        foreach (self::accessoryTerminals() as $i => [$element, $role, $side]) {
            $doc->append('wires', B::wire(100 + $i, B::cableWireEnd(11 + $i % 3), B::accessoryEnd($element, $role, $side)));
        }

        return $doc->content();
    }

    /** @return list<array{int, int, string}> element id, role index, side */
    private static function accessoryTerminals(): array
    {
        return [
            [51, 0, 'input'], [51, 3, 'input'], [51, 4, 'output'],
            [52, 0, 'input'], [52, 1, 'input'], [52, 2, 'input'], [52, 3, 'input'], [52, 4, 'output'],
            [53, 0, 'input'], [53, 3, 'input'], [53, 4, 'input'],
            [54, 0, 'input'], [54, 3, 'input'],
            [55, 0, 'input'], [55, 1, 'input'], [55, 2, 'input'], [55, 3, 'input'],
        ];
    }

    public function testSaveNewDeviceStylesRoundTripSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);

        $put = $this->saveContent($user, $panel['id'], self::devices());
        $get = $this->panelBody($this->panelApi('GET', '/panels/' . $panel['id'], $user));

        foreach ([$put, $get] as $body) {
            $elements = array_column($body['content']['rails'][0]['elements'], null, 'id');
            foreach ([51 => ['rcbo', 2, true], 52 => ['switch', 8, false], 53 => ['contactor', 3, true], 54 => ['impulseRelay', 7, false]] as $n => [$style, $poles, $on]) {
                $element = $elements[B::uuid($n)];
                self::assertSame('device', $element['kind']);
                self::assertSame($style, $element['style']);
                self::assertSame($on, $element['on']);
                self::assertCount($poles, $element['poles'] ?? []);
                // explicit nulls, not absent keys
                self::assertNull(self::field($element, 'accessoryType'));
                self::assertNull(self::field($element, 'phases'));
            }
            self::assertTrue(($elements[B::uuid(54)]['poles'] ?? [])[0]['transit'] ?? null);

            $wires = array_column($body['content']['wires'], null, 'id');
            self::assertSame(['pole', B::uuid(53), 0, 'coil'], self::poleOf($wires[B::uuid(150)]['end']));
            self::assertSame(['pole', B::uuid(53), 1, 'coil'], self::poleOf($wires[B::uuid(151)]['start']));
            self::assertSame(['pole', B::uuid(54), 0, 'coil'], self::poleOf($wires[B::uuid(152)]['end']));
            self::assertSame(['pole', B::uuid(54), 1, 'coil'], self::poleOf($wires[B::uuid(153)]['start']));
            self::assertSame(2, $body['version']);
            self::assertSame([], $body['shortCircuits']);
        }
    }

    public function testSaveNewDeviceStylesPersistsColumnsSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);

        $this->saveContent($user, $panel['id'], self::devices());

        foreach ([51 => ['rcbo', 2], 52 => ['switch', 8], 53 => ['contactor', 3], 54 => ['impulseRelay', 7]] as $n => [$style, $poles]) {
            self::assertSame(
                ['device', $style, null, null],
                array_values($this->connection()->fetchAssociative('SELECT kind, style, accessory_type, phases FROM element WHERE id = ?', [B::uuid($n)]) ?: []),
            );
            self::assertSame($poles, $this->sqlInt('SELECT COUNT(*) FROM element_pole WHERE element_id = ?', [B::uuid($n)]));
        }
        self::assertSame(
            [B::uuid(53), 0, 'coil'],
            $this->endpointPole('end', B::uuid(150)),
        );
        self::assertSame(
            [B::uuid(54), 1, 'coil'],
            $this->endpointPole('start', B::uuid(153)),
        );
    }

    public function testSaveAccessoriesRoundTripSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);

        $put = $this->saveContent($user, $panel['id'], self::accessories());
        $get = $this->panelBody($this->panelApi('GET', '/panels/' . $panel['id'], $user));

        foreach ([$put, $get] as $body) {
            $elements = array_column($body['content']['rails'][0]['elements'], null, 'id');
            foreach ([51 => ['spd', 1, 2], 52 => ['spd', 3, 4], 53 => ['socket', null, 3], 54 => ['lamp', 1, 1], 55 => ['lamp', 3, 1]] as $n => [$type, $phases, $width]) {
                $element = $elements[B::uuid($n)];
                self::assertSame('accessory', $element['kind']);
                self::assertSame($type, self::field($element, 'accessoryType'));
                self::assertSame($phases, self::field($element, 'phases'));
                self::assertSame($width, $element['widthModules']);
                foreach (['on', 'poles', 'state', 'style'] as $key) {
                    self::assertArrayHasKey($key, $element);
                    self::assertNull($element[$key], $key);
                }
            }
            // devices keep explicit nulls for the new fields as well
            self::assertNull(self::field($elements[B::uuid(31)], 'accessoryType'));
            self::assertNull(self::field($elements[B::uuid(31)], 'phases'));

            $wires = array_column($body['content']['wires'], null, 'id');
            foreach (self::accessoryTerminals() as $i => [$element, $role, $side]) {
                $end = $wires[B::uuid(100 + $i)]['end'];
                self::assertSame(['pole', B::uuid($element), $role, $side], self::poleOf($end), "wire " . (100 + $i));
            }
            self::assertSame([], $body['shortCircuits'], 'An accessory conducts nothing.');
        }
    }

    public function testSaveAccessoriesPersistsColumnsSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);

        $this->saveContent($user, $panel['id'], self::accessories());

        foreach ([51 => ['spd', 1], 52 => ['spd', 3], 53 => ['socket', null], 54 => ['lamp', 1], 55 => ['lamp', 3]] as $n => [$type, $phases]) {
            self::assertSame(
                ['accessory', $type, $phases, null, null, null],
                array_values($this->connection()->fetchAssociative('SELECT kind, accessory_type, phases, style, is_on, ats_state FROM element WHERE id = ?', [B::uuid($n)]) ?: []),
            );
            self::assertSame(0, $this->sqlInt('SELECT COUNT(*) FROM element_pole WHERE element_id = ?', [B::uuid($n)]), 'An accessory has no pole rows.');
        }
        self::assertSame(
            [B::uuid(52), 4, 'output'],
            $this->endpointPole('end', B::uuid(107)),
        );
    }

    public function testSaveReplacesAccessoriesByDevicesSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $this->saveContent($user, $panel['id'], self::accessories());

        $this->saveContent($user, $panel['id'], B::sample());

        self::assertSame(1, $this->sqlInt('SELECT COUNT(*) FROM element WHERE id IN (SELECT e.id FROM element e JOIN din_rail r ON r.id = e.rail_id WHERE r.panel_id = ?)', [$panel['id']]));
        self::assertSame(0, $this->sqlInt("SELECT COUNT(*) FROM element WHERE kind = 'accessory' AND id IN (?, ?, ?, ?, ?)", [B::uuid(51), B::uuid(52), B::uuid(53), B::uuid(54), B::uuid(55)]));
    }

    public function testOldClientPayloadWithoutNewKeysSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $content = B::with(B::sample(), ['rails.0.elements[]' => B::ats(33, 10, 2)]);
        self::assertArrayNotHasKey('accessoryType', $content['rails'][0]['elements'][0]);
        self::assertArrayNotHasKey('phases', $content['rails'][0]['elements'][1]);

        $put = $this->saveContent($user, $panel['id'], $content);
        $get = $this->panelBody($this->panelApi('GET', '/panels/' . $panel['id'], $user));

        foreach ([$put, $get] as $body) {
            foreach ($body['content']['rails'][0]['elements'] as $element) {
                self::assertNull(self::field($element, 'accessoryType'));
                // an ATS always carries phases in a response (absent in the request = 1), a device has null
                self::assertSame('ats' === $element['kind'] ? 1 : null, self::field($element, 'phases'));
            }
        }
    }

    public function testContactorOnBetweenTwoSourcesWarnsShortCircuitSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);

        $body = $this->saveContent($user, $panel['id'], self::contactorBetween(true, false));

        self::assertCount(1, $body['shortCircuits']);
        self::assertSame([B::uuid(11), B::uuid(12)], $body['shortCircuits'][0]['sources']);
        self::assertSame([B::uuid(40), B::uuid(41)], $body['shortCircuits'][0]['wireIds']);
    }

    public function testContactorOffAndCoilWiresDoNotShortCircuitSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);

        $off = $this->saveContent($user, $panel['id'], self::contactorBetween(false, false));
        self::assertSame([], $off['shortCircuits']);

        // A1 on source 1 and A2 on source 2 is not a short circuit: a coil conducts nothing.
        $coil = $this->saveContent($user, $panel['id'], self::contactorBetween(true, true));
        self::assertSame([], $coil['shortCircuits']);
    }

    public function testContactorOffWithTransitPoleShortCircuitsSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $content = B::with(self::contactorBetween(false, false), ['rails.0.elements.0.poles.0.transit' => true]);

        $body = $this->saveContent($user, $panel['id'], $content);

        self::assertCount(1, $body['shortCircuits']);
    }

    /**
     * Cable wires 11 and 12 on the input and output of pole 0 of a contactor (31, 2 poles); with
     * `$coil` the wires go to A1 / A2 instead.
     *
     * @return Content
     */
    private static function contactorBetween(bool $on, bool $coil): array
    {
        $contactor = B::element(31, 0, 1, 2, $on, 'K1', '', 'contactor');

        return [
            ...B::minimal(),
            'inputCables' => [B::inputCable(10, [B::uuid(11), B::uuid(12)])],
            'rails' => [B::rail(30, [$contactor])],
            'wires' => [
                B::wire(40, B::cableWireEnd(11), $coil ? B::coilEnd(31, 0) : B::poleEnd(31, 0, 'input')),
                B::wire(41, B::cableWireEnd(12), $coil ? B::coilEnd(31, 1) : B::poleEnd(31, 0, 'output')),
            ],
        ];
    }

    /** @return iterable<string, array{string, string, array<string, scalar>}> */
    public static function newViolations(): iterable
    {
        foreach (ViolationCodesTest::representativeViolations() as $name => $row) {
            if (str_starts_with($name, 'coil/accessory: ')) {
                yield $name => $row;
            }
        }
    }

    /** @param array<string, scalar> $parameters */
    #[DataProvider('newViolations')]
    public function testNewViolationCodePathAndParametersError(string $caseName, string $code, array $parameters): void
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

    /** @return iterable<string, array{callable(Doc): void, string}> */
    public static function badTypes(): iterable
    {
        yield 'unknown accessory type' => [static function (Doc $c): void {
            $c->append('rails.0.elements', [...B::accessory(33, 8, 1), 'accessoryType' => 'fuse']);
        }, 'content.rails[0].elements[1].accessoryType'];
        yield 'phases as a string' => [static function (Doc $c): void {
            $c->append('rails.0.elements', [...B::accessory(33, 8, 1), 'phases' => 'three']);
        }, 'content.rails[0].elements[1].phases'];
        yield 'unknown element kind' => [static function (Doc $c): void {
            $c->append('rails.0.elements', [...B::accessory(33, 8, 1), 'kind' => 'relay']);
        }, 'content.rails[0].elements[1].kind'];
        yield 'unknown coil side' => [static function (Doc $c): void {
            $c->set('wires.0.end.side', 'middle');
        }, 'content.wires[0].end.side'];
    }

    /** @param callable(Doc): void $mutate */
    #[DataProvider('badTypes')]
    public function testBadTypeIsInvalidTypeError(callable $mutate, string $path): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $doc = new Doc(B::sample());
        $mutate($doc);

        $response = $this->putContent($user, $panel['id'], $doc->content());

        self::assertSame(422, $response->getStatusCode(), $response->getContent(false));
        self::assertSame([['code' => 'value.invalid_type', 'parameters' => []]], $this->violationCodesAt($response, $path));
        self::assertSame(1, $this->storedVersion($panel['id']));
    }

    public function testRejectedContentIsNotPersistedError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $this->saveContent($user, $panel['id'], B::sample());
        $content = B::with(self::accessories(), ['rails.0.elements.1.phases' => 2]);

        $response = $this->putContent($user, $panel['id'], $content);

        self::assertSame([['code' => 'accessory.phases_invalid', 'parameters' => []]], $this->violationCodesAt($response, 'content.rails[0].elements[1].phases'));
        self::assertSame(2, $this->storedVersion($panel['id']));
        self::assertSame(0, $this->sqlInt("SELECT COUNT(*) FROM element WHERE kind = 'accessory' AND id = ?", [B::uuid(51)]));
    }

    /**
     * @param list<array{string, string}> $expected path => code of every violation, nothing else
     */
    private function assertOnlyViolations(ResponseInterface $response, array $expected): void
    {
        $found = array_map(static fn(array $v): array => [$v['propertyPath'], $v['code']], $this->violations($response));
        self::assertEqualsCanonicalizing($expected, $found);
    }

    public function testInvalidAccessoryReportsOnlyItsOwnViolationError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);

        // spd with phases 2 and a wire on L2: only the phases violation, no endpoint.terminal_unknown
        $spd = B::with(B::sample(), ['rails.0.elements[]' => B::accessory(33, 8, 2, 'spd', 2), 'wires.0.end' => B::accessoryEnd(33, 1)]);
        $this->assertOnlyViolations($this->putContent($user, $panel['id'], $spd), [['content.rails[0].elements[1].phases', 'accessory.phases_invalid']]);

        // spd without phases and a wire
        $missing = B::with(B::sample(), ['rails.0.elements[]' => B::accessory(33, 8, 2, 'spd', null), 'wires.0.end' => B::accessoryEnd(33, 4, 'output')]);
        $this->assertOnlyViolations($this->putContent($user, $panel['id'], $missing), [['content.rails[0].elements[1].phases', 'accessory.phases_required']]);

        // accessory without a type and wires on both sides
        $untyped = B::with(B::sample(), [
            'rails.0.elements[]' => [...B::accessory(33, 8, 2, 'lamp', 1), 'accessoryType' => null],
            'wires.0.end' => B::accessoryEnd(33, 1),
            'wires.1.start' => B::accessoryEnd(33, 4, 'output'),
        ]);
        $this->assertOnlyViolations($this->putContent($user, $panel['id'], $untyped), [['content.rails[0].elements[1].accessoryType', 'accessory.type_required']]);
        self::assertSame(1, $this->storedVersion($panel['id']));
    }

    /** @return iterable<string, array{array<string, mixed>, string, string, array<string, scalar>}> */
    public static function negativeIndexes(): iterable
    {
        yield 'coil index -1' => [['rails.0.elements.0.style' => 'contactor', 'wires.0.end' => B::coilEnd(31, -1)], 'content.wires[0].end.poleIndex', 'value.out_of_range', ['min' => 0, 'max' => 1]];
        yield 'accessory role -1' => [['rails.0.elements[]' => B::accessory(33, 8, 1, 'lamp', 1), 'wires.0.end' => B::accessoryEnd(33, -1)], 'content.wires[0].end', 'endpoint.terminal_unknown', []];
        yield 'accessory role 5' => [['rails.0.elements[]' => B::accessory(33, 8, 3, 'socket', null), 'wires.0.end' => B::accessoryEnd(33, 5)], 'content.wires[0].end', 'endpoint.terminal_unknown', []];
    }

    /**
     * @param array<string, mixed>  $changes
     * @param array<string, scalar> $parameters
     */
    #[DataProvider('negativeIndexes')]
    public function testNegativeOrOutOfTableIndexError(array $changes, string $path, string $code, array $parameters): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);

        $response = $this->putContent($user, $panel['id'], B::with(B::sample(), $changes));

        self::assertSame([['code' => $code, 'parameters' => $parameters]], $this->violationCodesAt($response, $path));
        self::assertSame(1, $this->storedVersion($panel['id']));
    }

    public function testResaveWithCoilWiresAsBreakerError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $this->saveContent($user, $panel['id'], self::devices());

        // the contactor 53 becomes a breaker while the wires on A1 / A2 stay attached
        $response = $this->putContent($user, $panel['id'], B::with(self::devices(), ['rails.0.elements.3.style' => 'breaker']));

        $this->assertOnlyViolations($response, [['content.wires[3].end', 'endpoint.terminal_unknown'], ['content.wires[4].start', 'endpoint.terminal_unknown']]);
        self::assertSame(2, $this->storedVersion($panel['id']));
        self::assertSame('contactor', $this->connection()->fetchOne('SELECT style FROM element WHERE id = ?', [B::uuid(53)]));
    }

    public function testResaveWithCoilWiresAsImpulseRelaySuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $this->saveContent($user, $panel['id'], self::devices());

        $body = $this->saveContent($user, $panel['id'], B::with(self::devices(), ['rails.0.elements.3.style' => 'impulseRelay']));

        self::assertSame(3, $body['version']);
        self::assertSame('impulseRelay', $this->connection()->fetchOne('SELECT style FROM element WHERE id = ?', [B::uuid(53)]));
    }

    public function testResaveThreePhaseSpdAsSinglePhaseWithL2L3WiresError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $this->saveContent($user, $panel['id'], self::accessories());

        $response = $this->putContent($user, $panel['id'], B::with(self::accessories(), ['rails.0.elements.2.phases' => 1]));

        $this->assertOnlyViolations($response, [['content.wires[7].end', 'endpoint.terminal_unknown'], ['content.wires[8].end', 'endpoint.terminal_unknown']]);
        self::assertSame(2, $this->storedVersion($panel['id']));
        self::assertSame(3, $this->sqlInt('SELECT phases FROM element WHERE id = ?', [B::uuid(52)]));
    }

    public function testResaveThreePhaseSpdAsSinglePhaseWithoutL2L3WiresSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $this->saveContent($user, $panel['id'], self::accessories());
        $content = B::with(self::accessories(), ['rails.0.elements.2.phases' => 1]);
        $content['wires'] = array_values(array_filter($content['wires'], static fn(array $w): bool => !\in_array($w['id'], [B::uuid(104), B::uuid(105)], true)));

        $this->saveContent($user, $panel['id'], $content);

        self::assertSame(1, $this->sqlInt('SELECT phases FROM element WHERE id = ?', [B::uuid(52)]));
    }

    /**
     * The value of a key that must be present (an explicit null, not an absent key).
     *
     * @param array<string, mixed> $element
     */
    private static function field(array $element, string $key): mixed
    {
        self::assertArrayHasKey($key, $element);

        return $element[$key];
    }

    /**
     * @param array<string, mixed> $end
     *
     * @return array{mixed, mixed, mixed, mixed}
     */
    private static function poleOf(array $end): array
    {
        return [$end['kind'], $end['elementId'] ?? null, $end['poleIndex'] ?? null, $end['side'] ?? null];
    }

    /** @return iterable<string, array{string, string}> */
    public static function inconsistentElementUpdates(): iterable
    {
        yield 'socket with phases' => ["UPDATE element SET phases = 1 WHERE id = '%s'", B::uuid(53)];
        yield 'spd without phases' => ["UPDATE element SET phases = NULL WHERE id = '%s'", B::uuid(51)];
        yield 'lamp with 2 phases' => ["UPDATE element SET phases = 2 WHERE id = '%s'", B::uuid(54)];
        yield 'accessory without a type' => ["UPDATE element SET accessory_type = NULL WHERE id = '%s'", B::uuid(53)];
        yield 'accessory with an unknown type' => ["UPDATE element SET accessory_type = 'fuse' WHERE id = '%s'", B::uuid(53)];
        yield 'accessory with on' => ["UPDATE element SET is_on = TRUE WHERE id = '%s'", B::uuid(53)];
        yield 'accessory with an ATS state' => ["UPDATE element SET ats_state = 'A' WHERE id = '%s'", B::uuid(53)];
        yield 'accessory with a style' => ["UPDATE element SET style = 'breaker' WHERE id = '%s'", B::uuid(53)];
        yield 'device with an accessory type' => ["UPDATE element SET accessory_type = 'lamp' WHERE id = '%s'", B::uuid(31)];
        yield 'device with phases' => ["UPDATE element SET phases = 1 WHERE id = '%s'", B::uuid(31)];
        yield 'device with an unknown style' => ["UPDATE element SET style = 'fuse' WHERE id = '%s'", B::uuid(31)];
        yield 'unknown kind' => ["UPDATE element SET kind = 'relay' WHERE id = '%s'", B::uuid(31)];
    }

    #[DataProvider('inconsistentElementUpdates')]
    public function testDatabaseRejectsInconsistentElementRowError(string $sql, string $id): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $this->saveContent($user, $panel['id'], self::accessories());

        try {
            $this->connection()->executeStatement(\sprintf($sql, $id));
            self::fail('A chk_element__ constraint must reject the row: ' . $sql);
        } catch (DriverException $e) {
            self::assertStringContainsString('chk_element__', $e->getMessage());
        }
    }

    public function testDatabaseAcceptsNewStylesAndCoilSideSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $this->saveContent($user, $panel['id'], self::devices());

        foreach (['breaker', 'rcd', 'voltageRelay', 'rcbo', 'switch', 'contactor', 'impulseRelay'] as $style) {
            self::assertSame(1, $this->connection()->executeStatement('UPDATE element SET style = ? WHERE id = ?', [$style, B::uuid(31)]));
        }
        self::assertSame(1, $this->connection()->executeStatement("UPDATE panel_wire SET params = jsonb_set(params, '{end,side}', '\"coil\"') WHERE id = ?", [B::uuid(150)]));
    }

    public function testDatabaseRejectsWireWithoutEndpointObjectError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user);
        $this->saveContent($user, $panel['id'], self::devices());

        try {
            $this->connection()->executeStatement("UPDATE panel_wire SET params = params - 'end' WHERE id = ?", [B::uuid(150)]);
            self::fail('chk_panel_wire__params_shape must reject a wire without an end.');
        } catch (DriverException $e) {
            self::assertStringContainsString('chk_panel_wire__params_shape', $e->getMessage());
        }
    }

    /** @return array{string|null, int|null, string|null} [elementId, poleIndex, side] of a wire end */
    private function endpointPole(string $end, string $wireId): array
    {
        $row = $this->connection()->fetchNumeric(
            "SELECT params->'$end'->>'elementId', (params->'$end'->>'poleIndex')::int, params->'$end'->>'side' FROM panel_wire WHERE id = ?",
            [$wireId],
        );
        self::assertIsArray($row);
        self::assertCount(3, $row);

        return [
            \is_string($row[0]) ? $row[0] : null,
            \is_int($row[1]) ? $row[1] : null,
            \is_string($row[2]) ? $row[2] : null,
        ];
    }
}
