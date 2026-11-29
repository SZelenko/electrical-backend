<?php

declare(strict_types=1);

namespace App\Panel;

use App\Entity\Panel\AtsState;
use App\Entity\Panel\BusbarType;
use App\Entity\Panel\ElementKind;
use App\Panel\Content\BusbarDto;
use App\Panel\Content\ElementDto;
use App\Panel\Content\EndpointDto;
use App\Panel\Content\TerminalBlockDto;
use App\Panel\Content\PanelContent;
use App\Panel\Content\ShortCircuitGroup;

/**
 * Pure short-circuit check (domain service, no I/O): union-find over electrical nodes.
 *
 * Every wire of every input cable is a separate source potential. Panel wires join their two
 * endpoints, a device pole joins its input and output terminal when the device is on or the pole
 * is transit, an ATS joins output i with input A[i] (state A) or B[i] (state B), nothing when off (1-phase: A = [0, 1], B = [2, 3]; 3-phase: A = [0, 1, 4, 5], B = [2, 3, 6, 7]) (it never joins sources A and B itself), an accessory and a coil terminal join nothing, a terminal block (on a rail or in the
 * terminal row) joins all its terminals, and a busbar joins its feeds to the device inputs (L/LN: L to pole 0, N to pole 1 of devices with at least two
 * poles; L3/L3N: per-device phase rotation, see {@see joinRotatingBusbar()}). A short circuit is any connected group holding two or more
 * different sources. Colours, the sides-swapped flag and the contact side play no part.
 */
final readonly class ShortCircuitChecker
{
    /** ATS output i joins input ATS_INPUTS_A[i] in state A and ATS_INPUTS_B[i] in state B (role indexes). */
    private const array ATS_INPUTS_A = [0, 1, 4, 5];
    private const array ATS_INPUTS_B = [2, 3, 6, 7];

    /**
     * L3 / L3N: a phase counter runs over the covered devices; per device the poles take the next
     * phases and the last pole of a 2- or 4-pole device is N (feed 1 on L3N, unjoined on L3).
     *
     * @param list<ElementDto>             $devices covered devices in order
     * @param \Closure(string, string): void $union
     */
    private function joinRotatingBusbar(BusbarDto $busbar, array $devices, \Closure $union): void
    {
        $k = 0;
        $phaseFeeds = $busbar->type->phaseFeeds();
        foreach ($devices as $device) {
            $poles = \count($device->poles ?? []);
            $phasePoles = $poles >= 3 ? 3 : 1;
            for ($pole = 0; $pole < $phasePoles; ++$pole) {
                $feed = $phaseFeeds[($k + $pole) % 3];
                $union("b:{$busbar->id}:$feed", "p:{$device->id}:$pole:input");
            }
            $k += $phasePoles;
            $neutralPole = match ($poles) {
                2 => 1,
                4 => 3,
                default => null,
            };
            if (null !== $neutralPole && $busbar->type->hasNeutral()) {
                $union("b:{$busbar->id}:1", "p:{$device->id}:$neutralPole:input");
            }
        }
    }

    /** @return list<ShortCircuitGroup> groups sorted by their first source id */
    public function check(PanelContent $content): array
    {
        /** @var array<string, string> $parent */
        $parent = [];

        $find = static function (string $node) use (&$parent): string {
            $parent[$node] ??= $node;
            $root = $node;
            while ($parent[$root] !== $root) {
                $root = $parent[$root];
            }
            while ($parent[$node] !== $root) {
                $next = $parent[$node];
                $parent[$node] = $root;
                $node = $next;
            }

            return $root;
        };
        $union = static function (string $a, string $b) use ($find, &$parent): void {
            $rootA = $find($a);
            $rootB = $find($b);
            if ($rootA !== $rootB) {
                $parent[$rootB] = $rootA;
            }
        };

        /** @var array<string, string> $sourceNodes node key => cable wire id */
        $sourceNodes = [];
        foreach ($content->inputCables as $cable) {
            foreach ($cable->wires as $wire) {
                $sourceNodes['w:' . $wire->id] = $wire->id;
                $find('w:' . $wire->id);
            }
        }

        foreach ($content->wires as $wire) {
            $union($wire->start->key(), $wire->end->key());
        }

        $joinBar = static function (TerminalBlockDto $block) use ($union): void {
            for ($index = 1; $index < $block->terminalCount; ++$index) {
                $union("t:{$block->id}:0", "t:{$block->id}:$index");
            }
        };
        foreach ([...$content->terminalRow, ...$content->bottomTerminalRow] as $block) {
            $joinBar($block);
        }
        foreach ($content->rails as $rail) {
            foreach ($rail->elements as $element) {
                if (ElementKind::Ats === $element->kind) {
                    // Output i joins input A[i] / B[i], cut to the output count (2 or 4).
                    $outputCount = 3 === $element->phases ? ElementTerminals::ATS_OUTPUTS_3P : ElementTerminals::ATS_OUTPUTS;
                    $inputs = match ($element->state) {
                        AtsState::A => \array_slice(self::ATS_INPUTS_A, 0, $outputCount),
                        AtsState::B => \array_slice(self::ATS_INPUTS_B, 0, $outputCount),
                        // null is unreachable after validation (an ATS always has a state); treated as off
                        AtsState::Off, null => [],
                    };
                    foreach ($inputs as $output => $input) {
                        $union("p:{$element->id}:$input:input", "p:{$element->id}:$output:output");
                    }
                    continue;
                }
                if (ElementKind::Device !== $element->kind) {
                    // An accessory conducts nothing (no unions); only wires attached to its terminals join nodes.
                    continue;
                }
                // Coil terminals (side coil) are never unioned either; only the pole loop below joins nodes.
                foreach ($element->poles ?? [] as $index => $pole) {
                    if ($element->on || $pole->transit) {
                        $union("p:{$element->id}:$index:input", "p:{$element->id}:$index:output");
                    }
                }
            }
            foreach ($rail->terminalBlocks as $block) {
                $joinBar($block);
            }
            $railItems = BusbarCoverage::railItems($rail);
            foreach ($rail->busbars as $busbar) {
                // The content is valid here; sidesSwapped is irrelevant.
                $devices = BusbarCoverage::walk($railItems, $busbar)->devices;
                if ($busbar->type->rotates()) {
                    $this->joinRotatingBusbar($busbar, $devices, $union);
                    continue;
                }
                foreach ($devices as $device) {
                    $union("b:{$busbar->id}:0", "p:{$device->id}:0:input");
                    if (BusbarType::LN === $busbar->type && \count($device->poles ?? []) >= 2) {
                        $union("b:{$busbar->id}:1", "p:{$device->id}:1:input");
                    }
                }
            }
        }

        /** @var array<string, list<string>> $sourcesByRoot */
        $sourcesByRoot = [];
        foreach ($sourceNodes as $node => $wireId) {
            $sourcesByRoot[$find($node)][] = $wireId;
        }
        $shorted = array_filter($sourcesByRoot, static fn(array $sources): bool => \count($sources) >= 2);
        if ([] === $shorted) {
            return [];
        }

        /** @var array<string, list<string>> $wiresByRoot */
        $wiresByRoot = [];
        /** @var array<string, array<string, EndpointDto>> $endpointsByRoot */
        $endpointsByRoot = [];
        foreach ($content->wires as $wire) {
            $root = $find($wire->start->key());
            if (!isset($shorted[$root])) {
                continue;
            }
            $wiresByRoot[$root][] = $wire->id;
            $endpointsByRoot[$root][$wire->start->key()] ??= $wire->start->withoutContactSide();
            $endpointsByRoot[$root][$wire->end->key()] ??= $wire->end->withoutContactSide();
        }

        $groups = [];
        foreach ($shorted as $root => $sources) {
            sort($sources);
            $wireIds = $wiresByRoot[$root] ?? [];
            sort($wireIds);
            $endpoints = $endpointsByRoot[$root] ?? [];
            ksort($endpoints);
            $groups[] = new ShortCircuitGroup($sources, $wireIds, array_values($endpoints));
        }
        usort($groups, static fn(ShortCircuitGroup $a, ShortCircuitGroup $b): int => $a->sources[0] <=> $b->sources[0]);

        return $groups;
    }
}
