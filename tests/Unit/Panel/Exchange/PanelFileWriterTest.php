<?php

declare(strict_types=1);

namespace App\Tests\Unit\Panel\Exchange;

use App\Entity\Panel\AccessoryType;
use App\Entity\Panel\ContactSide;
use App\Entity\Panel\ElementKind;
use App\Entity\Panel\EndpointKind;
use App\Panel\Content\BendDto;
use App\Panel\Content\ElementDto;
use App\Panel\Content\EndpointDto;
use App\Panel\Content\InputCableDto;
use App\Panel\Content\PanelContent;
use App\Panel\Content\RailDto;
use App\Panel\Content\WireDto;
use App\Panel\Exchange\PanelFile;
use App\Panel\Exchange\PanelFileReader;
use App\Panel\Exchange\PanelFileWriter;
use App\Panel\PanelValidationException;
use App\Tests\Support\PanelContentBuilder as B;
use App\Tests\Support\PanelExchangeFixtures as Fixtures;
use App\Tests\Support\PanelFileDoc;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(PanelFileWriter::class)]
final class PanelFileWriterTest extends TestCase
{
    private const string UTC_STAMP = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/';

    private function writeFixture(string $fixture, ?PanelContent $content = null): string
    {
        $data = PanelFileDoc::fixture($fixture);
        $content ??= new PanelFileReader()->read(Fixtures::raw($fixture))->content;

        return new PanelFileWriter()->write(
            $data->string('id'),
            $data->string('name'),
            new \DateTimeImmutable($data->string('createdAt')),
            new \DateTimeImmutable($data->string('updatedAt')),
            $content,
        );
    }

    private function decode(string $json): PanelFileDoc
    {
        return PanelFileDoc::parse($json);
    }

    private function unrepresentable(callable $write): void
    {
        try {
            $write();
            self::fail('Expected export.unrepresentable.');
        } catch (PanelValidationException $e) {
            self::assertCount(1, $e->violations);
            self::assertSame('export.unrepresentable', $e->violations[0]->code);
            self::assertSame('', $e->violations[0]->propertyPath);
            self::assertSame([], $e->violations[0]->parameters);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function validFixtures(): iterable
    {
        foreach (Fixtures::validFiles() as $file) {
            yield $file => [$file];
        }
    }

    // ---- Success

    /**
     * assertSame on the decoded arrays: values, types (an int stays an int) and the ORDER of every key match.
     */
    #[DataProvider('validFixtures')]
    public function testRewritingAFixtureGivesTheSameFileSuccess(string $fixture): void
    {
        $expected = PanelFileDoc::fixture($fixture)->without('trashedAt')->toArray(); // desktop-only: the web never writes it

        $written = $this->decode($this->writeFixture($fixture))->toArray();

        self::assertSame($expected, $written);
        self::assertSame(array_keys($expected), array_keys($written));
    }

    public function testRoundTripReadWriteReadIsEqualSuccess(): void
    {
        $reader = new PanelFileReader();
        foreach (Fixtures::validFiles() as $fixture) {
            $first = $reader->read(Fixtures::raw($fixture));
            $second = $reader->read($this->writeFixture($fixture, $first->content));

            self::assertEquals($first->content, $second->content, $fixture);
            self::assertSame($first->name, $second->name, $fixture);
        }
    }

    public function testRoundTripOfTheWebContentBuilderSampleSuccess(): void
    {
        $content = B::toContent(B::sample());
        $json = new PanelFileWriter()->write('a0000000-0000-4000-8000-000000000001', 'Sample', new \DateTimeImmutable('2026-01-01 00:00:00 UTC'), new \DateTimeImmutable('2026-01-02 00:00:00 UTC'), $content);

        $back = new PanelFileReader()->read($json)->content;

        self::assertEquals($content->rails, $back->rails);
        self::assertEquals($content->wires, $back->wires);
        self::assertEquals($content->inputCables, $back->inputCables);
        self::assertEquals($content->outputCables, $back->outputCables);
        self::assertSame($content->railWidthModules, $back->railWidthModules);
    }

    public function testFileFormatSuccess(): void
    {
        $json = $this->writeFixture('valid/full.json');

        self::assertStringEndsWith("}\n", $json);
        self::assertStringNotContainsString("\r", $json);
        self::assertStringNotContainsString('layoutVersion', $json);
        self::assertStringNotContainsString('trashedAt', $json);
        self::assertStringContainsString('Лампи в коридорі', $json, 'Unicode is written as is.');
        self::assertStringNotContainsString('\u', $json);
        self::assertSame(0, preg_match('/:\s*-?\d+\.\d/', $json), 'The file holds no decimal numbers.');
        self::assertSame(0, preg_match('/\d[eE][+-]?\d/', (string) preg_replace('/"[^"]*"/', '""', $json)), 'No exponents outside strings.');
    }

    public function testEnvelopeKeyOrderSuccess(): void
    {
        $data = $this->decode($this->writeFixture('valid/minimal.json'));

        self::assertSame(['formatVersion', 'id', 'name', 'createdAt', 'updatedAt', 'content'], $data->keys());
        self::assertSame(1, $data->get('formatVersion'));
        self::assertSame(PanelFile::FORMAT_VERSION, $data->get('formatVersion'));
        self::assertSame(
            ['railWidthModules', 'inputCableSide', 'outputCableSide', 'inputCables', 'outputCables', 'terminalRow', 'bottomTerminalRow', 'rails', 'wires'],
            $data->keys('content'),
        );
    }

    public function testEmptyListsStayListsNotObjectsSuccess(): void
    {
        $json = $this->writeFixture('valid/minimal.json');

        self::assertMatchesRegularExpression('/"rails": \[\]/', $json);
        self::assertMatchesRegularExpression('/"wires": \[\]/', $json);
        self::assertMatchesRegularExpression('/"terminalRow": \[\]/', $json);
    }

    public function testEachElementAndEndpointCarriesOnlyItsOwnKeysSuccess(): void
    {
        $data = $this->decode($this->writeFixture('valid/full.json'));
        $byKind = [];
        for ($i = 0; $i < $data->count('content.rails[0].elements'); ++$i) {
            $path = 'content.rails[0].elements[' . $i . ']';
            $byKind[$data->string($path . '.kind')] ??= $data->keys($path);
        }

        self::assertSame(['kind', 'id', 'offsetModules', 'widthModules', 'label', 'marking', 'sidesSwapped', 'style', 'on', 'poles'], $byKind['device']);
        self::assertSame(['kind', 'id', 'offsetModules', 'widthModules', 'label', 'marking', 'sidesSwapped', 'state', 'phases'], $byKind['ats']);
        self::assertSame(['kind', 'id', 'offsetModules', 'widthModules', 'label', 'marking', 'sidesSwapped', 'accessoryType', 'phases'], $byKind['accessory']);

        $endpointKeys = [];
        for ($i = 0; $i < $data->count('content.wires'); ++$i) {
            foreach (['start', 'end'] as $end) {
                $path = 'content.wires[' . $i . '].' . $end;
                $endpointKeys[$data->string($path . '.kind')] = $data->keys($path);
            }
        }
        self::assertSame(['kind', 'elementId', 'poleIndex', 'side'], $endpointKeys['pole']);
        self::assertSame(['kind', 'terminalBlockId', 'terminalIndex', 'contactSide'], $endpointKeys['terminal']);
        self::assertSame(['kind', 'cableWireId'], $endpointKeys['cableWire']);
        self::assertSame(['kind', 'busbarId', 'feedIndex'], $endpointKeys['busbar']);
    }

    public function testNullablesAreWrittenAsNullNotOmittedSuccess(): void
    {
        $data = $this->decode($this->writeFixture('valid/full.json'));

        self::assertTrue($data->has('content.rails[0].elements[11].phases'));
        self::assertNull($data->get('content.rails[0].elements[11].phases'));
        self::assertTrue($data->has('content.rails[0].busbars[0].colour'));
        self::assertNull($data->get('content.rails[0].busbars[0].colour'));
        self::assertNull($data->get('content.terminalRow[0].colour'));
    }

    public function testAtsWithoutPhasesIsWrittenAsOnePhaseSuccess(): void
    {
        $content = new PanelFileReader()->read(Fixtures::raw('valid/full.json'))->content;
        $ats = $content->rails[0]->elements[7];
        $legacy = new ElementDto($ats->kind, $ats->id, $ats->offsetModules, $ats->widthModules, $ats->label, $ats->marking, $ats->sidesSwapped, null, null, $ats->state, null, null, null);
        $rails = [new RailDto($content->rails[0]->id, $content->rails[0]->spacingMm, [$legacy], [], [])];

        $json = $this->writeFixture('valid/full.json', new PanelContent($content->railWidthModules, 2, $content->inputCableSide, $content->outputCableSide, $content->inputCables, [], [], [], $rails, []));

        self::assertSame(1, $this->decode($json)->get('content.rails[0].elements[0].phases'));
    }

    public function testTimestampsAreWrittenInUtcWholeSecondsSuccess(): void
    {
        $content = new PanelFileReader()->read(Fixtures::raw('valid/minimal.json'))->content;

        $json = new PanelFileWriter()->write(
            'a0000000-0000-4000-8000-000000000001',
            'Name',
            new \DateTimeImmutable('2026-11-26 22:15:00.987654', new \DateTimeZone('Europe/Kyiv')),
            new \DateTimeImmutable('2026-12-31 23:59:59.999999-05:00'),
            $content,
        );

        $data = $this->decode($json);
        self::assertSame('2026-11-26T20:15:00Z', $data->get('createdAt'));
        self::assertSame('2027-01-01T04:59:59Z', $data->get('updatedAt'));
        self::assertMatchesRegularExpression(self::UTC_STAMP, $data->string('createdAt'));
        self::assertMatchesRegularExpression(self::UTC_STAMP, $data->string('updatedAt'));
    }

    public function testScaledNumbersAreExactIntegersSuccess(): void
    {
        // 230.1 V, 49.99 Hz, 1.5 mm² and a 0.3 mm bend are the classic binary-float traps (0.1 + 0.2, 1.1 * 10, ...)
        $content = $this->contentWith(230.1, 49.99, 1.5, 0.3, 1234.5);

        $data = $this->decode($this->writeFixture('valid/minimal.json', $content));

        self::assertSame(2301, $data->get('content.inputCables[0].voltageTenths'));
        self::assertSame(4999, $data->get('content.inputCables[0].frequencyHundredths'));
        self::assertSame(150, $data->get('content.inputCables[0].crossSectionHundredths'));
        self::assertSame(3, $data->get('content.wires[0].bends[0].x'));
        self::assertSame(12345, $data->get('content.rails[0].spacingTenths'));
    }

    public function testInt32LimitsAreWrittenSuccess(): void
    {
        $content = $this->contentWith(230.0, 50.0, 4.0, 214748364.7, 10.0);

        $data = $this->decode($this->writeFixture('valid/minimal.json', $content));

        self::assertSame(2147483647, $data->get('content.wires[0].bends[0].x'));
    }

    // ---- Error

    public function testNumberWithTooManyDecimalsIsUnrepresentableError(): void
    {
        foreach ([[230.05, 50.0, 4.0, 1.0, 10.0], [230.0, 50.005, 4.0, 1.0, 10.0], [230.0, 50.0, 4.001, 1.0, 10.0], [230.0, 50.0, 4.0, 1.05, 10.0], [230.0, 50.0, 4.0, 1.0, 10.05]] as $numbers) {
            $content = $this->contentWith(...$numbers);

            $this->unrepresentable(fn() => $this->writeFixture('valid/minimal.json', $content));
        }
    }

    public function testNumberOutsideTheInt32RangeIsUnrepresentableError(): void
    {
        foreach ([[230.0, 50.0, 4.0, 214748364.8, 10.0], [230.0, 50.0, 4.0, 1.0, 214748364.8], [214748364.8, 50.0, 4.0, 1.0, 10.0], [230.0, 50.0, 4.0, -214748364.9, 10.0], [230.0, 50.0, 4.0, 1.0e30, 10.0]] as $numbers) {
            $content = $this->contentWith(...$numbers);

            $this->unrepresentable(fn() => $this->writeFixture('valid/minimal.json', $content));
        }
    }

    public function testInfiniteNumberIsUnrepresentableError(): void
    {
        foreach ([INF, -INF] as $value) {
            $content = $this->contentWith($value, 50.0, 4.0, 1.0, 10.0);

            $this->unrepresentable(fn() => $this->writeFixture('valid/minimal.json', $content));
        }
    }

    public function testNotANumberIsUnrepresentableError(): void
    {
        foreach ([[NAN, 50.0, 4.0, 1.0, 10.0], [230.0, NAN, 4.0, 1.0, 10.0], [230.0, 50.0, 4.0, NAN, 10.0], [230.0, 50.0, 4.0, 1.0, NAN]] as $numbers) {
            $content = $this->contentWith(...$numbers);

            $this->unrepresentable(fn() => $this->writeFixture('valid/minimal.json', $content));
        }
    }

    public function testDeviceWithoutItsKindFieldsIsUnrepresentableError(): void
    {
        foreach ([
            new ElementDto(ElementKind::Device, B::uuid(1), 0, 1, '', '', false, true, [new \App\Panel\Content\PoleDto(false)], null, null),
            new ElementDto(ElementKind::Device, B::uuid(1), 0, 1, '', '', false, null, [new \App\Panel\Content\PoleDto(false)], null, \App\Entity\Panel\DeviceStyle::Breaker),
            new ElementDto(ElementKind::Device, B::uuid(1), 0, 1, '', '', false, true, null, null, \App\Entity\Panel\DeviceStyle::Breaker),
            new ElementDto(ElementKind::Ats, B::uuid(1), 0, 2, '', '', false, null, null, null, null, null, 1),
            new ElementDto(ElementKind::Accessory, B::uuid(1), 0, 1, '', '', false, null, null, null, null, null, 1),
        ] as $element) {
            $content = $this->contentWithElement($element);

            $this->unrepresentable(fn() => $this->writeFixture('valid/minimal.json', $content));
        }
    }

    public function testEndpointWithoutItsKindFieldsIsUnrepresentableError(): void
    {
        $bad = [
            new EndpointDto(EndpointKind::Pole, elementId: B::uuid(1), poleIndex: 0),
            new EndpointDto(EndpointKind::Pole, poleIndex: 0, side: \App\Entity\Panel\TerminalSide::Input),
            new EndpointDto(EndpointKind::Pole, elementId: B::uuid(1), side: \App\Entity\Panel\TerminalSide::Input),
            new EndpointDto(EndpointKind::Terminal, terminalBlockId: B::uuid(1), terminalIndex: 0),
            new EndpointDto(EndpointKind::Terminal, terminalBlockId: B::uuid(1), contactSide: ContactSide::Left),
            new EndpointDto(EndpointKind::Terminal, terminalIndex: 0, contactSide: ContactSide::Left),
            new EndpointDto(EndpointKind::CableWire),
            new EndpointDto(EndpointKind::Busbar, busbarId: B::uuid(1)),
            new EndpointDto(EndpointKind::Busbar, feedIndex: 0),
        ];

        foreach ($bad as $endpoint) {
            $content = $this->contentWithWire($endpoint);

            $this->unrepresentable(fn() => $this->writeFixture('valid/minimal.json', $content));
        }
    }

    public function testAccessoryTypeIsRequiredButItsPhasesMayBeNullSuccess(): void
    {
        $socket = new ElementDto(ElementKind::Accessory, B::uuid(1), 0, 3, '', '', false, null, null, null, null, AccessoryType::Socket, null);

        $data = $this->decode($this->writeFixture('valid/minimal.json', $this->contentWithElement($socket)));

        self::assertNull($data->get('content.rails[0].elements[0].phases'));
        self::assertSame('socket', $data->get('content.rails[0].elements[0].accessoryType'));
    }

    // ---- helpers

    private function contentWith(float $voltage, float $frequency, float $crossSection, float $bend, float $spacing): PanelContent
    {
        $base = new PanelFileReader()->read(Fixtures::raw('valid/minimal.json'))->content;
        $cable = $base->inputCables[0];
        $wire = new WireDto(
            B::uuid(50),
            \App\Entity\Panel\WireColour::Brown,
            \App\Entity\Panel\WireCrossSection::Mm4,
            new EndpointDto(EndpointKind::CableWire, cableWireId: $cable->wires[0]->id),
            new EndpointDto(EndpointKind::CableWire, cableWireId: $cable->wires[1]->id),
            [new BendDto($bend, 1.0)],
        );
        $rail = new RailDto(B::uuid(60), $spacing, [], [], []);

        return new PanelContent(
            $base->railWidthModules,
            2,
            $base->inputCableSide,
            $base->outputCableSide,
            [new InputCableDto($cable->id, $cable->label, $voltage, $frequency, $crossSection, $cable->wires)],
            [],
            [],
            [],
            [$rail],
            [$wire],
        );
    }

    private function contentWithElement(ElementDto $element): PanelContent
    {
        $base = new PanelFileReader()->read(Fixtures::raw('valid/minimal.json'))->content;

        return new PanelContent($base->railWidthModules, 2, $base->inputCableSide, $base->outputCableSide, $base->inputCables, [], [], [], [new RailDto(B::uuid(60), 10.0, [$element], [], [])], []);
    }

    private function contentWithWire(EndpointDto $end): PanelContent
    {
        $base = new PanelFileReader()->read(Fixtures::raw('valid/minimal.json'))->content;
        $wire = new WireDto(B::uuid(50), \App\Entity\Panel\WireColour::Brown, \App\Entity\Panel\WireCrossSection::Mm4, new EndpointDto(EndpointKind::CableWire, cableWireId: $base->inputCables[0]->wires[0]->id), $end, []);

        return new PanelContent($base->railWidthModules, 2, $base->inputCableSide, $base->outputCableSide, $base->inputCables, [], [], [], [], [$wire]);
    }
}
