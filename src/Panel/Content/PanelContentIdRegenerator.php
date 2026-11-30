<?php

declare(strict_types=1);

namespace App\Panel\Content;

use Symfony\Component\Uid\Uuid;

/**
 * Gives every item of a (validated) content tree a fresh UUID and rewrites every reference (wire
 * endpoints, busbar anchors) consistently. Content ids are global primary keys, so an imported file
 * can never keep its own ids (importing the same file twice, or a file exported from this server).
 */
final readonly class PanelContentIdRegenerator
{
    public function regenerate(PanelContent $content): PanelContent
    {
        $map = $this->collect($content);

        return new PanelContent(
            $content->railWidthModules,
            $content->layoutVersion,
            $content->inputCableSide,
            $content->outputCableSide,
            array_map(fn(InputCableDto $c): InputCableDto => new InputCableDto(
                $map->id($c->id),
                $c->label,
                $c->voltage,
                $c->frequency,
                $c->crossSection,
                $this->cableWires($map, $c->wires),
            ), $content->inputCables),
            array_map(fn(OutputCableDto $c): OutputCableDto => new OutputCableDto(
                $map->id($c->id),
                $c->label,
                $c->description,
                $c->load,
                $this->cableWires($map, $c->wires),
            ), $content->outputCables),
            $this->blocks($map, $content->terminalRow),
            $this->blocks($map, $content->bottomTerminalRow),
            array_map(fn(RailDto $r): RailDto => new RailDto(
                $map->id($r->id),
                $r->spacingMm,
                array_map(fn(ElementDto $e): ElementDto => new ElementDto(
                    $e->kind,
                    $map->id($e->id),
                    $e->offsetModules,
                    $e->widthModules,
                    $e->label,
                    $e->marking,
                    $e->sidesSwapped,
                    $e->on,
                    $e->poles,
                    $e->state,
                    $e->style,
                    $e->accessoryType,
                    $e->phases,
                ), $r->elements),
                $this->blocks($map, $r->terminalBlocks),
                array_map(fn(BusbarDto $b): BusbarDto => new BusbarDto(
                    $map->id($b->id),
                    $b->type,
                    $b->colour,
                    $map->id($b->firstElementId),
                    $b->count,
                ), $r->busbars),
            ), $content->rails),
            array_map(fn(WireDto $w): WireDto => new WireDto(
                $map->id($w->id),
                $w->colour,
                $w->crossSection,
                $this->endpoint($map, $w->start),
                $this->endpoint($map, $w->end),
                $w->bends,
            ), $content->wires),
        );
    }

    private function collect(PanelContent $content): IdMap
    {
        $map = new IdMap();
        foreach ([...$content->inputCables, ...$content->outputCables] as $cable) {
            $map->claim($cable->id);
            foreach ($cable->wires as $wire) {
                $map->claim($wire->id);
            }
        }
        foreach ([...$content->terminalRow, ...$content->bottomTerminalRow] as $block) {
            $map->claim($block->id);
        }
        foreach ($content->rails as $rail) {
            $map->claim($rail->id);
            foreach ($rail->elements as $element) {
                $map->claim($element->id);
            }
            foreach ($rail->terminalBlocks as $block) {
                $map->claim($block->id);
            }
            foreach ($rail->busbars as $busbar) {
                $map->claim($busbar->id);
            }
        }
        foreach ($content->wires as $wire) {
            $map->claim($wire->id);
        }

        return $map;
    }

    /**
     * @param list<CableWireDto> $wires
     *
     * @return list<CableWireDto>
     */
    private function cableWires(IdMap $map, array $wires): array
    {
        return array_map(fn(CableWireDto $w): CableWireDto => new CableWireDto($map->id($w->id), $w->colour), $wires);
    }

    /**
     * @param list<TerminalBlockDto> $blocks
     *
     * @return list<TerminalBlockDto>
     */
    private function blocks(IdMap $map, array $blocks): array
    {
        return array_map(fn(TerminalBlockDto $b): TerminalBlockDto => new TerminalBlockDto(
            $map->id($b->id),
            $b->offsetModules,
            $b->widthModules,
            $b->terminalCount,
            $b->colour,
            $b->label,
        ), $blocks);
    }

    private function endpoint(IdMap $map, EndpointDto $e): EndpointDto
    {
        return new EndpointDto(
            $e->kind,
            $map->idOrNull($e->elementId),
            $e->poleIndex,
            $e->side,
            $map->idOrNull($e->terminalBlockId),
            $e->terminalIndex,
            $map->idOrNull($e->cableWireId),
            $e->contactSide,
            $map->idOrNull($e->busbarId),
            $e->feedIndex,
        );
    }
}
