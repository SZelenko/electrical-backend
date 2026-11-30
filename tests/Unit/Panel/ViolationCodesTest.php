<?php

declare(strict_types=1);

namespace App\Tests\Unit\Panel;

use App\Panel\PanelContentValidator;
use App\Panel\PanelValidationException;
use App\Panel\Violation;
use App\Tests\Support\PanelContentBuilder as B;
use App\Tests\Support\PanelContentCases;
use App\Tests\Support\SharedFixtures;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The `code` + `parameters` of the violations PanelContentValidator emits, by the case names of
 * PanelContentCases::invalid(); and the guarantee that no code outside the shared
 * `violation-codes.json` can be emitted.
 */
#[CoversClass(PanelContentValidator::class)]
#[CoversClass(Violation::class)]
final class ViolationCodesTest extends TestCase
{
    /** Codes the content validator never emits: name normalizer, constraint mapper, denormalizer, JSON objects where a list is required (ContentValidationTest), or the stored-vs-submitted layout version (PanelService, LayoutVersionAndLoadTest), or the PDF export (`pdf.*`: SvgSanitizer and PanelPdfExporter, see PdfViolationCodesTest and ExportPdfTest), or the panel file exchange (`import.*`: PanelFileReader, `export.*`: PanelFileExporter / PanelFileWriter, see Unit/Panel/Exchange and Functional/Panel/Exchange). */
    private const array OUTSIDE_THE_VALIDATOR = [
        'import.invalid_json', 'import.unsupported_version', 'import.newer_version', 'import.invalid_type', 'import.missing_property', 'import.unknown_property', 'import.invalid_number', 'import.invalid_value', 'export.layout_outdated', 'export.unrepresentable', 'export.nothing_to_export', 'import.invalid_archive', 'import.too_many_files', 'import.archive_too_large', 'import.empty_archive', 'import.name_conflict', 'import.not_processed',
        'layout_version.downgrade', 'pdf.layout_outdated', 'pdf.svg_invalid', 'pdf.svg_too_large', 'value.blank', 'value.required', 'value.invalid_type', 'value.invalid', 'value.too_short', 'value.not_a_list',
        'email.invalid', 'email.already_registered', 'password.too_weak',
        'name.invalid_encoding', 'name.blank', 'name.surrounding_whitespace', 'name.control_characters', 'name.too_long',
    ];

    /**
     * Codes that stay in `violation-codes.json` (codes are never removed) but that the validator no longer emits:
     * an ATS now has `phases`, so `ats.phases_forbidden` is gone. They are exempt from "every documented code is
     * emitted" and must really stay unemitted (testDeprecatedCodeIsNotEmittedError).
     */
    private const array DEPRECATED_NOT_EMITTED = ['ats.phases_forbidden'];

    /** @return iterable<string, array{string, string, array<string, scalar>}> invalid-case name, code, parameters */
    public static function representativeViolations(): iterable
    {
        yield 'no input cable' => ['no input cable', 'input_cables.required', []];
        yield '21 input cables' => ['21 input cables', 'input_cables.too_many', ['max' => 20]];
        yield '101 output cables' => ['101 output cables', 'output_cables.too_many', ['max' => 100]];
        yield 'input cable with 5 wires' => ['input cable with 5 wires', 'cable.wire_count', ['min' => 1, 'max' => 4]];
        yield 'output cable without wires' => ['output cable without wires', 'cable.wire_count', ['min' => 1, 'max' => 4]];
        yield '9 rails' => ['9 rails', 'rails.too_many', ['max' => 8]];
        yield '5001 wires' => ['5001 wires', 'wires.too_many', ['max' => 5000]];
        yield '51 bends' => ['51 bends', 'bends.too_many_per_wire', ['max' => 50]];
        yield 'more than 20000 bends in total' => ['more than 20000 bends in total', 'bends.too_many_total', ['max' => 20000]];

        yield 'id not a uuid' => ['rail id: not a uuid', 'id.invalid', []];
        yield 'id uppercase' => ['element id: uppercase', 'id.invalid', []];
        yield 'duplicate rail id' => ['duplicate rail id', 'id.duplicate', []];
        yield 'bottom row block id equals a top row block id' => ['bottom row block id equals a top row block id', 'id.duplicate', []];

        yield 'rail width 0' => ['rail width 0', 'value.out_of_range', ['min' => 1, 'max' => 60]];
        yield 'layout version 0' => ['layout version 0', 'value.out_of_range', ['min' => 1, 'max' => 2]];
        yield 'layout version 3' => ['layout version 3', 'value.out_of_range', ['min' => 1, 'max' => 2]];
        yield 'rail block with 13 terminals' => ['rail block with 13 terminals', 'value.out_of_range', ['min' => 1, 'max' => 12]];
        yield 'voltage 0' => ['voltage 0', 'value.out_of_range_above_min', ['min' => 0, 'max' => 99999.9]];
        yield 'frequency above 999.99' => ['frequency above 999.99', 'value.out_of_range', ['min' => 0, 'max' => 999.99]];
        yield 'voltage with 2 decimals' => ['voltage with 2 decimals (not rounded)', 'value.too_many_decimals', ['decimals' => 1]];
        yield 'frequency with 3 decimals' => ['frequency with 3 decimals', 'value.too_many_decimals', ['decimals' => 2]];
        yield 'input cable label 17' => ['input cable label 17 characters', 'value.too_long', ['max' => 16]];
        yield 'element marking 7' => ['element marking 7 characters', 'value.too_long', ['max' => 6]];
        yield 'output description 256' => ['output description 256 characters', 'value.too_long', ['max' => 255]];
        yield 'element width 0' => ['element width 0', 'value.too_small', ['min' => 1]];
        yield 'element negative offset' => ['element negative offset', 'value.negative', []];
        yield 'pole index beyond the poles' => ['pole index beyond the poles', 'value.out_of_range', ['min' => 0, 'max' => 1]];

        yield 'element overlaps element' => ['element overlaps element', 'rail.overlap', []];
        yield 'element does not fit the rail' => ['element does not fit the rail', 'rail.does_not_fit', []];
        yield 'rail block 2 modules wide' => ['rail block 2 modules wide', 'rail_block.width', []];

        yield 'top row has 61 blocks' => ['61 terminal-row blocks', 'row.too_many_blocks', ['max' => 60, 'row' => 'top']];
        yield 'bottom row has 61 blocks' => ['bottom row has 61 blocks', 'row.too_many_blocks', ['max' => 60, 'row' => 'bottom']];
        yield 'row block wrong width' => ['row block wrong width (5 terminals on 2 modules)', 'row.block_width_mismatch', ['expected' => 3]];
        yield 'top row block does not fit' => ['row block does not fit the row', 'row.does_not_fit', ['row' => 'top']];
        yield 'bottom row block does not fit' => ['bottom row block ends past the rail width', 'row.does_not_fit', ['row' => 'bottom']];
        yield 'top row blocks overlap' => ['row blocks overlap', 'row.overlap', ['row' => 'top']];
        yield 'bottom row blocks overlap' => ['bottom row blocks overlap', 'row.overlap', ['row' => 'bottom']];

        yield '5 poles on 1 module' => ['5 poles on 1 module', 'device.pole_count', ['max' => 4, 'perModule' => 4]];
        yield '9 poles on 2 modules' => ['9 poles on 2 modules', 'device.pole_count', ['max' => 8, 'perModule' => 4]];
        yield 'device with a state' => ['device with a state', 'device.state_forbidden', []];
        yield 'device without on' => ['device without on', 'device.on_required', []];
        yield 'device without style' => ['device without style', 'device.style_required', []];
        yield 'device without poles' => ['device without poles (null)', 'device.poles_required', []];

        yield 'ATS width 1' => ['ATS width 1', 'ats.too_narrow', ['min' => 2]];
        yield 'ATS without state' => ['ATS without state', 'ats.state_required', []];
        yield 'ATS with on' => ['ATS with on', 'ats.on_forbidden', []];
        yield 'ATS with poles' => ['ATS with poles', 'ats.poles_forbidden', []];
        yield 'ATS with a style' => ['ATS with a style', 'ats.style_forbidden', []];

        yield '31 busbars on a rail' => ['31 busbars on a rail', 'busbars.too_many', ['max' => 30]];
        yield 'busbar anchor unknown' => ['busbar anchor unknown', 'busbar.anchor_missing', []];
        yield 'busbar anchor is an ATS' => ['busbar anchor is an ATS', 'busbar.anchor_not_device', []];
        yield 'busbar runs past the last item' => ['busbar runs past the last item of the rail', 'busbar.too_few', ['count' => 2]];
        yield 'busbar covers an ATS' => ['busbar covers an ATS', 'busbar.foreign_item', []];
        yield 'busbar gap' => ['busbar over devices with a free module between them', 'busbar.gap', []];
        yield 'busbar mixed sides' => ['busbar over devices with mixed sidesSwapped', 'busbar.mixed_sides', []];
        yield 'busbar already covered' => ['two busbars cover the same device (partial overlap)', 'busbar.already_covered', []];
        yield 'busbar count 61' => ['busbar count 61', 'value.out_of_range', ['min' => 2, 'max' => 60]];

        // coil devices, accessories and their terminals (keys start with "coil/accessory: ": the functional test reuses them)
        yield 'coil/accessory: contactor 8 poles' => ['contactor with 8 poles on 2 modules', 'device.pole_count_coil', ['max' => 7]];
        yield 'coil/accessory: impulse relay 4 poles' => ['impulse relay with 4 poles on 1 module', 'device.pole_count_coil', ['max' => 3]];
        yield 'coil/accessory: contactor 0 poles' => ['contactor without poles', 'device.pole_count_coil', ['max' => 7]];
        yield 'coil/accessory: device accessoryType' => ['device with an accessory type', 'device.accessory_type_forbidden', []];
        yield 'coil/accessory: device phases' => ['device with phases', 'device.phases_forbidden', []];
        yield 'coil/accessory: ATS accessoryType' => ['ATS with an accessory type', 'ats.accessory_type_forbidden', []];
        yield 'coil/accessory: ATS phases' => ['ATS with invalid phases', 'ats.phases_invalid', []];
        yield 'coil/accessory: no type' => ['accessory without a type', 'accessory.type_required', []];
        yield 'coil/accessory: spd without phases' => ['surge protector without phases', 'accessory.phases_required', []];
        yield 'coil/accessory: lamp without phases' => ['lamp without phases', 'accessory.phases_required', []];
        yield 'coil/accessory: socket with phases' => ['socket with phases', 'accessory.phases_forbidden', []];
        yield 'coil/accessory: spd 2 phases' => ['surge protector with 2 phases', 'accessory.phases_invalid', []];
        yield 'coil/accessory: lamp 0 phases' => ['lamp with 0 phases', 'accessory.phases_invalid', []];
        yield 'coil/accessory: on' => ['accessory with on', 'accessory.on_forbidden', []];
        yield 'coil/accessory: state' => ['accessory with a state', 'accessory.state_forbidden', []];
        yield 'coil/accessory: style' => ['accessory with a style', 'accessory.style_forbidden', []];
        yield 'coil/accessory: poles' => ['accessory with poles', 'accessory.poles_forbidden', []];
        yield 'coil/accessory: coil on a breaker' => ['coil terminal on a breaker', 'endpoint.terminal_unknown', []];
        yield 'coil/accessory: coil on an ATS' => ['coil terminal on an ATS', 'endpoint.terminal_unknown', []];
        yield 'coil/accessory: coil on an accessory' => ['coil terminal on an accessory', 'endpoint.terminal_unknown', []];
        yield 'coil/accessory: coil index 2' => ['coil terminal index 2', 'value.out_of_range', ['min' => 0, 'max' => 1]];
        yield 'coil/accessory: lamp L2' => ['accessory terminal outside the table (L2 of a single-phase lamp)', 'endpoint.terminal_unknown', []];
        yield 'coil/accessory: socket output' => ['output terminal on a socket', 'endpoint.terminal_unknown', []];
        yield 'coil/accessory: lamp output' => ['output terminal on a lamp', 'endpoint.terminal_unknown', []];
        yield 'coil/accessory: spd phase on output' => ['phase terminal on the output side of a surge protector', 'endpoint.terminal_unknown', []];
        yield 'coil/accessory: busbar anchor contactor' => ['busbar anchor is a contactor', 'busbar.anchor_has_coil', []];
        yield 'coil/accessory: busbar covers impulse relay' => ['busbar covers an impulse relay', 'busbar.coil_device', []];
        yield 'coil/accessory: busbar covers accessory' => ['busbar covers an accessory', 'busbar.foreign_item', []];
        yield 'coil/accessory: busbar anchor accessory' => ['busbar anchor is an accessory', 'busbar.anchor_not_device', []];

        // three-phase modules (keys start with "three-phase: ": the functional test reuses them)
        yield 'three-phase: L3 feed 1' => ['three-phase: L3 busbar feed index 1', 'endpoint.feed_unknown', []];
        yield 'three-phase: L3 feed 1 (start endpoint)' => ['three-phase: L3 busbar start endpoint feed index 1', 'endpoint.feed_unknown', []];
        yield 'three-phase: L3N feed 4' => ['three-phase: L3N busbar feed index 4', 'value.out_of_range', ['min' => 0, 'max' => 3]];
        yield 'three-phase: L3 feed -1' => ['three-phase: L3 busbar feed index negative', 'value.out_of_range', ['min' => 0, 'max' => 3]];
        yield 'three-phase: LN feed 2' => ['three-phase: LN busbar feed index 2', 'value.out_of_range', ['min' => 0, 'max' => 1]];
        yield 'three-phase: ATS phases 5' => ['three-phase: ATS phases 5', 'ats.phases_invalid', []];
        yield 'three-phase: ATS phases 0' => ['three-phase: ATS phases 0', 'ats.phases_invalid', []];
        yield 'three-phase: ATS phases 2' => ['three-phase: ATS phases 2', 'ats.phases_invalid', []];
        yield 'three-phase: 1-phase ATS input 4' => ['three-phase: ATS with explicit phases 1 input index 4', 'value.out_of_range', ['min' => 0, 'max' => 3]];
        yield 'three-phase: 3-phase ATS input 8' => ['three-phase: 3-phase ATS input index 8', 'value.out_of_range', ['min' => 0, 'max' => 7]];
        yield 'three-phase: 3-phase ATS output 4' => ['three-phase: 3-phase ATS output index 4', 'value.out_of_range', ['min' => 0, 'max' => 3]];
        yield 'three-phase: 3-phase ATS width 1' => ['three-phase: 3-phase ATS 1 module wide', 'ats.too_narrow', ['min' => 2]];
        yield 'three-phase: L3 mixed sides' => ['three-phase: L3 busbar over devices with mixed sidesSwapped', 'busbar.mixed_sides', []];
        yield 'three-phase: L3N anchor contactor' => ['three-phase: L3N busbar anchored on a contactor', 'busbar.anchor_has_coil', []];

        yield 'self-loop on a pole terminal' => ['self-loop on a pole terminal', 'wire.same_ends', []];
        yield 'unknown element id' => ['unknown element id', 'endpoint.element_unknown', []];
        yield 'unknown terminal block id' => ['unknown terminal block id', 'endpoint.block_unknown', []];
        yield 'unknown cable wire id' => ['unknown cable wire id', 'endpoint.cable_wire_unknown', []];
        yield 'unknown busbar id' => ['busbar endpoint with an unknown busbar id', 'endpoint.busbar_unknown', []];
        yield 'contact side top on a rail block' => ['contact side top on a rail block', 'endpoint.contact_side_rail', []];
        yield 'contact side left on a row block' => ['contact side left on a row block', 'endpoint.contact_side_row', []];
        yield 'pole endpoint without side' => ['pole endpoint without side', 'endpoint.shape', ['kind' => 'pole', 'fields' => 'elementId,poleIndex,side']];
        yield 'terminal endpoint without a contact side' => ['terminal endpoint without a contact side', 'endpoint.shape', ['kind' => 'terminal', 'fields' => 'terminalBlockId,terminalIndex,contactSide']];
        yield 'cable wire endpoint with a stray field' => ['cable wire endpoint with a contact side', 'endpoint.shape', ['kind' => 'cableWire', 'fields' => 'cableWireId']];
        yield 'busbar endpoint without a feed index' => ['busbar endpoint without a feed index', 'endpoint.shape', ['kind' => 'busbar', 'fields' => 'busbarId,feedIndex']];
    }

    /** @param array<string, scalar> $parameters */
    #[DataProvider('representativeViolations')]
    public function testViolationCodeAndParametersError(string $caseName, string $code, array $parameters): void
    {
        [$content, $path, $id] = self::invalidCases()[$caseName] ?? self::fail("Unknown invalid case \"$caseName\".");

        $matching = array_values(array_filter(
            self::violationsOf($content),
            static fn(Violation $v): bool => $v->propertyPath === $path && (null === $id || $v->id === $id),
        ));

        self::assertNotEmpty($matching, "No violation at $path.");
        self::assertContains($code, array_map(static fn(Violation $v): string => $v->code, $matching));
        $withCode = array_values(array_filter($matching, static fn(Violation $v): bool => $v->code === $code));
        self::assertEquals($parameters, $withCode[0]->parameters, 'Decimal ranges carry float bounds.');
        self::assertNotSame('', $withCode[0]->message);
    }

    /** @return iterable<string, array{string}> */
    public static function documentedValidatorCodes(): iterable
    {
        foreach (array_diff(array_keys(SharedFixtures::violationCodes()), self::OUTSIDE_THE_VALIDATOR, self::DEPRECATED_NOT_EMITTED) as $code) {
            yield $code => [$code];
        }
    }

    /** Every documented validator code is exercised by at least one invalid case (so the table stays honest). */
    #[DataProvider('documentedValidatorCodes')]
    public function testDocumentedCodeIsEmittedError(string $code): void
    {
        self::assertContains($code, self::emittedCodes(), "No invalid case emits \"$code\".");
    }

    public function testDeprecatedCodeIsNotEmittedError(): void
    {
        foreach (self::DEPRECATED_NOT_EMITTED as $code) {
            self::assertArrayHasKey($code, SharedFixtures::violationCodes(), 'Codes are never removed from the shared list.');
            self::assertNotContains($code, self::emittedCodes(), "\"$code\" is deprecated and must not be emitted.");
        }
    }

    public function testNoUndocumentedCodeIsEmittedError(): void
    {
        $undocumented = array_values(array_diff(self::emittedCodes(), array_keys(SharedFixtures::violationCodes())));

        self::assertSame([], $undocumented, 'Codes missing from shared/fixtures/violation-codes.json.');
    }

    public function testParameterNamesMatchTheSharedCodeListError(): void
    {
        $canonical = SharedFixtures::violationCodes();
        foreach (self::invalidCases() as $name => [$content]) {
            foreach (self::violationsOf($content) as $violation) {
                self::assertArrayHasKey($violation->code, $canonical, $name);
                $names = array_keys($violation->parameters);
                sort($names);
                self::assertSame($canonical[$violation->code], $names, "$name: parameter names of {$violation->code}");
            }
        }
    }

    public function testEveryViolationHasAWellFormedCodeAndScalarParametersError(): void
    {
        foreach (self::invalidCases() as $name => [$content]) {
            foreach (self::violationsOf($content) as $violation) {
                self::assertMatchesRegularExpression('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/', $violation->code, $name);
                self::assertNotSame('', $violation->message, $name);
                foreach (array_keys($violation->parameters) as $key) {
                    self::assertMatchesRegularExpression('/^[a-z][A-Za-z0-9]*$/', $key, "$name: camelCase parameter names");
                }
            }
        }
    }

    public function testSameCodeAlwaysHasTheSameParameterNamesError(): void
    {
        $namesByCode = [];
        foreach (self::invalidCases() as [$content]) {
            foreach (self::violationsOf($content) as $violation) {
                $names = array_keys($violation->parameters);
                sort($names);
                $namesByCode[$violation->code][] = implode(',', $names);
            }
        }

        foreach ($namesByCode as $code => $variants) {
            self::assertCount(1, array_unique($variants), "Parameter names of \"$code\" differ between cases.");
        }
    }

    /** @return list<string> */
    private static function emittedCodes(): array
    {
        /** @var list<string>|null $codes */
        static $codes = null;
        if (null === $codes) {
            $found = [];
            foreach (self::invalidCases() as [$content]) {
                foreach (self::violationsOf($content) as $violation) {
                    $found[$violation->code] = true;
                }
            }
            $codes = array_map(strval(...), array_keys($found));
        }

        return $codes;
    }

    /** @return array<string, array{array<string, mixed>, string, ?string}> */
    private static function invalidCases(): array
    {
        /** @var array<string, array{array<string, mixed>, string, ?string}> $cases */
        $cases = iterator_to_array(PanelContentCases::invalid());

        return $cases;
    }

    /**
     * @param array<string, mixed> $content
     *
     * @return list<Violation>
     */
    private static function violationsOf(array $content): array
    {
        try {
            /** @phpstan-ignore argument.type */
            new PanelContentValidator()->validate(B::toContent($content));
        } catch (PanelValidationException $e) {
            return $e->violations;
        }

        return [];
    }
}
