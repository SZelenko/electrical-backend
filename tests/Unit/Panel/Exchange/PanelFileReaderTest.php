<?php

declare(strict_types=1);

namespace App\Tests\Unit\Panel\Exchange;

use App\Entity\Panel\AccessoryType;
use App\Entity\Panel\AtsState;
use App\Entity\Panel\BusbarType;
use App\Entity\Panel\CableSide;
use App\Entity\Panel\ContactSide;
use App\Entity\Panel\DeviceStyle;
use App\Entity\Panel\ElementKind;
use App\Entity\Panel\EndpointKind;
use App\Entity\Panel\OutputLoad;
use App\Entity\Panel\TerminalSide;
use App\Entity\Panel\WireColour;
use App\Entity\Panel\WireCrossSection;
use App\Panel\Exchange\JsonCursor;
use App\Panel\Exchange\PanelFile;
use App\Panel\Exchange\PanelFileReader;
use App\Panel\PanelValidationException;
use App\Panel\Violation;
use App\Tests\Support\PanelExchangeFixtures as Fixtures;
use App\Tests\Support\PanelFileDoc;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(PanelFileReader::class)]
#[CoversClass(JsonCursor::class)]
final class PanelFileReaderTest extends TestCase
{
    private function read(string $json): PanelFile
    {
        return new PanelFileReader()->read($json);
    }

    /**
     * @param list<array{string, mixed}> $changes
     */
    private function readMutated(array $changes, string $fixture = 'valid/full.json'): PanelFile
    {
        return $this->read(PanelFileDoc::fixture($fixture)->withAll($changes)->json());
    }

    private function violation(string $json): Violation
    {
        try {
            $this->read($json);
        } catch (PanelValidationException $e) {
            self::assertCount(1, $e->violations, 'One violation per rejected file.');

            return $e->violations[0];
        }
        self::fail('Expected the file to be rejected.');
    }

    /**
     * @param list<array{string, mixed}> $changes
     */
    private function violationOfMutated(array $changes, string $fixture = 'valid/full.json'): Violation
    {
        return $this->violation(PanelFileDoc::fixture($fixture)->withAll($changes)->json());
    }

    /** @param array<string, scalar> $parameters */
    private function assertViolation(Violation $v, string $code, string $path, array $parameters = [], string $context = ''): void
    {
        self::assertSame($code, $v->code, $context . ' ' . $v->propertyPath);
        self::assertSame($path, $v->propertyPath, $context);
        self::assertSame($parameters, $v->parameters, $context);
        self::assertNotSame('', $v->message);
    }

    // ---- Success

    public function testMinimalFileSuccess(): void
    {
        $file = $this->read(Fixtures::raw('valid/minimal.json'));

        self::assertSame('Minimal panel', $file->name);
        $content = $file->content;
        self::assertSame(20, $content->railWidthModules);
        self::assertSame(PanelFile::LAYOUT_VERSION, $content->layoutVersion);
        self::assertSame(2, $content->layoutVersion);
        self::assertSame(CableSide::Top, $content->inputCableSide);
        self::assertSame(CableSide::Bottom, $content->outputCableSide);
        self::assertCount(1, $content->inputCables);
        self::assertSame([], $content->outputCables);
        self::assertSame([], $content->rails);
        self::assertSame([], $content->wires);
        $cable = $content->inputCables[0];
        self::assertSame(230.0, $cable->voltage);
        self::assertSame(50.0, $cable->frequency);
        self::assertSame(4.0, $cable->crossSection);
        self::assertSame([WireColour::Brown, WireColour::Blue], array_map(static fn($w) => $w->colour, $cable->wires));
    }

    public function testFullFileCoversEveryKindSuccess(): void
    {
        $content = $this->read(Fixtures::raw('valid/full.json'))->content;

        self::assertSame(40, $content->railWidthModules);
        self::assertSame(CableSide::Left, $content->inputCableSide);
        self::assertSame(CableSide::Right, $content->outputCableSide);
        self::assertSame([230.0, 400.0], array_map(static fn($c) => $c->voltage, $content->inputCables));
        self::assertSame([OutputLoad::Socket, OutputLoad::Lighting, OutputLoad::Socket], array_map(static fn($c) => $c->load, $content->outputCables));
        self::assertSame('Лампи в коридорі', $content->outputCables[1]->description);
        self::assertCount(3, $content->terminalRow);
        self::assertNull($content->terminalRow[0]->colour);
        self::assertSame(WireColour::GreenYellow, $content->terminalRow[1]->colour);
        self::assertCount(4, $content->bottomTerminalRow);

        $elements = $content->rails[0]->elements;
        self::assertSame(150.0, $content->rails[0]->spacingMm);
        self::assertSame(
            [DeviceStyle::Breaker, DeviceStyle::Rcd, DeviceStyle::VoltageRelay, DeviceStyle::Rcbo, DeviceStyle::Switch, DeviceStyle::Contactor, DeviceStyle::ImpulseRelay],
            array_map(static fn($e) => $e->style, \array_slice($elements, 0, 7)),
        );
        self::assertFalse($elements[3]->on);
        self::assertTrue($elements[2]->poles[1]->transit ?? false);
        self::assertFalse($elements[2]->poles[0]->transit ?? true);
        self::assertTrue($elements[4]->sidesSwapped);
        self::assertSame(ElementKind::Ats, $elements[7]->kind);
        self::assertSame([AtsState::A, 1], [$elements[7]->state, $elements[7]->phases]);
        self::assertSame([AtsState::B, 3], [$elements[8]->state, $elements[8]->phases]);
        self::assertNull($elements[7]->poles);
        self::assertNull($elements[7]->on);
        self::assertSame([AccessoryType::Spd, 1], [$elements[9]->accessoryType, $elements[9]->phases]);
        self::assertSame([AccessoryType::Spd, 3], [$elements[10]->accessoryType, $elements[10]->phases]);
        self::assertSame(AccessoryType::Socket, $elements[11]->accessoryType);
        self::assertNull($elements[11]->phases, 'A socket has null phases.');
        self::assertSame([AccessoryType::Lamp, 3], [$elements[13]->accessoryType, $elements[13]->phases]);
        self::assertSame(12, $content->rails[0]->terminalBlocks[0]->terminalCount);
        self::assertSame(BusbarType::LN, $content->rails[0]->busbars[0]->type);
        self::assertNull($content->rails[0]->busbars[0]->colour);
        self::assertSame(['L3N', 'L'], array_map(static fn($b) => $b->type->value, $content->rails[1]->busbars));
        self::assertSame(WireColour::GreenYellow, $content->rails[1]->busbars[1]->colour);
        self::assertSame(200.0, $content->rails[1]->spacingMm);

        $kinds = [];
        foreach ($content->wires as $wire) {
            $kinds[$wire->start->kind->value] = true;
            $kinds[$wire->end->kind->value] = true;
        }
        self::assertEqualsCanonicalizing(['pole', 'terminal', 'cableWire', 'busbar'], array_keys($kinds));
        $first = $content->wires[0];
        self::assertSame(EndpointKind::CableWire, $first->start->kind);
        self::assertSame([EndpointKind::Pole, 0, TerminalSide::Input], [$first->end->kind, $first->end->poleIndex, $first->end->side]);
        self::assertSame([10.0, 110.0], [$first->bends[0]->x, $first->bends[0]->y], 'Bends are tenths of a mm in the file, mm in the web model.');
        self::assertSame([24.4, 110.0], [$first->bends[1]->x, $first->bends[1]->y]);
        self::assertSame(WireCrossSection::Mm4, $first->crossSection);
        $coil = array_values(array_filter($content->wires, static fn($w) => TerminalSide::Coil === $w->end->side || TerminalSide::Coil === $w->start->side));
        self::assertNotSame([], $coil, 'The fixture has coil endpoints.');
        $terminal = array_values(array_filter($content->wires, static fn($w) => EndpointKind::Terminal === $w->start->kind && ContactSide::Bottom === $w->start->contactSide));
        self::assertNotSame([], $terminal);
        self::assertSame([9999.9, 9999.9], [$content->wires[11]->bends[0]->x, $content->wires[11]->bends[0]->y], 'The largest bend coordinate.');
        $colours = array_unique(array_map(static fn($w) => $w->colour->value, $content->wires));
        self::assertEqualsCanonicalizing(['black', 'brown', 'red', 'blue', 'grey', 'green-yellow'], array_values($colours));
    }

    public function testTrashedAtIsAcceptedAndIgnoredSuccess(): void
    {
        $trashed = $this->read(Fixtures::raw('valid/trashed.json'));
        $minimal = $this->read(Fixtures::raw('valid/minimal.json'));

        self::assertSame('Trashed panel', $trashed->name);
        self::assertEquals($minimal->content, $trashed->content);
    }

    /** @return iterable<string, array{string}> */
    public static function validFixtures(): iterable
    {
        foreach (Fixtures::validFiles() as $file) {
            yield $file => [$file];
        }
    }

    #[DataProvider('validFixtures')]
    public function testEveryValidFixtureIsReadSuccess(string $file): void
    {
        $content = $this->read(Fixtures::raw($file))->content;

        self::assertSame(PanelFile::LAYOUT_VERSION, $content->layoutVersion);
        self::assertNotSame([], $content->inputCables);
    }

    public function testFileIdAndTimestampsAreOnlyValidatedSuccess(): void
    {
        $file = $this->readMutated([['id', 'not-a-uuid-and-never-used'], ['createdAt', '1999-01-01T00:00:00Z']], 'valid/minimal.json');

        self::assertSame('Minimal panel', $file->name);
    }

    public function testNameIsReturnedAsWrittenNotNormalisedSuccess(): void
    {
        $file = $this->readMutated([['name', "  Щит\u{a0}"]], 'valid/minimal.json');

        self::assertSame("  Щит\u{a0}", $file->name);
    }

    public function testWhitespaceAndKeyOrderAreFreeSuccess(): void
    {
        $compact = PanelFileDoc::fixture('valid/minimal.json')->json();
        $reordered = PanelFileDoc::of(array_reverse(PanelFileDoc::fixture('valid/minimal.json')->toArray(), true))->json();

        self::assertEquals($this->read($compact)->content, $this->read($reordered)->content);
    }

    public function testInt32BoundariesAreAcceptedByTheReaderSuccess(): void
    {
        $file = $this->readMutated([['content.railWidthModules', 2147483647], ['content.inputCables[0].label', 'x']], 'valid/minimal.json');
        $low = $this->readMutated([['content.railWidthModules', -2147483648]], 'valid/minimal.json');

        self::assertSame(2147483647, $file->content->railWidthModules);
        self::assertSame(-2147483648, $low->content->railWidthModules);
    }

    /** @return iterable<string, array{string}> */
    public static function acceptedTimestamps(): iterable
    {
        yield 'whole seconds' => ['2026-11-29T10:15:30Z'];
        yield 'start of the epoch' => ['1970-01-01T00:00:00Z'];
        yield 'last second of a day' => ['2026-12-31T23:59:59Z'];
        yield 'leap day' => ['2028-02-29T12:00:00Z'];
        yield 'zero fraction' => ['2026-11-29T10:15:30.0Z'];
        yield 'nine zero fraction digits' => ['2026-11-29T10:15:30.000000000Z'];
    }

    #[DataProvider('acceptedTimestamps')]
    public function testTimestampSuccess(string $timestamp): void
    {
        $file = $this->readMutated([['createdAt', $timestamp], ['updatedAt', $timestamp], ['trashedAt', $timestamp]], 'valid/minimal.json');

        self::assertSame('Minimal panel', $file->name);
    }

    // ---- Error: import.invalid_json

    /** @return iterable<string, array{string}> */
    public static function notJson(): iterable
    {
        yield 'empty' => [''];
        yield 'truncated' => ['{"formatVersion": 1, '];
        yield 'BOM' => ["\xEF\xBB\xBF" . '{"formatVersion": 1}'];
        yield 'invalid UTF-8' => ["{\"formatVersion\": 1, \"name\": \"\xff\"}"];
        yield 'duplicate key' => ['{"formatVersion": 1, "formatVersion": 1}'];
        yield 'trailing data' => ['{"formatVersion": 1} x'];
        yield 'lone surrogate in the name' => ['{"formatVersion": 1, "name": "\ud800"}'];
        yield 'nested too deep' => ['{"formatVersion": 1, "x": ' . '[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[[' . ']]]]]]]]]]]]]]]]]]]]]]]]]]]]]]]]]' . '}'];
    }

    #[DataProvider('notJson')]
    public function testMalformedJsonError(string $json): void
    {
        $this->assertViolation($this->violation($json), 'import.invalid_json', '');
    }

    public function testMalformedJsonIsReportedBeforeTheVersionError(): void
    {
        $this->assertViolation($this->violation('{"formatVersion": 2, "formatVersion": 2}'), 'import.invalid_json', '');
    }

    // ---- Error: formatVersion

    public function testNonObjectRootExpectsAnObjectError(): void
    {
        foreach (['[]', '[1]', '"x"', '1', 'null', 'true'] as $json) {
            $this->assertViolation($this->violation($json), 'import.invalid_type', '', ['expected' => 'object']);
        }
    }

    /** @return iterable<string, array{mixed}> */
    public static function unsupportedVersions(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => [-1];
        yield 'null' => [null];
        yield 'string' => ['1'];
        yield 'decimal one' => [1.5];
        yield 'bool' => [true];
        yield 'list' => [[1]];
        yield 'object' => [['a' => 1]];
        yield 'huge negative' => ['-99999999999999999999'];
    }

    #[DataProvider('unsupportedVersions')]
    public function testUnsupportedFormatVersionError(mixed $version): void
    {
        $json = PanelFileDoc::fixture('valid/minimal.json')->with('formatVersion', $version)->json();
        if ('-99999999999999999999' === $version) {
            $json = str_replace('"-99999999999999999999"', '-99999999999999999999', $json);
        }

        $this->assertViolation($this->violation($json), 'import.unsupported_version', 'formatVersion', ['supported' => 1]);
    }

    public function testMissingFormatVersionError(): void
    {
        $violation = $this->violationOfMutated([['formatVersion', PanelFileDoc::REMOVE]], 'valid/minimal.json');

        $this->assertViolation($violation, 'import.unsupported_version', 'formatVersion', ['supported' => 1]);
    }

    public function testDecimalOneIsNotAFormatVersionError(): void
    {
        $json = str_replace('"formatVersion" : 1', '"formatVersion" : 1.0', Fixtures::raw('valid/minimal.json'));

        $this->assertViolation($this->violation($json), 'import.unsupported_version', 'formatVersion', ['supported' => 1]);
    }

    /** @return iterable<string, array{string}> */
    public static function newerVersions(): iterable
    {
        yield 'two' => ['2'];
        yield 'many' => ['99'];
        yield 'int32 max' => ['2147483647'];
        yield 'beyond int64' => ['99999999999999999999'];
    }

    #[DataProvider('newerVersions')]
    public function testNewerFormatVersionError(string $version): void
    {
        $json = str_replace('"formatVersion" : 1', '"formatVersion" : ' . $version, Fixtures::raw('valid/minimal.json'));

        $this->assertViolation($this->violation($json), 'import.newer_version', 'formatVersion', ['supported' => 1]);
    }

    public function testFormatVersionIsCheckedBeforeTheStructureError(): void
    {
        // A newer file may well have other members; it must be reported as "newer", not as an unknown property.
        $newer = $this->violationOfMutated([['formatVersion', 2], ['somethingNew', true], ['content', PanelFileDoc::REMOVE]], 'valid/minimal.json');
        $older = $this->violationOfMutated([['formatVersion', 0], ['somethingNew', true]], 'valid/minimal.json');

        self::assertSame('import.newer_version', $newer->code);
        self::assertSame('import.unsupported_version', $older->code);
    }

    // ---- Error: structure

    public function testMissingPropertyError(): void
    {
        $cases = [
            ['', 'id', [['id', PanelFileDoc::REMOVE]]],
            ['', 'name', [['name', PanelFileDoc::REMOVE]]],
            ['', 'createdAt', [['createdAt', PanelFileDoc::REMOVE]]],
            ['', 'updatedAt', [['updatedAt', PanelFileDoc::REMOVE]]],
            ['', 'content', [['content', PanelFileDoc::REMOVE]]],
            ['content.', 'railWidthModules', [['content.railWidthModules', PanelFileDoc::REMOVE]]],
            ['content.', 'wires', [['content.wires', PanelFileDoc::REMOVE]]],
            ['content.inputCables[0].', 'frequencyHundredths', [['content.inputCables[0].frequencyHundredths', PanelFileDoc::REMOVE]]],
            ['content.inputCables[1].wires[0].', 'colour', [['content.inputCables[1].wires[0].colour', PanelFileDoc::REMOVE]]],
            ['content.outputCables[2].', 'load', [['content.outputCables[2].load', PanelFileDoc::REMOVE]]],
            ['content.terminalRow[1].', 'colour', [['content.terminalRow[1].colour', PanelFileDoc::REMOVE]]],
            ['content.rails[1].', 'busbars', [['content.rails[1].busbars', PanelFileDoc::REMOVE]]],
            ['content.rails[0].elements[0].', 'poles', [['content.rails[0].elements[0].poles', PanelFileDoc::REMOVE]]],
            ['content.rails[0].elements[0].poles[0].', 'transit', [['content.rails[0].elements[0].poles[0]', new \stdClass()]]],
            ['content.rails[0].elements[7].', 'phases', [['content.rails[0].elements[7].phases', PanelFileDoc::REMOVE]]],
            ['content.rails[0].elements[11].', 'phases', [['content.rails[0].elements[11].phases', PanelFileDoc::REMOVE]]],
            ['content.rails[0].busbars[0].', 'colour', [['content.rails[0].busbars[0].colour', PanelFileDoc::REMOVE]]],
            ['content.wires[0].', 'bends', [['content.wires[0].bends', PanelFileDoc::REMOVE]]],
            ['content.wires[0].start.', 'cableWireId', [['content.wires[0].start.cableWireId', PanelFileDoc::REMOVE]]],
            ['content.wires[0].end.', 'side', [['content.wires[0].end.side', PanelFileDoc::REMOVE]]],
            ['content.wires[0].bends[1].', 'y', [['content.wires[0].bends[1].y', PanelFileDoc::REMOVE]]],
        ];

        foreach ($cases as [$prefix, $key, $changes]) {
            $this->assertViolation($this->violationOfMutated($changes), 'import.missing_property', $prefix . $key, [], $prefix . $key);
        }
    }

    public function testMissingDeviceKeyIsReportedForItsOwnKindOnlyError(): void
    {
        // `state` belongs to an ATS: a device without it is fine, a device WITH it is an unknown property.
        $violation = $this->violationOfMutated([['content.rails[0].elements[0].state', 'A']]);

        $this->assertViolation($violation, 'import.unknown_property', 'content.rails[0].elements[0].state');
    }

    public function testNullWhereAValueIsRequiredIsATypeErrorNotAMissingOneError(): void
    {
        $violation = $this->violationOfMutated([['content.railWidthModules', null]], 'valid/minimal.json');

        $this->assertViolation($violation, 'import.invalid_type', 'content.railWidthModules', ['expected' => 'integer']);
    }

    public function testNullColourOnlyWhereTheFormatAllowsItError(): void
    {
        $wire = $this->violationOfMutated([['content.wires[0].colour', null]]);
        $cable = $this->violationOfMutated([['content.inputCables[0].wires[0].colour', null]]);

        $this->assertViolation($wire, 'import.invalid_type', 'content.wires[0].colour', ['expected' => 'string']);
        $this->assertViolation($cable, 'import.invalid_type', 'content.inputCables[0].wires[0].colour', ['expected' => 'string']);
    }

    /** @return iterable<string, array{list<array{string, mixed}>, string, string}> */
    public static function typeErrors(): iterable
    {
        yield 'name is a number' => [[['name', 5]], 'name', 'string'];
        yield 'name is null' => [[['name', null]], 'name', 'string'];
        yield 'id is a list' => [[['id', []]], 'id', 'string'];
        yield 'createdAt is a number' => [[['createdAt', 1]], 'createdAt', 'string'];
        yield 'trashedAt is null' => [[['trashedAt', null]], 'trashedAt', 'string'];
        yield 'content is a list' => [[['content', []]], 'content', 'object'];
        yield 'content is a string' => [[['content', 'x']], 'content', 'object'];
        yield 'width is a string' => [[['content.railWidthModules', '20']], 'content.railWidthModules', 'integer'];
        yield 'width is a bool' => [[['content.railWidthModules', true]], 'content.railWidthModules', 'integer'];
        yield 'side is a number' => [[['content.inputCableSide', 1]], 'content.inputCableSide', 'string'];
        yield 'wires is an object' => [[['content.wires', new \stdClass()]], 'content.wires', 'array'];
        yield 'wires is a string' => [[['content.wires', 'none']], 'content.wires', 'array'];
        yield 'a wire is a number' => [[['content.wires[2]', 5]], 'content.wires[2]', 'object'];
        yield 'a wire is a list' => [[['content.wires[2]', [1]]], 'content.wires[2]', 'object'];
        yield 'a rail is null' => [[['content.rails[1]', null]], 'content.rails[1]', 'object'];
        yield 'on is a string' => [[['content.rails[0].elements[0].on', 'yes']], 'content.rails[0].elements[0].on', 'boolean'];
        yield 'on is a number' => [[['content.rails[0].elements[0].on', 1]], 'content.rails[0].elements[0].on', 'boolean'];
        yield 'sidesSwapped is null' => [[['content.rails[0].elements[0].sidesSwapped', null]], 'content.rails[0].elements[0].sidesSwapped', 'boolean'];
        yield 'transit is a string' => [[['content.rails[0].elements[0].poles[0].transit', 'false']], 'content.rails[0].elements[0].poles[0].transit', 'boolean'];
        yield 'poles is an object' => [[['content.rails[0].elements[0].poles', new \stdClass()]], 'content.rails[0].elements[0].poles', 'array'];
        yield 'label is a number' => [[['content.inputCables[0].label', 1]], 'content.inputCables[0].label', 'string'];
        yield 'terminal count is a string' => [[['content.terminalRow[0].terminalCount', '3']], 'content.terminalRow[0].terminalCount', 'integer'];
        yield 'cable wire id is a number' => [[['content.wires[0].start.cableWireId', 7]], 'content.wires[0].start.cableWireId', 'string'];
        yield 'bend is a string' => [[['content.wires[0].bends[0].x', '10']], 'content.wires[0].bends[0].x', 'integer'];
        yield 'bends hold numbers' => [[['content.wires[0].bends', [1, 2]]], 'content.wires[0].bends[0]', 'object'];
        yield 'ats phases is null' => [[['content.rails[0].elements[7].phases', null]], 'content.rails[0].elements[7].phases', 'integer'];
        yield 'phases is a string' => [[['content.rails[0].elements[7].phases', '1']], 'content.rails[0].elements[7].phases', 'integer'];
        yield 'accessory phases is a string' => [[['content.rails[0].elements[9].phases', '3']], 'content.rails[0].elements[9].phases', 'integer'];
    }

    /**
     * @param list<array{string, mixed}> $changes
     */
    #[DataProvider('typeErrors')]
    public function testWrongTypeError(array $changes, string $path, string $expected): void
    {
        $this->assertViolation($this->violationOfMutated($changes), 'import.invalid_type', $path, ['expected' => $expected]);
    }

    public function testUnknownPropertyError(): void
    {
        $cases = [
            ['extra', [['extra', 1]]],
            ['content.layoutVersion', [['content.layoutVersion', 2]]],
            ['content.inputCables[0].crossSection', [['content.inputCables[0].crossSection', 4]]],
            ['content.outputCables[1].wires[0].bogus', [['content.outputCables[1].wires[0].bogus', null]]],
            ['content.rails[1].elements[0].transit', [['content.rails[1].elements[0].transit', false]]],
            ['content.rails[0].elements[0].poles[0].colour', [['content.rails[0].elements[0].poles[0].colour', 'red']]],
            ['content.rails[0].elements[7].on', [['content.rails[0].elements[7].on', true]]],
            ['content.rails[0].elements[9].style', [['content.rails[0].elements[9].style', 'breaker']]],
            ['content.rails[0].busbars[0].label', [['content.rails[0].busbars[0].label', 'x']]],
            ['content.wires[0].start.elementId', [['content.wires[0].start.elementId', 'x']]],
            ['content.wires[0].end.cableWireId', [['content.wires[0].end.cableWireId', 'x']]],
            ['content.wires[0].bends[0].z', [['content.wires[0].bends[0].z', 1]]],
        ];

        foreach ($cases as [$path, $changes]) {
            $this->assertViolation($this->violationOfMutated($changes), 'import.unknown_property', $path);
        }
    }

    public function testFirstUnknownPropertyInDocumentOrderIsReportedError(): void
    {
        $json = str_replace('"name"', '"zzz": 1, "aaa": 2, "name"', PanelFileDoc::fixture('valid/minimal.json')->json());

        $this->assertViolation($this->violation($json), 'import.unknown_property', 'zzz');
    }

    public function testMissingPropertyWinsOverAnUnknownOneError(): void
    {
        $violation = $this->violationOfMutated([['extra', 1], ['name', PanelFileDoc::REMOVE]], 'valid/minimal.json');

        $this->assertViolation($violation, 'import.missing_property', 'name');
    }

    public function testLongUnknownPropertyNameIsCutInThePathError(): void
    {
        $long = str_repeat('k', 100);
        $json = str_replace('"name"', '"' . $long . '": 1, "name"', PanelFileDoc::fixture('valid/minimal.json')->json());
        $nested = str_replace('"label"', '"' . str_repeat('щ', 100) . '": 1, "label"', PanelFileDoc::fixture('valid/minimal.json')->json());

        $top = $this->violation($json);
        $deep = $this->violation($nested);

        $this->assertViolation($top, 'import.unknown_property', str_repeat('k', 59) . '…');
        self::assertSame(60, mb_strlen($top->propertyPath));
        $this->assertViolation($deep, 'import.unknown_property', 'content.inputCables[0].' . str_repeat('щ', 59) . '…');
    }

    public function testShortUnknownPropertyNameIsNotCutError(): void
    {
        $name = str_repeat('k', 60);
        $json = str_replace('"name"', '"' . $name . '": 1, "name"', PanelFileDoc::fixture('valid/minimal.json')->json());

        self::assertSame($name, $this->violation($json)->propertyPath);
    }

    // ---- Error: numbers

    /** @return iterable<string, array{string}> */
    public static function badNumberLiterals(): iterable
    {
        yield 'decimal' => ['20.5'];
        yield 'integral decimal' => ['20.0'];
        yield 'exponent' => ['2e1'];
        yield 'integral exponent' => ['2E+1'];
        yield 'negative exponent' => ['2e-1'];
        yield 'above int32' => ['2147483648'];
        yield 'below int32' => ['-2147483649'];
        yield 'above int64' => ['9223372036854775808'];
        yield 'far above int64' => ['99999999999999999999999999'];
        yield 'far below int64' => ['-99999999999999999999999999'];
        yield 'overflowing exponent' => ['1e999'];
    }

    #[DataProvider('badNumberLiterals')]
    public function testInvalidNumberError(string $literal): void
    {
        $json = str_replace('"railWidthModules" : 20', '"railWidthModules" : ' . $literal, Fixtures::raw('valid/minimal.json'));

        $this->assertViolation($this->violation($json), 'import.invalid_number', 'content.railWidthModules');
    }

    public function testScaledValuesMustBeIntegersToo(): void
    {
        $voltage = str_replace('"voltageTenths" : 2300', '"voltageTenths" : 230.0', Fixtures::raw('valid/minimal.json'));
        $bend = str_replace('"x" : 100', '"x" : 10.5', Fixtures::raw('invalid/unknown-property-nested.json'));
        $spacing = str_replace('"spacingTenths" : 1500', '"spacingTenths" : 1.5e3', Fixtures::raw('valid/full.json'));

        $this->assertViolation($this->violation($voltage), 'import.invalid_number', 'content.inputCables[0].voltageTenths');
        self::assertSame('import.invalid_number', $this->violation($spacing)->code);
        self::assertSame('content.rails[0].spacingTenths', $this->violation($spacing)->propertyPath);
        self::assertNotSame('', $bend);
    }

    public function testNumberWhereAStringIsExpectedIsATypeErrorError(): void
    {
        $violation = $this->violationOfMutated([['content.inputCables[0].label', 12]], 'valid/minimal.json');

        $this->assertViolation($violation, 'import.invalid_type', 'content.inputCables[0].label', ['expected' => 'string']);
    }

    // ---- Error: values

    /** @return iterable<string, array{list<array{string, mixed}>, string}> */
    public static function badValues(): iterable
    {
        yield 'cable side' => [[['content.inputCableSide', 'middle']], 'content.inputCableSide'];
        yield 'cable side case' => [[['content.outputCableSide', 'Top']], 'content.outputCableSide'];
        yield 'empty cable side' => [[['content.outputCableSide', '']], 'content.outputCableSide'];
        yield 'load' => [[['content.outputCables[0].load', 'heating']], 'content.outputCables[0].load'];
        yield 'cable wire colour' => [[['content.inputCables[0].wires[0].colour', 'pink']], 'content.inputCables[0].wires[0].colour'];
        yield 'green yellow with an underscore' => [[['content.wires[0].colour', 'green_yellow']], 'content.wires[0].colour'];
        yield 'block colour' => [[['content.terminalRow[0].colour', 'purple']], 'content.terminalRow[0].colour'];
        yield 'busbar colour' => [[['content.rails[0].busbars[0].colour', 'pink']], 'content.rails[0].busbars[0].colour'];
        yield 'busbar type' => [[['content.rails[0].busbars[0].type', 'N']], 'content.rails[0].busbars[0].type'];
        yield 'element kind' => [[['content.rails[0].elements[0].kind', 'fuse']], 'content.rails[0].elements[0].kind'];
        yield 'device style' => [[['content.rails[0].elements[0].style', 'fuse']], 'content.rails[0].elements[0].style'];
        yield 'ats state' => [[['content.rails[0].elements[7].state', 'C']], 'content.rails[0].elements[7].state'];
        yield 'ats state lowercase a' => [[['content.rails[0].elements[7].state', 'a']], 'content.rails[0].elements[7].state'];
        yield 'accessory type' => [[['content.rails[0].elements[9].accessoryType', 'fan']], 'content.rails[0].elements[9].accessoryType'];
        yield 'ats phases 2' => [[['content.rails[0].elements[7].phases', 2]], 'content.rails[0].elements[7].phases'];
        yield 'ats phases 0' => [[['content.rails[0].elements[7].phases', 0]], 'content.rails[0].elements[7].phases'];
        yield 'accessory phases 4' => [[['content.rails[0].elements[9].phases', 4]], 'content.rails[0].elements[9].phases'];
        yield 'wire cross-section' => [[['content.wires[0].crossSection', '3']], 'content.wires[0].crossSection'];
        yield 'wire cross-section as a decimal string' => [[['content.wires[0].crossSection', '4.0']], 'content.wires[0].crossSection'];
        yield 'endpoint kind' => [[['content.wires[0].start.kind', 'socket']], 'content.wires[0].start.kind'];
        yield 'pole side' => [[['content.wires[0].end.side', 'left']], 'content.wires[0].end.side'];
        yield 'contact side' => [[['content.wires[3].end.contactSide', 'middle']], 'content.wires[3].end.contactSide'];
    }

    /**
     * @param list<array{string, mixed}> $changes
     */
    #[DataProvider('badValues')]
    public function testInvalidValueError(array $changes, string $path): void
    {
        $this->assertViolation($this->violationOfMutated($changes), 'import.invalid_value', $path);
    }

    public function testWireCrossSectionIsAnEnumNotANumberError(): void
    {
        $violation = $this->violationOfMutated([['content.wires[0].crossSection', 4]]);

        $this->assertViolation($violation, 'import.invalid_type', 'content.wires[0].crossSection', ['expected' => 'string']);
    }

    /** @return iterable<string, array{string}> */
    public static function badTimestamps(): iterable
    {
        yield 'empty' => [''];
        yield 'date only' => ['2026-11-29'];
        yield 'space instead of T' => ['2026-11-29 10:15:30Z'];
        yield 'no zone' => ['2026-11-29T10:15:30'];
        yield 'offset' => ['2026-11-29T10:15:30+00:00'];
        yield 'offset with hours' => ['2026-11-29T12:15:30+02:00'];
        yield 'lowercase z' => ['2026-11-29T10:15:30z'];
        yield 'lowercase t' => ['2026-11-29t10:15:30Z'];
        yield 'no seconds' => ['2026-11-29T10:15Z'];
        yield 'non-zero fraction' => ['2026-11-29T10:15:30.5Z'];
        yield 'non-zero millis' => ['2026-11-29T10:15:30.123Z'];
        yield 'ten fraction digits' => ['2026-11-29T10:15:30.0000000000Z'];
        yield 'dot without digits' => ['2026-11-29T10:15:30.Z'];
        yield 'comma fraction' => ['2026-11-29T10:15:30,0Z'];
        yield 'month 13' => ['2026-13-01T10:15:30Z'];
        yield 'month 0' => ['2026-00-10T10:15:30Z'];
        yield 'day 0' => ['2026-11-00T10:15:30Z'];
        yield 'february 30' => ['2026-02-30T10:15:30Z'];
        yield 'february 29 in a common year' => ['2027-02-29T10:15:30Z'];
        yield 'november 31' => ['2026-11-31T10:15:30Z'];
        yield 'hour 24' => ['2026-11-29T24:00:00Z'];
        yield 'minute 60' => ['2026-11-29T10:60:00Z'];
        yield 'leap second' => ['2026-11-29T23:59:60Z'];
        yield 'two-digit year' => ['26-11-29T10:15:30Z'];
        yield 'five-digit year' => ['12026-11-29T10:15:30Z'];
        yield 'surrounding space' => [' 2026-11-29T10:15:30Z'];
        yield 'epoch number as text' => ['1764411330'];
        yield 'words' => ['yesterday'];
    }

    #[DataProvider('badTimestamps')]
    public function testInvalidTimestampError(string $timestamp): void
    {
        foreach (['createdAt', 'updatedAt', 'trashedAt'] as $key) {
            $violation = $this->violationOfMutated([[$key, $timestamp]], 'valid/minimal.json');

            $this->assertViolation($violation, 'import.invalid_value', $key);
        }
    }

    public function testTimestampWithATrailingNewlineIsRejectedError(): void
    {
        $violation = $this->violationOfMutated([['createdAt', "2026-11-29T10:15:30Z\n"]], 'valid/minimal.json');

        $this->assertViolation($violation, 'import.invalid_value', 'createdAt');
    }

    // ---- Shared invalid fixtures

    /** @return iterable<string, array{string, string, string}> */
    public static function invalidFixtures(): iterable
    {
        foreach (Fixtures::expectedInvalid() as $file => $expected) {
            yield $file => [$file, $expected['code'], $expected['propertyPath']];
        }
    }

    #[DataProvider('invalidFixtures')]
    public function testEveryInvalidFixtureIsRejectedAsExpectedError(string $file, string $code, string $path): void
    {
        $violation = $this->violation(Fixtures::raw('invalid/' . $file));

        self::assertSame($code, $violation->code, $file);
        self::assertSame($path, $violation->propertyPath, $file);
    }

    public function testEveryInvalidFixtureIsListedInExpectedJsonError(): void
    {
        $files = array_map('basename', glob(Fixtures::dir() . '/invalid/*.json') ?: []);
        $files = array_values(array_diff($files, ['expected.json']));
        sort($files);
        $listed = array_keys(Fixtures::expectedInvalid());
        sort($listed);

        self::assertSame($files, $listed, 'Every invalid/*.json file needs an entry in invalid/expected.json and vice versa.');
    }

    public function testViolationCodesAreInTheSharedListSuccess(): void
    {
        $codes = \App\Tests\Support\SharedFixtures::violationCodes();
        $expected = [
            'import.invalid_json' => [], 'import.unsupported_version' => ['supported'], 'import.newer_version' => ['supported'],
            'import.invalid_type' => ['expected'], 'import.missing_property' => [], 'import.unknown_property' => [],
            'import.invalid_number' => [], 'import.invalid_value' => [], 'export.layout_outdated' => [], 'export.unrepresentable' => [],
        ];

        foreach ($expected as $code => $parameters) {
            self::assertSame($parameters, $codes[$code] ?? null, $code);
        }
        // every code the reader emits for the shared fixtures carries exactly the listed parameter names
        foreach (Fixtures::expectedInvalid() as $file => $entry) {
            $names = array_keys($this->violation(Fixtures::raw('invalid/' . $file))->parameters);
            sort($names);
            self::assertSame($codes[$entry['code']], $names, $file);
        }
    }
}
