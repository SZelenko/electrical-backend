<?php

declare(strict_types=1);

namespace App\Panel\Exchange;

use App\Entity\Panel\ElementKind;
use App\Entity\Panel\EndpointKind;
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
use App\Panel\Decimal;
use App\Panel\PanelValidationException;
use App\Panel\Violation;

/**
 * Writes the panel exchange file (format version 1, the Java edition's `PanelCodec`): same members and
 * member order as its `PanelWriter`, integers only (decimals are scaled to tenths / hundredths), each
 * element and endpoint carries only the members of its own kind, `layoutVersion` is dropped and a
 * trashed panel is written as active (no `trashedAt`).
 *
 * Every state that passed PanelContentValidator is representable; a number that is not an exact
 * multiple of its scale (not reachable for validated content) is refused with `export.unrepresentable`.
 */
final readonly class PanelFileWriter
{
    private const int INT_MIN = -2147483648;
    private const int INT_MAX = 2147483647;

    /** @throws PanelValidationException */
    public function write(
        string $id,
        string $name,
        \DateTimeImmutable $createdAt,
        \DateTimeImmutable $updatedAt,
        PanelContent $content,
    ): string {
        $utc = new \DateTimeZone('UTC');
        $document = [
            'formatVersion' => PanelFile::FORMAT_VERSION,
            'id' => $id,
            'name' => $name,
            'createdAt' => $createdAt->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
            'updatedAt' => $updatedAt->setTimezone($utc)->format('Y-m-d\TH:i:s\Z'),
            'content' => [
                'railWidthModules' => $content->railWidthModules,
                'inputCableSide' => $content->inputCableSide->value,
                'outputCableSide' => $content->outputCableSide->value,
                'inputCables' => array_map($this->inputCable(...), $content->inputCables),
                'outputCables' => array_map($this->outputCable(...), $content->outputCables),
                'terminalRow' => array_map($this->terminalBlock(...), $content->terminalRow),
                'bottomTerminalRow' => array_map($this->terminalBlock(...), $content->bottomTerminalRow),
                'rails' => array_map($this->rail(...), $content->rails),
                'wires' => array_map($this->wire(...), $content->wires),
            ],
        ];

        return json_encode(
            $document,
            \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR,
        ) . "\n";
    }

    /** @return array<string, mixed> */
    private function inputCable(InputCableDto $c): array
    {
        return [
            'id' => $c->id,
            'label' => $c->label,
            'voltageTenths' => self::scaled($c->voltage, 1),
            'frequencyHundredths' => self::scaled($c->frequency, 2),
            'crossSectionHundredths' => self::scaled($c->crossSection, 2),
            'wires' => array_map($this->cableWire(...), $c->wires),
        ];
    }

    /** @return array<string, mixed> */
    private function outputCable(OutputCableDto $c): array
    {
        return [
            'id' => $c->id,
            'label' => $c->label,
            'description' => $c->description,
            'load' => $c->load->value,
            'wires' => array_map($this->cableWire(...), $c->wires),
        ];
    }

    /** @return array<string, mixed> */
    private function cableWire(CableWireDto $w): array
    {
        return ['id' => $w->id, 'colour' => $w->colour->value];
    }

    /** @return array<string, mixed> */
    private function terminalBlock(TerminalBlockDto $b): array
    {
        return [
            'id' => $b->id,
            'offsetModules' => $b->offsetModules,
            'widthModules' => $b->widthModules,
            'terminalCount' => $b->terminalCount,
            'colour' => $b->colour?->value,
            'label' => $b->label,
        ];
    }

    /** @return array<string, mixed> */
    private function rail(RailDto $r): array
    {
        return [
            'id' => $r->id,
            'spacingTenths' => self::scaled($r->spacingMm, 1),
            'elements' => array_map($this->element(...), $r->elements),
            'terminalBlocks' => array_map($this->terminalBlock(...), $r->terminalBlocks),
            'busbars' => array_map($this->busbar(...), $r->busbars),
        ];
    }

    /** @return array<string, mixed> */
    private function busbar(BusbarDto $b): array
    {
        return [
            'id' => $b->id,
            'type' => $b->type->value,
            'colour' => $b->colour?->value,
            'firstElementId' => $b->firstElementId,
            'count' => $b->count,
        ];
    }

    /** @return array<string, mixed> */
    private function element(ElementDto $e): array
    {
        $common = [
            'kind' => $e->kind->value,
            'id' => $e->id,
            'offsetModules' => $e->offsetModules,
            'widthModules' => $e->widthModules,
            'label' => $e->label,
            'marking' => $e->marking,
            'sidesSwapped' => $e->sidesSwapped,
        ];

        return $common + match ($e->kind) {
            ElementKind::Device => [
                'style' => ($e->style ?? throw self::unrepresentable('A device without a style.'))->value,
                'on' => $e->on ?? throw self::unrepresentable('A device without an on/off state.'),
                'poles' => array_map(
                    static fn(PoleDto $pole): array => ['transit' => $pole->transit],
                    $e->poles ?? throw self::unrepresentable('A device without poles.'),
                ),
            ],
            ElementKind::Ats => [
                'state' => ($e->state ?? throw self::unrepresentable('An ATS without a state.'))->value,
                'phases' => $e->phases ?? 1,
            ],
            ElementKind::Accessory => [
                'accessoryType' => ($e->accessoryType ?? throw self::unrepresentable('An accessory without a type.'))->value,
                'phases' => $e->phases,
            ],
        };
    }

    /** @return array<string, mixed> */
    private function wire(WireDto $w): array
    {
        return [
            'id' => $w->id,
            'colour' => $w->colour->value,
            'crossSection' => $w->crossSection->value,
            'start' => $this->endpoint($w->start),
            'end' => $this->endpoint($w->end),
            'bends' => array_map(
                static fn(BendDto $bend): array => ['x' => self::scaled($bend->x, 1), 'y' => self::scaled($bend->y, 1)],
                $w->bends,
            ),
        ];
    }

    /** @return array<string, mixed> */
    private function endpoint(EndpointDto $e): array
    {
        return match ($e->kind) {
            EndpointKind::Pole => [
                'kind' => 'pole',
                'elementId' => $e->elementId ?? throw self::unrepresentable('A pole endpoint without an element id.'),
                'poleIndex' => $e->poleIndex ?? throw self::unrepresentable('A pole endpoint without a pole index.'),
                'side' => ($e->side ?? throw self::unrepresentable('A pole endpoint without a side.'))->value,
            ],
            EndpointKind::Terminal => [
                'kind' => 'terminal',
                'terminalBlockId' => $e->terminalBlockId ?? throw self::unrepresentable('A terminal endpoint without a block id.'),
                'terminalIndex' => $e->terminalIndex ?? throw self::unrepresentable('A terminal endpoint without a terminal index.'),
                'contactSide' => ($e->contactSide ?? throw self::unrepresentable('A terminal endpoint without a contact side.'))->value,
            ],
            EndpointKind::CableWire => [
                'kind' => 'cableWire',
                'cableWireId' => $e->cableWireId ?? throw self::unrepresentable('A cable-wire endpoint without a cable wire id.'),
            ],
            EndpointKind::Busbar => [
                'kind' => 'busbar',
                'busbarId' => $e->busbarId ?? throw self::unrepresentable('A busbar endpoint without a busbar id.'),
                'feedIndex' => $e->feedIndex ?? throw self::unrepresentable('A busbar endpoint without a feed index.'),
            ],
        };
    }

    /** A decimal with at most `$scale` places as an integer in units of 10^-scale. */
    private static function scaled(float $value, int $scale): int
    {
        $exact = is_finite($value) ? Decimal::exact($value, $scale) : null;
        $scaled = null === $exact ? null : round($exact * 10 ** $scale);
        if (null === $scaled || $scaled < self::INT_MIN || $scaled > self::INT_MAX) {
            throw self::unrepresentable(\sprintf('The number %s has more than %d decimals or is out of the 32-bit range.', $value, $scale));
        }

        return (int) $scaled;
    }

    private static function unrepresentable(string $message): PanelValidationException
    {
        return new PanelValidationException([new Violation('', 'export.unrepresentable', $message)]);
    }
}
