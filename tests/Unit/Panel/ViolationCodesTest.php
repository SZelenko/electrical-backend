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
    /** Codes the content validator never emits: name normalizer, constraint mapper, denormalizer, JSON objects where a list is required (ContentValidationTest), or the stored-vs-submitted layout version (PanelService, LayoutVersionAndLoadTest), or the PDF export (`pdf.*`: SvgSanitizer and PanelPdfExporter, see PdfViolationCodesTest and ExportPdfTest). */
    private const array OUTSIDE_THE_VALIDATOR = [
        'layout_version.downgrade', 'pdf.layout_outdated', 'pdf.svg_invalid', 'pdf.svg_too_large', 'value.blank', 'value.required', 'value.invalid_type', 'value.invalid', 'value.too_short', 'value.not_a_list',
        'email.invalid', 'email.already_registered', 'password.too_weak',
        'name.invalid_encoding', 'name.blank', 'name.surrounding_whitespace', 'name.control_characters', 'name.too_long',
    ];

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
        foreach (array_diff(array_keys(SharedFixtures::violationCodes()), self::OUTSIDE_THE_VALIDATOR) as $code) {
            yield $code => [$code];
        }
    }

    /** Every documented validator code is exercised by at least one invalid case (so the table stays honest). */
    #[DataProvider('documentedValidatorCodes')]
    public function testDocumentedCodeIsEmittedError(string $code): void
    {
        self::assertContains($code, self::emittedCodes(), "No invalid case emits \"$code\".");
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
