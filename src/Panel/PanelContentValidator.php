<?php

declare(strict_types=1);

namespace App\Panel;

use App\Entity\Panel\Cable;
use App\Entity\Panel\ContactSide;
use App\Entity\Panel\DinRail;
use App\Entity\Panel\ElementKind;
use App\Entity\Panel\EndpointKind;
use App\Entity\Panel\Panel;
use App\Entity\Panel\PanelWire;
use App\Entity\Panel\TerminalSide;
use App\Panel\Content\BusbarDto;
use App\Panel\Content\CableWireDto;
use App\Panel\Content\ElementDto;
use App\Panel\Content\EndpointDto;
use App\Panel\Content\PanelContent;
use App\Panel\Content\RailDto;
use App\Panel\Content\TerminalBlockDto;
use App\Panel\Content\WireDto;

/**
 * Technical caps (R4, not domain limits): input cables, output cables, panel wires, bends per wire
 * and bends per panel (MAX_TOTAL_BENDS); each exceeded cap is a 422.
 *
 * Application-level validation of a whole panel content tree (everything the database cannot
 * check across rows). Shape and types are already guaranteed by deserialisation. Wire endpoints are
 * resolved only against ids declared in the same payload. Violations mirror the payload paths
 * (`content.rails[2].elements[0].widthModules`) and carry the offending item id where there is one.
 */
final readonly class PanelContentValidator
{
    public const int MAX_INPUT_CABLES = 20;
    public const int MAX_OUTPUT_CABLES = 100;
    public const int MAX_RAILS = 8;
    public const int MAX_WIRES = 5000;
    public const int MAX_BENDS_PER_WIRE = PanelWire::MAX_BENDS;
    public const int MAX_TOTAL_BENDS = 20000;
    public const int MAX_CABLE_WIRES = 4;
    public const int MAX_POLES_PER_MODULE = 4;
    public const int MAX_ROW_BLOCKS = 60;
    public const int MAX_BUSBARS_PER_RAIL = 30;
    public const int MIN_BUSBAR_COUNT = 2;
    public const int MAX_BUSBAR_COUNT = 60;
    public const int MAX_ROW_BLOCK_TERMINALS = 60;
    public const int MAX_RAIL_BLOCK_TERMINALS = 12;
    public const int ATS_MIN_WIDTH = 2;
    public const int MAX_LABEL_LENGTH = 16;
    public const int MAX_MARKING_LENGTH = 6;
    public const int MAX_DESCRIPTION_LENGTH = 255;

    /** @throws PanelValidationException */
    public function validate(PanelContent $content): void
    {
        $run = new ValidationRun();

        /** @var array<string, true> $cableWires */
        $cableWires = [];
        /** @var array<string, ElementTerminals> $terminals element id => its terminals */
        $terminals = [];
        /** @var array<string, array{int, bool}> $blocks block id => [terminal count, in the terminal row] */
        $blocks = [];

        /** @var array<string, non-empty-list<int>> $busbars busbar id => feed role indexes */
        $busbars = [];

        $railWidthOk = $run->intRange(
            $content->railWidthModules,
            Panel::MIN_RAIL_WIDTH_MODULES,
            Panel::MAX_RAIL_WIDTH_MODULES,
            'content.railWidthModules',
        );
        $railWidth = $railWidthOk ? $content->railWidthModules : null;

        $run->intRange(
            $content->layoutVersion,
            Panel::LAYOUT_VERSION_LEGACY,
            Panel::LAYOUT_VERSION_CURRENT,
            'content.layoutVersion',
        );

        $this->validateCables($run, $content, $cableWires);
        $this->validateTerminalRow($run, $content->terminalRow, 'terminalRow', 'top', $blocks, $railWidth);
        $this->validateTerminalRow($run, $content->bottomTerminalRow, 'bottomTerminalRow', 'bottom', $blocks, $railWidth);
        $this->validateRails($run, $content, $terminals, $blocks, $busbars, $railWidth);
        $this->validateWires($run, $content, $cableWires, $terminals, $blocks, $busbars);

        $violations = $run->violations();
        if (null !== $violations) {
            throw new PanelValidationException($violations);
        }
    }

    /**
     * @param array<string, true> $cableWires
     */
    private function validateCables(ValidationRun $run, PanelContent $content, array &$cableWires): void
    {
        $inputCables = $this->listOrViolation($run, $content->inputCables, 'content.inputCables');
        $outputCables = $this->listOrViolation($run, $content->outputCables, 'content.outputCables');

        $inputs = \count($inputCables);
        if (self::isList($content->inputCables)) {
            if ($inputs < 1) {
                $run->add('content.inputCables', 'input_cables.required', 'At least one input cable is required.');
            } elseif ($inputs > self::MAX_INPUT_CABLES) {
                $run->add('content.inputCables', 'input_cables.too_many', \sprintf('At most %d input cables are allowed.', self::MAX_INPUT_CABLES), ['max' => self::MAX_INPUT_CABLES]);
            }
        }

        foreach ($inputCables as $i => $cable) {
            $path = "content.inputCables[$i]";
            $run->claimId($cable->id, "$path.id");
            $run->maxLength($cable->label, self::MAX_LABEL_LENGTH, "$path.label", $cable->id);
            $run->decimalRange($cable->voltage, 0.0, true, Cable::INPUT_LABEL_MAX_VOLTAGE, Cable::INPUT_LABEL_SCALE_VOLTAGE, "$path.voltage", $cable->id);
            $run->decimalRange($cable->frequency, 0.0, false, Cable::INPUT_LABEL_MAX_FREQUENCY, Cable::INPUT_LABEL_SCALE_FREQUENCY, "$path.frequency", $cable->id);
            $run->decimalRange($cable->crossSection, 0.0, true, Cable::INPUT_LABEL_MAX_CROSS_SECTION, Cable::INPUT_LABEL_SCALE_CROSS_SECTION, "$path.crossSection", $cable->id);
            $this->validateCableWires($run, $cable->wires, $path, $cableWires);
        }

        if (\count($outputCables) > self::MAX_OUTPUT_CABLES) {
            $run->add('content.outputCables', 'output_cables.too_many', \sprintf('At most %d output cables are allowed.', self::MAX_OUTPUT_CABLES), ['max' => self::MAX_OUTPUT_CABLES]);
        }

        foreach ($outputCables as $i => $cable) {
            $path = "content.outputCables[$i]";
            $run->claimId($cable->id, "$path.id");
            $run->maxLength($cable->label, self::MAX_LABEL_LENGTH, "$path.label", $cable->id);
            $run->maxLength($cable->description, self::MAX_DESCRIPTION_LENGTH, "$path.description", $cable->id);
            $this->validateCableWires($run, $cable->wires, $path, $cableWires);
        }
    }

    /**
     * @param list<CableWireDto>   $wires
     * @param array<string, true>  $cableWires
     */
    private function validateCableWires(ValidationRun $run, array $wires, string $path, array &$cableWires): void
    {
        if (!self::isList($wires)) {
            $run->add("$path.wires", 'value.not_a_list', 'Must be a JSON array (list), not an object.');

            return;
        }
        $count = \count($wires);
        if ($count < 1 || $count > self::MAX_CABLE_WIRES) {
            $run->add("$path.wires", 'cable.wire_count', \sprintf('A cable has 1 to %d wires.', self::MAX_CABLE_WIRES), ['min' => 1, 'max' => self::MAX_CABLE_WIRES]);
        }
        foreach ($wires as $j => $wire) {
            $run->claimId($wire->id, "$path.wires[$j].id");
            $cableWires[$wire->id] = true;
        }
    }

    /**
     * @param list<TerminalBlockDto>          $blocksDto   the row's blocks as received (may not be a real list)
     * @param string                          $property    content property holding the row
     * @param string                          $rowName     "top" or "bottom", used in messages
     * @param array<string, array{int, bool}> $blocks
     * @param int|null                        $rowCapacity rail width, null when it is invalid
     */
    private function validateTerminalRow(
        ValidationRun $run,
        array $blocksDto,
        string $property,
        string $rowName,
        array &$blocks,
        ?int $rowCapacity,
    ): void {
        $row = $this->listOrViolation($run, $blocksDto, "content.$property");
        if (\count($row) > self::MAX_ROW_BLOCKS) {
            $run->add("content.$property", 'row.too_many_blocks', \sprintf('At most %d terminal blocks are allowed in the %s terminal row.', self::MAX_ROW_BLOCKS, $rowName), ['max' => self::MAX_ROW_BLOCKS, 'row' => $rowName]);
        }

        /** @var list<array{int, int, string, string}> $spans */
        $spans = [];
        foreach ($row as $i => $block) {
            $path = "content.{$property}[$i]";
            $run->claimId($block->id, "$path.id");
            $run->maxLength($block->label, self::MAX_LABEL_LENGTH, "$path.label", $block->id);
            $countOk = $run->intRange(
                $block->terminalCount,
                1,
                self::MAX_ROW_BLOCK_TERMINALS,
                "$path.terminalCount",
                $block->id,
            );
            if ($countOk && $block->widthModules >= 1 && $block->widthModules !== intdiv($block->terminalCount + 1, 2)) {
                $run->add(
                    "$path.widthModules",
                    'row.block_width_mismatch',
                    \sprintf('Must be %d (half of the terminal count, rounded up).', intdiv($block->terminalCount + 1, 2)),
                    ['expected' => intdiv($block->terminalCount + 1, 2)],
                    $block->id,
                );
            }
            $blocks[$block->id] = [$block->terminalCount, true];
            $this->collectSpan(
                $run,
                $spans,
                $rowCapacity,
                $block->id,
                $block->offsetModules,
                $block->widthModules,
                $path,
                'row.does_not_fit',
                \sprintf('Does not fit within the %s terminal row (rail width).', $rowName),
                ['row' => $rowName],
            );
        }

        $this->checkOverlaps($run, $spans, 'row.overlap', \sprintf('Overlaps another block in the %s terminal row.', $rowName), ['row' => $rowName]);
    }

    /**
     * @param array<string, ElementTerminals>    $terminals
     * @param array<string, array{int, bool}>    $blocks
     * @param array<string, non-empty-list<int>> $busbars busbar id => feed role indexes
     */
    private function validateRails(
        ValidationRun $run,
        PanelContent $content,
        array &$terminals,
        array &$blocks,
        array &$busbars,
        ?int $railWidth,
    ): void {
        $rails = $this->listOrViolation($run, $content->rails, 'content.rails');
        if (\count($rails) > self::MAX_RAILS) {
            $run->add('content.rails', 'rails.too_many', \sprintf('At most %d rails are allowed.', self::MAX_RAILS), ['max' => self::MAX_RAILS]);
        }

        foreach ($rails as $i => $rail) {
            $path = "content.rails[$i]";
            $run->claimId($rail->id, "$path.id");
            $run->decimalRange($rail->spacingMm, 0.0, false, DinRail::MAX_SPACING_MM, DinRail::SPACING_SCALE, "$path.spacingMm", $rail->id);
            $limit = $railWidth;

            /** @var list<array{int, int, string, string}> $spans offset, end, item path, item id */
            $spans = [];
            $geometryOk = null !== $limit && self::isList($rail->elements) && self::isList($rail->terminalBlocks);
            foreach ($this->listOrViolation($run, $rail->elements, "$path.elements") as $j => $element) {
                $itemPath = "$path.elements[$j]";
                $run->claimId($element->id, "$itemPath.id");
                $this->validateElement($run, $element, $itemPath);
                $terminals[$element->id] = ElementTerminals::of($element);
                $geometryOk = $this->collectSpan($run, $spans, $limit, $element->id, $element->offsetModules, $element->widthModules, $itemPath, 'rail.does_not_fit', 'Does not fit within the rail width.') && $geometryOk;
            }
            foreach ($this->listOrViolation($run, $rail->terminalBlocks, "$path.terminalBlocks") as $j => $block) {
                $itemPath = "$path.terminalBlocks[$j]";
                $run->claimId($block->id, "$itemPath.id");
                $this->validateRailBlock($run, $block, $itemPath);
                $blocks[$block->id] = [$block->terminalCount, false];
                $geometryOk = $this->collectSpan($run, $spans, $limit, $block->id, $block->offsetModules, $block->widthModules, $itemPath, 'rail.does_not_fit', 'Does not fit within the rail width.') && $geometryOk;
            }

            $geometryOk = $this->checkOverlaps($run, $spans, 'rail.overlap', 'Overlaps another item on the rail.') && $geometryOk;

            $this->validateBusbars($run, $rail, $path, $geometryOk, $busbars);
        }
    }

    /**
     * @param array<string, non-empty-list<int>> $busbars       busbar id => feed role indexes (registered even when the busbar is invalid)
     * @param bool                               $railItemsSane whether the rail has no offset/width/fit/overlap violations (the coverage walk is meaningful)
     */
    private function validateBusbars(ValidationRun $run, RailDto $rail, string $path, bool $railItemsSane, array &$busbars): void
    {
        $list = $this->listOrViolation($run, $rail->busbars, "$path.busbars");
        if (\count($list) > self::MAX_BUSBARS_PER_RAIL) {
            $run->add("$path.busbars", 'busbars.too_many', \sprintf('At most %d busbars per rail are allowed.', self::MAX_BUSBARS_PER_RAIL), ['max' => self::MAX_BUSBARS_PER_RAIL]);

            // Over the cap the payload is rejected anyway: skip every per-busbar check (and the id
            // registration) so the cost stays bounded. Wires referencing these busbars then also
            // report "unknown busbar", which is acceptable noise on an already rejected payload.
            return;
        }

        /** @var array<string, ElementDto> $anchors element id => element (first occurrence), O(1) anchor lookup */
        $anchors = [];
        foreach ($rail->elements as $element) {
            $anchors[$element->id] ??= $element;
        }
        $items = $railItemsSane ? BusbarCoverage::railItems($rail) : [];

        /** @var array<string, true> $covered device ids covered by an earlier busbar */
        $covered = [];
        foreach ($list as $k => $busbar) {
            $busbarPath = "$path.busbars[$k]";
            $run->claimId($busbar->id, "$busbarPath.id");
            $busbars[$busbar->id] = $busbar->type->feeds();

            $countOk = $run->intRange($busbar->count, self::MIN_BUSBAR_COUNT, self::MAX_BUSBAR_COUNT, "$busbarPath.count", $busbar->id);

            $anchor = $anchors[$busbar->firstElementId] ?? null;
            if (null === $anchor) {
                $run->add("$busbarPath.firstElementId", 'busbar.anchor_missing', 'Must refer to a device on the same rail.', id: $busbar->id);

                continue;
            }
            if (ElementKind::Device !== $anchor->kind) {
                $run->add("$busbarPath.firstElementId", 'busbar.anchor_not_device', 'Must refer to a device, not an ATS or an accessory.', id: $busbar->id);

                continue;
            }
            if (true === $anchor->style?->hasCoil()) {
                $run->add("$busbarPath.firstElementId", 'busbar.anchor_has_coil', 'Must refer to a device without a coil.', id: $busbar->id);

                continue;
            }
            if (!$countOk || !$railItemsSane) {
                continue;
            }

            $coverage = BusbarCoverage::walk($items, $busbar);
            match ($coverage->reason) {
                BusbarCoverageReason::None, BusbarCoverageReason::AnchorMissing => null,
                BusbarCoverageReason::TooFew => $run->add("$busbarPath.count", 'busbar.too_few', \sprintf('Fewer than %d consecutive devices from the anchor to the rail end.', $busbar->count), ['count' => $busbar->count], $busbar->id),
                BusbarCoverageReason::ForeignItem => $run->add("$busbarPath.count", 'busbar.foreign_item', 'The covered items must all be devices (an ATS or a terminal block is in the way).', [], $busbar->id),
                BusbarCoverageReason::Gap => $run->add("$busbarPath.count", 'busbar.gap', 'The covered devices must be adjacent (no free modules between them).', [], $busbar->id),
                BusbarCoverageReason::CoilDevice => $run->add("$busbarPath.count", 'busbar.coil_device', 'The covered devices must not have a coil.', [], $busbar->id),
                BusbarCoverageReason::MixedSides => $run->add($busbarPath, 'busbar.mixed_sides', 'All covered devices must have the same sidesSwapped.', [], $busbar->id),
            };

            if (array_any($coverage->devices, static fn(ElementDto $d): bool => isset($covered[$d->id]))) {
                $run->add("$busbarPath.firstElementId", 'busbar.already_covered', 'Covers a device that another busbar already covers.', id: $busbar->id);
            }
            foreach ($coverage->devices as $device) {
                $covered[$device->id] = true;
            }
        }
    }

    private function validateElement(ValidationRun $run, ElementDto $element, string $path): void
    {
        $run->maxLength($element->label, self::MAX_LABEL_LENGTH, "$path.label", $element->id);
        $run->maxLength($element->marking, self::MAX_MARKING_LENGTH, "$path.marking", $element->id);

        if (ElementKind::Accessory === $element->kind) {
            $this->validateAccessory($run, $element, $path);

            return;
        }

        if (ElementKind::Ats === $element->kind) {
            $this->validateNoAccessoryFields($run, $element, $path);
            if (null !== $element->phases && 1 !== $element->phases && 3 !== $element->phases) {
                $run->add("$path.phases", 'ats.phases_invalid', 'Must be 1 or 3.', id: $element->id);
            }
            if (null === $element->state) {
                $run->add("$path.state", 'ats.state_required', 'Required for an ATS.', id: $element->id);
            }
            if (null !== $element->on) {
                $run->add("$path.on", 'ats.on_forbidden', 'Must be null for an ATS.', id: $element->id);
            }
            if (null !== $element->poles) {
                $run->add("$path.poles", 'ats.poles_forbidden', 'Must be null for an ATS.', id: $element->id);
            }
            if (null !== $element->style) {
                $run->add("$path.style", 'ats.style_forbidden', 'Must be null for an ATS.', id: $element->id);
            }
            if ($element->widthModules >= 1 && $element->widthModules < self::ATS_MIN_WIDTH) {
                $run->add("$path.widthModules", 'ats.too_narrow', \sprintf('An ATS is at least %d modules wide.', self::ATS_MIN_WIDTH), ['min' => self::ATS_MIN_WIDTH], $element->id);
            }

            return;
        }

        $this->validateNoAccessoryFields($run, $element, $path);
        if (null !== $element->state) {
            $run->add("$path.state", 'device.state_forbidden', 'Must be null for a device.', id: $element->id);
        }
        if (null === $element->on) {
            $run->add("$path.on", 'device.on_required', 'Required for a device.', id: $element->id);
        }
        if (null === $element->style) {
            $run->add("$path.style", 'device.style_required', 'Required for a device.', id: $element->id);
        }
        if (null === $element->poles) {
            $run->add("$path.poles", 'device.poles_required', 'Required for a device.', id: $element->id);

            return;
        }
        if (!self::isList($element->poles)) {
            $run->add("$path.poles", 'value.not_a_list', 'Must be a JSON array (list), not an object.', id: $element->id);

            return;
        }
        $poles = \count($element->poles);
        $maxPoles = max(1, min($element->widthModules, Panel::MAX_RAIL_WIDTH_MODULES) * self::MAX_POLES_PER_MODULE);
        if (true === $element->style?->hasCoil()) {
            // The coil takes one slot on each edge: poles + 1 <= 4 x width.
            $maxCoilPoles = max(1, $maxPoles - 1);
            if ($poles < 1 || $poles > $maxCoilPoles) {
                $run->add("$path.poles", 'device.pole_count_coil', \sprintf('A device with a coil has 1 to %d poles.', $maxCoilPoles), ['max' => $maxCoilPoles], $element->id);
            }
        } elseif ($poles < 1 || $poles > $maxPoles) {
            $run->add(
                "$path.poles",
                'device.pole_count',
                \sprintf('An element has 1 to %d poles (at most %d per module of width).', $maxPoles, self::MAX_POLES_PER_MODULE),
                ['max' => $maxPoles, 'perModule' => self::MAX_POLES_PER_MODULE],
                $element->id,
            );
        }
    }

    /** Accessory-only fields must be null on a device and on an ATS (`phases` is null for a device only). */
    private function validateNoAccessoryFields(ValidationRun $run, ElementDto $element, string $path): void
    {
        if (null !== $element->accessoryType) {
            match ($element->kind) {
                ElementKind::Ats => $run->add("$path.accessoryType", 'ats.accessory_type_forbidden', 'Must be null for an ATS.', id: $element->id),
                default => $run->add("$path.accessoryType", 'device.accessory_type_forbidden', 'Must be null for a device.', id: $element->id),
            };
        }
        // An ATS carries `phases` (checked in its own branch); only a device must not.
        if (null !== $element->phases && ElementKind::Ats !== $element->kind) {
            $run->add("$path.phases", 'device.phases_forbidden', 'Must be null for a device.', id: $element->id);
        }
    }

    private function validateAccessory(ValidationRun $run, ElementDto $element, string $path): void
    {
        if (null === $element->accessoryType) {
            $run->add("$path.accessoryType", 'accessory.type_required', 'Required for an accessory.', id: $element->id);
        } elseif ($element->accessoryType->hasPhases()) {
            if (null === $element->phases) {
                $run->add("$path.phases", 'accessory.phases_required', 'Required for a surge protector or a lamp.', id: $element->id);
            } elseif (1 !== $element->phases && 3 !== $element->phases) {
                $run->add("$path.phases", 'accessory.phases_invalid', 'Must be 1 or 3.', id: $element->id);
            }
        } elseif (null !== $element->phases) {
            $run->add("$path.phases", 'accessory.phases_forbidden', 'Must be null for a socket.', id: $element->id);
        }
        if (null !== $element->on) {
            $run->add("$path.on", 'accessory.on_forbidden', 'Must be null for an accessory.', id: $element->id);
        }
        if (null !== $element->state) {
            $run->add("$path.state", 'accessory.state_forbidden', 'Must be null for an accessory.', id: $element->id);
        }
        if (null !== $element->style) {
            $run->add("$path.style", 'accessory.style_forbidden', 'Must be null for an accessory.', id: $element->id);
        }
        if (null !== $element->poles) {
            $run->add("$path.poles", 'accessory.poles_forbidden', 'Must be null for an accessory.', id: $element->id);
        }
    }

    private function validateRailBlock(ValidationRun $run, TerminalBlockDto $block, string $path): void
    {
        $run->maxLength($block->label, self::MAX_LABEL_LENGTH, "$path.label", $block->id);
        $run->intRange($block->terminalCount, 1, self::MAX_RAIL_BLOCK_TERMINALS, "$path.terminalCount", $block->id);
        if ($block->widthModules >= 1 && 1 !== $block->widthModules) {
            $run->add("$path.widthModules", 'rail_block.width', 'A terminal block on a rail is exactly 1 module wide.', id: $block->id);
        }
    }

    /**
     * @param list<array{int, int, string, string}> $spans
     * @param int|null                              $limit width of the container, null when it is invalid itself
     * @param array<string, scalar>                 $fitParameters
     *
     * @return bool false when the span has an offset/width/fit violation
     */
    private function collectSpan(
        ValidationRun $run,
        array &$spans,
        ?int $limit,
        string $id,
        int $offset,
        int $width,
        string $path,
        string $fitCode,
        string $fitMessage,
        array $fitParameters = [],
    ): bool {
        $valid = true;
        if ($offset < 0) {
            $run->add("$path.offsetModules", 'value.negative', 'Must not be negative.', id: $id);
            $valid = false;
        }
        if ($width < 1) {
            $run->add("$path.widthModules", 'value.too_small', 'Must be at least 1.', ['min' => 1], $id);
            $valid = false;
        }
        $fits = !($valid && null !== $limit && $offset + $width > $limit);
        if (!$fits) {
            $run->add("$path.offsetModules", $fitCode, $fitMessage, $fitParameters, $id);
        }
        if ($valid) {
            $spans[] = [$offset, $offset + $width, $path, $id];
        }

        return $valid && $fits;
    }

    /**
     * @param list<array{int, int, string, string}> $spans
     * @param array<string, scalar>                 $parameters
     *
     * @return bool false when some span overlaps another
     */
    private function checkOverlaps(ValidationRun $run, array $spans, string $code, string $message, array $parameters = []): bool
    {
        $clean = true;
        usort($spans, static fn(array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        $previousEnd = 0;
        foreach ($spans as [$offset, $end, $path, $id]) {
            if ($offset < $previousEnd) {
                $run->add("$path.offsetModules", $code, $message, $parameters, $id);
                $clean = false;
            }
            $previousEnd = max($previousEnd, $end);
        }

        return $clean;
    }

    /**
     * @param array<string, true>                $cableWires
     * @param array<string, ElementTerminals>    $terminals
     * @param array<string, array{int, bool}>    $blocks
     * @param array<string, non-empty-list<int>> $busbars
     */
    private function validateWires(
        ValidationRun $run,
        PanelContent $content,
        array $cableWires,
        array $terminals,
        array $blocks,
        array $busbars,
    ): void {
        $wires = $this->listOrViolation($run, $content->wires, 'content.wires');
        if (\count($wires) > self::MAX_WIRES) {
            $run->add('content.wires', 'wires.too_many', \sprintf('At most %d wires are allowed.', self::MAX_WIRES), ['max' => self::MAX_WIRES]);
        }

        $totalBends = 0;
        foreach ($wires as $i => $wire) {
            $path = "content.wires[$i]";
            $run->claimId($wire->id, "$path.id");

            $startOk = $this->validateEndpoint($run, $wire->start, "$path.start", $wire->id, $cableWires, $terminals, $blocks, $busbars);
            $endOk = $this->validateEndpoint($run, $wire->end, "$path.end", $wire->id, $cableWires, $terminals, $blocks, $busbars);
            if ($startOk && $endOk && $wire->start->key() === $wire->end->key()) {
                $run->add("$path.end", 'wire.same_ends', 'The two ends of a wire must differ.', id: $wire->id);
            }

            $totalBends += $this->validateBends($run, $wire, $path);
        }

        if ($totalBends > self::MAX_TOTAL_BENDS) {
            $run->add('content.wires', 'bends.too_many_total', \sprintf('At most %d bends per panel are allowed.', self::MAX_TOTAL_BENDS), ['max' => self::MAX_TOTAL_BENDS]);
        }
    }

    /** @return int number of bends of the wire (0 when the bends are not a list) */
    private function validateBends(ValidationRun $run, WireDto $wire, string $path): int
    {
        if (!self::isList($wire->bends)) {
            $run->add("$path.bends", 'value.not_a_list', 'Must be a JSON array (list), not an object.', id: $wire->id);

            return 0;
        }
        if (\count($wire->bends) > self::MAX_BENDS_PER_WIRE) {
            $run->add("$path.bends", 'bends.too_many_per_wire', \sprintf('At most %d bends per wire are allowed.', self::MAX_BENDS_PER_WIRE), ['max' => self::MAX_BENDS_PER_WIRE], $wire->id);
        }
        foreach ($wire->bends as $k => $bend) {
            $run->decimalRange($bend->x, 0.0, false, PanelWire::BEND_MAX_COORDINATE_MM, PanelWire::BEND_SCALE, "$path.bends[$k].x", $wire->id);
            $run->decimalRange($bend->y, 0.0, false, PanelWire::BEND_MAX_COORDINATE_MM, PanelWire::BEND_SCALE, "$path.bends[$k].y", $wire->id);
        }

        return \count($wire->bends);
    }

    /**
     * The serializer keeps JSON object keys for list properties; such a payload is a 422 on its path
     * (and is then treated as empty so that nothing below it is validated).
     *
     * @template T
     *
     * @param array<array-key, T> $items
     *
     * @return list<T>
     */
    private function listOrViolation(ValidationRun $run, array $items, string $path): array
    {
        if (self::isList($items)) {
            return array_values($items);
        }
        $run->add($path, 'value.not_a_list', 'Must be a JSON array (list), not an object.');

        return [];
    }

    /**
     * @param array<string, true>                $cableWires
     * @param array<string, ElementTerminals>    $terminals
     * @param array<string, array{int, bool}>    $blocks
     * @param array<string, non-empty-list<int>> $busbars
     */
    private function validateEndpoint(
        ValidationRun $run,
        EndpointDto $endpoint,
        string $path,
        string $wireId,
        array $cableWires,
        array $terminals,
        array $blocks,
        array $busbars,
    ): bool {
        $wellFormed = match ($endpoint->kind) {
            EndpointKind::Pole => null !== $endpoint->elementId && null !== $endpoint->poleIndex && null !== $endpoint->side
                && null === $endpoint->terminalBlockId && null === $endpoint->terminalIndex && null === $endpoint->cableWireId
                && null === $endpoint->contactSide && null === $endpoint->busbarId && null === $endpoint->feedIndex,
            EndpointKind::Terminal => null !== $endpoint->terminalBlockId && null !== $endpoint->terminalIndex && null !== $endpoint->contactSide
                && null === $endpoint->elementId && null === $endpoint->poleIndex && null === $endpoint->side && null === $endpoint->cableWireId && null === $endpoint->busbarId && null === $endpoint->feedIndex,
            EndpointKind::CableWire => null !== $endpoint->cableWireId
                && null === $endpoint->elementId && null === $endpoint->poleIndex && null === $endpoint->side
                && null === $endpoint->terminalBlockId && null === $endpoint->terminalIndex && null === $endpoint->contactSide
                && null === $endpoint->busbarId && null === $endpoint->feedIndex,
            EndpointKind::Busbar => null !== $endpoint->busbarId && null !== $endpoint->feedIndex
                && null === $endpoint->elementId && null === $endpoint->poleIndex && null === $endpoint->side
                && null === $endpoint->terminalBlockId && null === $endpoint->terminalIndex && null === $endpoint->contactSide
                && null === $endpoint->cableWireId,
        };
        if (!$wellFormed) {
            $fields = match ($endpoint->kind) {
                EndpointKind::Pole => ['elementId', 'poleIndex', 'side'],
                EndpointKind::Terminal => ['terminalBlockId', 'terminalIndex', 'contactSide'],
                EndpointKind::CableWire => ['cableWireId'],
                EndpointKind::Busbar => ['busbarId', 'feedIndex'],
            };
            $last = array_pop($fields);
            $run->add(
                $path,
                'endpoint.shape',
                \sprintf('A "%s" endpoint needs exactly: %s.', $endpoint->kind->value, [] === $fields ? $last : implode(', ', $fields) . ' and ' . $last),
                ['kind' => $endpoint->kind->value, 'fields' => implode(',', [...$fields, $last])],
                $wireId,
            );

            return false;
        }

        switch ($endpoint->kind) {
            case EndpointKind::Pole:
                $element = $terminals[(string) $endpoint->elementId] ?? null;
                if (null === $element) {
                    $run->add($path, 'endpoint.element_unknown', 'Refers to an element that is not part of this content.', id: $wireId);

                    return false;
                }
                $index = (int) $endpoint->poleIndex;
                if (null !== $element->accessory) {
                    $allowed = match ($endpoint->side) {
                        TerminalSide::Input => $element->accessory['input'],
                        TerminalSide::Output => $element->accessory['output'],
                        default => [],
                    };
                    if (!\in_array($index, $allowed, true)) {
                        $run->add($path, 'endpoint.terminal_unknown', 'Refers to a terminal this element does not have.', id: $wireId);

                        return false;
                    }

                    return true;
                }
                if (TerminalSide::Coil === $endpoint->side && !$element->coil) {
                    $run->add($path, 'endpoint.terminal_unknown', 'Refers to a terminal this element does not have.', id: $wireId);

                    return false;
                }
                $poles = match ($endpoint->side) {
                    TerminalSide::Input => $element->inputs,
                    TerminalSide::Coil => 2,
                    default => $element->outputs,
                };
                if ($index < 0 || $index >= $poles) {
                    $run->add("$path.poleIndex", 'value.out_of_range', \sprintf('Must be between 0 and %d.', $poles - 1), ['min' => 0, 'max' => $poles - 1], $wireId);

                    return false;
                }

                return true;
            case EndpointKind::Terminal:
                $block = $blocks[(string) $endpoint->terminalBlockId] ?? null;
                if (null === $block) {
                    $run->add($path, 'endpoint.block_unknown', 'Refers to a terminal block that is not part of this content.', id: $wireId);

                    return false;
                }
                [$count, $inRow] = $block;
                $ok = true;
                if ((int) $endpoint->terminalIndex < 0 || (int) $endpoint->terminalIndex >= $count) {
                    $run->add("$path.terminalIndex", 'value.out_of_range', \sprintf('Must be between 0 and %d.', $count - 1), ['min' => 0, 'max' => $count - 1], $wireId);
                    $ok = false;
                }
                $sideOk = $inRow
                    ? ContactSide::Top === $endpoint->contactSide || ContactSide::Bottom === $endpoint->contactSide
                    : ContactSide::Left === $endpoint->contactSide || ContactSide::Right === $endpoint->contactSide;
                if (!$sideOk) {
                    $run->add(
                        "$path.contactSide",
                        $inRow ? 'endpoint.contact_side_row' : 'endpoint.contact_side_rail',
                        $inRow
                            ? 'Must be "top" or "bottom" for a terminal-row block.'
                            : 'Must be "left" or "right" for a terminal block on a rail.',
                        [],
                        $wireId,
                    );
                    $ok = false;
                }

                return $ok;
            case EndpointKind::Busbar:
                $feeds = $busbars[(string) $endpoint->busbarId] ?? null;
                if (null === $feeds) {
                    $run->add($path, 'endpoint.busbar_unknown', 'Refers to a busbar that is not part of this content.', id: $wireId);

                    return false;
                }
                $feedIndex = (int) $endpoint->feedIndex;
                $maxFeed = max($feeds);
                if ($feedIndex < 0 || $feedIndex > $maxFeed) {
                    $run->add("$path.feedIndex", 'value.out_of_range', \sprintf('Must be between 0 and %d.', $maxFeed), ['min' => 0, 'max' => $maxFeed], $wireId);

                    return false;
                }
                if (!\in_array($feedIndex, $feeds, true)) {
                    $run->add("$path.feedIndex", 'endpoint.feed_unknown', 'Refers to a feed this busbar does not have.', id: $wireId);

                    return false;
                }

                return true;
            case EndpointKind::CableWire:
                if (!isset($cableWires[(string) $endpoint->cableWireId])) {
                    $run->add($path, 'endpoint.cable_wire_unknown', 'Refers to a cable wire that is not part of this content.', id: $wireId);

                    return false;
                }

                return true;
        }
    }

    /**
     * Declared lists are not lists at runtime when the client sent a JSON object; the indirection
     * keeps static analysis from treating the check as always true.
     *
     * @param array<array-key, mixed> $items
     */
    private static function isList(array $items): bool
    {
        return array_is_list($items);
    }
}
