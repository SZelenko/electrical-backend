<?php

declare(strict_types=1);

namespace App\Panel;

use App\Entity\Panel\Busbar;
use App\Entity\Panel\Cable;
use App\Entity\Panel\CableKind;
use App\Entity\Panel\CableWire;
use App\Entity\Panel\DinRail;
use App\Entity\Panel\Element;
use App\Entity\Panel\ElementPole;
use App\Entity\Panel\ElementKind;
use App\Entity\Panel\EndpointKind;
use App\Entity\Panel\Panel;
use App\Entity\Panel\PanelWire;
use App\Entity\Panel\TerminalBlock;
use App\Entity\Panel\TerminalRow;
use App\Entity\Panel\WireEndpoint;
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
use Symfony\Component\Uid\Uuid;

/**
 * Maps between the content DTOs and the child entities. `build()` expects a payload that passed
 * PanelContentValidator (so every endpoint resolves inside the payload); positions come from the
 * array order. `toContent()` produces the canonical order: cables, rails, wires and bends by
 * position, elements and rail terminal blocks by offset, terminal-row blocks by offset.
 */
final readonly class PanelContentMapper
{
    public function build(Panel $panel, PanelContent $content): PanelTree
    {
        $cables = [];
        $cableWires = [];

        foreach (self::values($content->inputCables) as $i => $dto) {
            $cable = Cable::input(Uuid::fromString($dto->id), $panel, $i, $dto->label, $dto->voltage, $dto->frequency, $dto->crossSection);
            $cables[] = $cable;
            foreach (self::values($dto->wires) as $j => $wireDto) {
                $wire = new CableWire(Uuid::fromString($wireDto->id), $cable, $j, $wireDto->colour);
                $cableWires[] = $wire;
            }
        }
        foreach (self::values($content->outputCables) as $i => $dto) {
            $cable = Cable::output(
                Uuid::fromString($dto->id),
                $panel,
                $i,
                $dto->label,
                $dto->description,
                $dto->load,
            );
            $cables[] = $cable;
            foreach (self::values($dto->wires) as $j => $wireDto) {
                $wire = new CableWire(Uuid::fromString($wireDto->id), $cable, $j, $wireDto->colour);
                $cableWires[] = $wire;
            }
        }

        $rails = [];
        $elements = [];
        $poles = [];
        $blocks = [];
        /** @var array<string, Element> $elementById */
        $elementById = [];
        $busbars = [];

        foreach ([[TerminalRow::Top, $content->terminalRow], [TerminalRow::Bottom, $content->bottomTerminalRow]] as [$row, $rowDtos]) {
            foreach (self::values($rowDtos) as $dto) {
                $block = TerminalBlock::inRow(
                    Uuid::fromString($dto->id),
                    $panel,
                    $row,
                    $dto->offsetModules,
                    $dto->widthModules,
                    $dto->terminalCount,
                    $dto->colour,
                    $dto->label,
                );
                $blocks[] = $block;
            }
        }

        foreach (self::values($content->rails) as $i => $railDto) {
            $rail = new DinRail(Uuid::fromString($railDto->id), $panel, $i, $railDto->spacingMm);
            $rails[] = $rail;
            foreach (self::values($railDto->elements) as $dto) {
                $element = match ($dto->kind) {
                    ElementKind::Ats => Element::ats(
                        Uuid::fromString($dto->id),
                        $rail,
                        $dto->offsetModules,
                        $dto->widthModules,
                        $dto->label,
                        $dto->marking,
                        $dto->state ?? throw new \LogicException('An ATS without a state passed validation.'),
                        $dto->phases ?? 1,
                        $dto->sidesSwapped,
                    ),
                    ElementKind::Device => Element::device(
                        Uuid::fromString($dto->id),
                        $rail,
                        $dto->offsetModules,
                        $dto->widthModules,
                        $dto->label,
                        $dto->marking,
                        $dto->style ?? throw new \LogicException('A device without a style passed validation.'),
                        $dto->on ?? throw new \LogicException('A device without an on flag passed validation.'),
                        $dto->sidesSwapped,
                    ),
                    ElementKind::Accessory => Element::accessory(
                        Uuid::fromString($dto->id),
                        $rail,
                        $dto->offsetModules,
                        $dto->widthModules,
                        $dto->label,
                        $dto->marking,
                        $dto->accessoryType ?? throw new \LogicException('An accessory without a type passed validation.'),
                        $dto->phases,
                        $dto->sidesSwapped,
                    ),
                };
                $elements[] = $elementById[$dto->id] = $element;
                foreach (self::values($dto->poles ?? []) as $index => $poleDto) {
                    $poles[] = new ElementPole($element, $index, $poleDto->transit);
                }
            }
            foreach (self::values($railDto->terminalBlocks) as $dto) {
                $block = TerminalBlock::onRail(
                    Uuid::fromString($dto->id),
                    $rail,
                    $dto->offsetModules,
                    $dto->widthModules,
                    $dto->terminalCount,
                    $dto->colour,
                    $dto->label,
                );
                $blocks[] = $block;
            }
            foreach (self::values($railDto->busbars) as $dto) {
                $busbars[] = new Busbar(
                    Uuid::fromString($dto->id),
                    $elementById[$dto->firstElementId],
                    $dto->type,
                    $dto->colour,
                    $dto->count,
                );
            }
        }

        $wires = [];
        foreach (self::values($content->wires) as $i => $dto) {
            $wire = new PanelWire(
                Uuid::fromString($dto->id),
                $panel,
                $i,
                $dto->colour,
                $dto->crossSection,
                $this->toWireEndpoint($dto->start),
                $this->toWireEndpoint($dto->end),
                array_map(
                    static fn(BendDto $bend): array => ['x' => $bend->x, 'y' => $bend->y],
                    self::values($dto->bends),
                ),
            );
            $wires[] = $wire;
        }

        return new PanelTree($cables, $cableWires, $rails, $elements, $poles, $blocks, $busbars, $wires);
    }

    public function toContent(PanelTree $tree, Panel $panel): PanelContent
    {
        /** @var array<string, list<CableWireDto>> $wiresByCable */
        $wiresByCable = [];
        $cableWires = $tree->cableWires;
        usort($cableWires, static fn(CableWire $a, CableWire $b): int => $a->position <=> $b->position);
        foreach ($cableWires as $wire) {
            $wiresByCable[$wire->cable->id->toRfc4122()][] = new CableWireDto($wire->id->toRfc4122(), $wire->colour);
        }

        $cables = $tree->cables;
        usort($cables, static fn(Cable $a, Cable $b): int => $a->position <=> $b->position);
        $inputCables = [];
        $outputCables = [];
        foreach ($cables as $cable) {
            $id = $cable->id->toRfc4122();
            $wires = $wiresByCable[$id] ?? [];
            if (CableKind::Input === $cable->kind) {
                $inputCables[] = new InputCableDto(
                    $id,
                    $cable->label,
                    (float) $cable->voltageV,
                    (float) $cable->frequencyHz,
                    (float) $cable->crossSectionMm2,
                    $wires,
                );
            } else {
                $outputCables[] = new OutputCableDto(
                    $id,
                    $cable->label,
                    (string) $cable->description,
                    $cable->load ?? throw new \LogicException('Output cable without load.'),
                    $wires,
                );
            }
        }

        /** @var array<string, list<PoleDto>> $polesByElement */
        $polesByElement = [];
        $poles = $tree->poles;
        usort($poles, static fn(ElementPole $a, ElementPole $b): int => $a->poleIndex <=> $b->poleIndex);
        foreach ($poles as $pole) {
            $polesByElement[$pole->element->id->toRfc4122()][] = new PoleDto($pole->isTransit);
        }

        /** @var array<string, list<array{int, ElementDto|TerminalBlockDto}>> $itemsByRail */
        $itemsByRail = [];
        foreach ($tree->elements as $element) {
            $id = $element->id->toRfc4122();
            $isDevice = ElementKind::Device === $element->kind;
            $itemsByRail[$element->rail->id->toRfc4122()][] = [$element->offsetModules, new ElementDto(
                $element->kind,
                $id,
                $element->offsetModules,
                $element->widthModules,
                $element->label,
                $element->marking,
                $element->sidesSwapped,
                $isDevice ? $element->isOn : null,
                $isDevice ? ($polesByElement[$id] ?? []) : null,
                $element->atsState,
                $element->style,
                $element->accessoryType,
                $element->phases,
            )];
        }
        /** @var array{top: list<array{int, TerminalBlockDto}>, bottom: list<array{int, TerminalBlockDto}>} $rowBlocks */
        $rowBlocks = ['top' => [], 'bottom' => []];
        foreach ($tree->terminalBlocks as $block) {
            $dto = new TerminalBlockDto(
                $block->id->toRfc4122(),
                $block->offsetModules,
                $block->widthModules,
                $block->terminalCount,
                $block->colour,
                $block->label,
            );
            if (null === $block->rail) {
                $rowBlocks[($block->row ?? throw new \LogicException('A railless terminal block must have a row.'))->value][] = [$block->offsetModules, $dto];
            } else {
                $itemsByRail[$block->rail->id->toRfc4122()][] = [$block->offsetModules, $dto];
            }
        }
        $terminalRow = self::sortedRow($rowBlocks['top']);
        $bottomTerminalRow = self::sortedRow($rowBlocks['bottom']);

        /** @var array<string, list<array{int, BusbarDto}>> $busbarsByRail */
        $busbarsByRail = [];
        foreach ($tree->busbars as $busbar) {
            $busbarsByRail[$busbar->firstElement->rail->id->toRfc4122()][] = [
                $busbar->firstElement->offsetModules,
                new BusbarDto($busbar->id->toRfc4122(), $busbar->type, $busbar->colour, $busbar->firstElement->id->toRfc4122(), $busbar->deviceCount),
            ];
        }

        $rails = $tree->rails;
        usort($rails, static fn(DinRail $a, DinRail $b): int => $a->position <=> $b->position);
        $railDtos = [];
        foreach ($rails as $rail) {
            $id = $rail->id->toRfc4122();
            $items = $itemsByRail[$id] ?? [];
            usort($items, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
            $railElements = [];
            $railBlocks = [];
            foreach ($items as [, $item]) {
                if ($item instanceof ElementDto) {
                    $railElements[] = $item;
                } else {
                    $railBlocks[] = $item;
                }
            }
            $railBusbars = $busbarsByRail[$id] ?? [];
            usort($railBusbars, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
            $railDtos[] = new RailDto(
                $id,
                (float) $rail->spacingMm,
                $railElements,
                $railBlocks,
                array_map(static fn(array $item): BusbarDto => $item[1], $railBusbars),
            );
        }

        $wires = $tree->wires;
        usort($wires, static fn(PanelWire $a, PanelWire $b): int => $a->position <=> $b->position);
        $wireDtos = [];
        foreach ($wires as $wire) {
            $id = $wire->id->toRfc4122();
            $wireDtos[] = new WireDto(
                $id,
                $wire->colour(),
                $wire->crossSection(),
                $this->toEndpointDto($wire->start()),
                $this->toEndpointDto($wire->end()),
                array_map(
                    static fn(array $bend): BendDto => new BendDto($bend['x'], $bend['y']),
                    $wire->bends(),
                ),
            );
        }

        return new PanelContent(
            $panel->railWidthModules,
            $panel->layoutVersion,
            $panel->inputCableSide,
            $panel->outputCableSide,
            $inputCables,
            $outputCables,
            $terminalRow,
            $bottomTerminalRow,
            $railDtos,
            $wireDtos,
        );
    }

    private function toWireEndpoint(EndpointDto $dto): WireEndpoint
    {
        return match ($dto->kind) {
            EndpointKind::Pole => WireEndpoint::pole(
                $dto->elementId ?? throw new \LogicException('A pole endpoint without an element passed validation.'),
                $dto->poleIndex ?? throw new \LogicException('A pole endpoint without a pole index passed validation.'),
                $dto->side ?? throw new \LogicException('A pole endpoint without a side passed validation.'),
            ),
            EndpointKind::Terminal => WireEndpoint::terminal(
                $dto->terminalBlockId ?? throw new \LogicException('A terminal endpoint without a block passed validation.'),
                $dto->terminalIndex ?? throw new \LogicException('A terminal endpoint without an index passed validation.'),
                $dto->contactSide ?? throw new \LogicException('A terminal endpoint without a contact side passed validation.'),
            ),
            EndpointKind::CableWire => WireEndpoint::cableWire(
                $dto->cableWireId ?? throw new \LogicException('A cable-wire endpoint without an id passed validation.'),
            ),
            EndpointKind::Busbar => WireEndpoint::busbar(
                $dto->busbarId ?? throw new \LogicException('A busbar endpoint without an id passed validation.'),
                $dto->feedIndex ?? throw new \LogicException('A busbar endpoint without a feed index passed validation.'),
            ),
        };
    }

    private function toEndpointDto(WireEndpoint $endpoint): EndpointDto
    {
        return new EndpointDto(
            $endpoint->kind,
            elementId: $endpoint->elementId,
            poleIndex: $endpoint->poleIndex,
            side: $endpoint->side,
            terminalBlockId: $endpoint->terminalBlockId,
            terminalIndex: $endpoint->terminalIndex,
            cableWireId: $endpoint->cableWireId,
            contactSide: $endpoint->contactSide,
            busbarId: $endpoint->busbarId,
            feedIndex: $endpoint->feedIndex,
        );
    }

    /**
     * The serializer keeps JSON object keys of list properties (the validator rejects such payloads;
     * this is the second line of defence so positions are always contiguous).
     *
     * @template T
     *
     * @param array<array-key, T> $items
     *
     * @return list<T>
     */
    private static function values(array $items): array
    {
        return array_values($items);
    }

    /**
     * @param list<array{int, TerminalBlockDto}> $items offset and block
     *
     * @return list<TerminalBlockDto> the blocks sorted by offset
     */
    private static function sortedRow(array $items): array
    {
        usort($items, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        return array_map(static fn(array $item): TerminalBlockDto => $item[1], $items);
    }
}
