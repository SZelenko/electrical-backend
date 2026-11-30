<?php

declare(strict_types=1);

namespace App\Panel\Exchange;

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
use App\Panel\Content\BendDto;
use App\Panel\Content\BusbarDto;
use App\Panel\Content\CableWireDto;
use App\Panel\Content\ElementDto;
use App\Panel\Content\EndpointDto;
use App\Panel\Content\InputCableDto;
use App\Panel\Content\OutputCableDto;
use App\Panel\Content\PanelContent;
use App\Panel\Content\PoleDto;
use App\Panel\Content\RailDto;
use App\Panel\Content\TerminalBlockDto;
use App\Panel\Content\WireDto;
use App\Panel\PanelValidationException;
use App\Panel\Violation;

/**
 * Reads the panel exchange file (format version 1, the Java edition's `PanelCodec`) strictly: types,
 * required members, no unknown members, known enum values, integers only. Only the structure is
 * checked; domain rules are the job of PanelContentValidator. Integer-scaled numbers become the web
 * model's decimals (tenths of a mm / volt, hundredths of a Hz / mm²); the content gets PanelFile::LAYOUT_VERSION.
 * Stateless: the parser is created per call.
 * The mapping mirrors the Java test adapter `OnlineContentAdapter`, in reverse.
 */
final readonly class PanelFileReader
{
    /** @throws PanelValidationException */
    public function read(string $json): PanelFile
    {
        $root = new JsonCursor(new StrictJsonParser()->parse($json));
        $this->checkVersion($root);

        return $root->object(static function (JsonCursor $n): PanelFile {
            $n->field('formatVersion')->integer();
            $n->field('id')->string();
            $name = $n->field('name')->string();
            $n->field('createdAt')->timestamp();
            $n->field('updatedAt')->timestamp();
            if ($n->has('trashedAt')) {
                $n->field('trashedAt')->timestamp();
            }

            return new PanelFile($name, $n->field('content')->object(self::content(...)));
        });
    }

    private function checkVersion(JsonCursor $root): void
    {
        if (!$root->value() instanceof JsonObject) {
            throw $root->fail('import.invalid_type', 'The document must be a JSON object.', ['expected' => 'object']);
        }
        $version = $root->has('formatVersion') ? $root->field('formatVersion')->value() : null;
        $parameters = ['supported' => PanelFile::FORMAT_VERSION];
        if (($version instanceof JsonBigInteger && !$version->negative) || (\is_int($version) && $version > PanelFile::FORMAT_VERSION)) {
            throw new PanelValidationException([new Violation(
                'formatVersion',
                'import.newer_version',
                'The file was created by a newer version of the application.',
                $parameters,
            )]);
        }
        if (PanelFile::FORMAT_VERSION !== $version) {
            throw new PanelValidationException([new Violation(
                'formatVersion',
                'import.unsupported_version',
                'The file has a missing or unsupported formatVersion.',
                $parameters,
            )]);
        }
    }

    private static function content(JsonCursor $n): PanelContent
    {
        return new PanelContent(
            $n->field('railWidthModules')->integer(),
            PanelFile::LAYOUT_VERSION,
            $n->field('inputCableSide')->enum(CableSide::class),
            $n->field('outputCableSide')->enum(CableSide::class),
            $n->field('inputCables')->objects(self::inputCable(...)),
            $n->field('outputCables')->objects(self::outputCable(...)),
            $n->field('terminalRow')->objects(self::terminalBlock(...)),
            $n->field('bottomTerminalRow')->objects(self::terminalBlock(...)),
            $n->field('rails')->objects(self::rail(...)),
            $n->field('wires')->objects(self::wire(...)),
        );
    }

    private static function cableWire(JsonCursor $n): CableWireDto
    {
        return new CableWireDto($n->field('id')->string(), $n->field('colour')->enum(WireColour::class));
    }

    private static function inputCable(JsonCursor $n): InputCableDto
    {
        return new InputCableDto(
            $n->field('id')->string(),
            $n->field('label')->string(),
            $n->field('voltageTenths')->integer() / 10.0,
            $n->field('frequencyHundredths')->integer() / 100.0,
            $n->field('crossSectionHundredths')->integer() / 100.0,
            $n->field('wires')->objects(self::cableWire(...)),
        );
    }

    private static function outputCable(JsonCursor $n): OutputCableDto
    {
        return new OutputCableDto(
            $n->field('id')->string(),
            $n->field('label')->string(),
            $n->field('description')->string(),
            $n->field('load')->enum(OutputLoad::class),
            $n->field('wires')->objects(self::cableWire(...)),
        );
    }

    private static function nullableColour(JsonCursor $n): ?WireColour
    {
        return $n->isNull() ? null : $n->enum(WireColour::class);
    }

    private static function terminalBlock(JsonCursor $n): TerminalBlockDto
    {
        return new TerminalBlockDto(
            $n->field('id')->string(),
            $n->field('offsetModules')->integer(),
            $n->field('widthModules')->integer(),
            $n->field('terminalCount')->integer(),
            self::nullableColour($n->field('colour')),
            $n->field('label')->string(),
        );
    }

    private static function rail(JsonCursor $n): RailDto
    {
        return new RailDto(
            $n->field('id')->string(),
            $n->field('spacingTenths')->integer() / 10.0,
            $n->field('elements')->objects(self::element(...)),
            $n->field('terminalBlocks')->objects(self::terminalBlock(...)),
            $n->field('busbars')->objects(self::busbar(...)),
        );
    }

    private static function busbar(JsonCursor $n): BusbarDto
    {
        return new BusbarDto(
            $n->field('id')->string(),
            $n->field('type')->enum(BusbarType::class),
            self::nullableColour($n->field('colour')),
            $n->field('firstElementId')->string(),
            $n->field('count')->integer(),
        );
    }

    private static function element(JsonCursor $n): ElementDto
    {
        $kind = $n->field('kind')->enum(ElementKind::class);
        $id = $n->field('id')->string();
        $offset = $n->field('offsetModules')->integer();
        $width = $n->field('widthModules')->integer();
        $label = $n->field('label')->string();
        $marking = $n->field('marking')->string();
        $swapped = $n->field('sidesSwapped')->bool();

        return match ($kind) {
            ElementKind::Device => new ElementDto(
                $kind,
                $id,
                $offset,
                $width,
                $label,
                $marking,
                $swapped,
                on: $n->field('on')->bool(),
                poles: $n->field('poles')->objects(
                    static fn(JsonCursor $p): PoleDto => new PoleDto($p->field('transit')->bool()),
                ),
                state: null,
                style: $n->field('style')->enum(DeviceStyle::class),
            ),
            ElementKind::Ats => new ElementDto(
                $kind,
                $id,
                $offset,
                $width,
                $label,
                $marking,
                $swapped,
                on: null,
                poles: null,
                state: $n->field('state')->enum(AtsState::class),
                style: null,
                phases: $n->field('phases')->phases(),
            ),
            ElementKind::Accessory => self::accessory($n, $id, $offset, $width, $label, $marking, $swapped),
        };
    }

    private static function accessory(JsonCursor $n, string $id, int $offset, int $width, string $label, string $marking, bool $swapped): ElementDto
    {
        $type = $n->field('accessoryType')->enum(AccessoryType::class);
        $phases = $n->field('phases');

        return new ElementDto(
            ElementKind::Accessory,
            $id,
            $offset,
            $width,
            $label,
            $marking,
            $swapped,
            on: null,
            poles: null,
            state: null,
            style: null,
            accessoryType: $type,
            phases: $phases->isNull() ? null : $phases->phases(),
        );
    }

    private static function wire(JsonCursor $n): WireDto
    {
        return new WireDto(
            $n->field('id')->string(),
            $n->field('colour')->enum(WireColour::class),
            $n->field('crossSection')->enum(WireCrossSection::class),
            $n->field('start')->object(self::endpoint(...)),
            $n->field('end')->object(self::endpoint(...)),
            $n->field('bends')->objects(static fn(JsonCursor $b): BendDto => new BendDto(
                $b->field('x')->integer() / 10.0,
                $b->field('y')->integer() / 10.0,
            )),
        );
    }

    private static function endpoint(JsonCursor $n): EndpointDto
    {
        $kind = $n->field('kind')->enum(EndpointKind::class);

        return match ($kind) {
            EndpointKind::Pole => new EndpointDto(
                $kind,
                elementId: $n->field('elementId')->string(),
                poleIndex: $n->field('poleIndex')->integer(),
                side: $n->field('side')->enum(TerminalSide::class),
            ),
            EndpointKind::Terminal => new EndpointDto(
                $kind,
                terminalBlockId: $n->field('terminalBlockId')->string(),
                terminalIndex: $n->field('terminalIndex')->integer(),
                contactSide: $n->field('contactSide')->enum(ContactSide::class),
            ),
            EndpointKind::CableWire => new EndpointDto($kind, cableWireId: $n->field('cableWireId')->string()),
            EndpointKind::Busbar => new EndpointDto(
                $kind,
                busbarId: $n->field('busbarId')->string(),
                feedIndex: $n->field('feedIndex')->integer(),
            ),
        };
    }
}
