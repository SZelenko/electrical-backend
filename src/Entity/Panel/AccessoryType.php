<?php

declare(strict_types=1);

namespace App\Entity\Panel;

/**
 * Type of an accessory element, fixed at creation; the string value is the wire format.
 *
 * Terminals are addressed by role index: 0 = L / L1, 1 = L2, 2 = L3, 3 = N, 4 = PE. The table is
 * mirrored in the frontend; adding a case requires a migration that updates the accessory CHECK
 * constraint.
 */
enum AccessoryType: string
{
    case Spd = 'spd';
    case Socket = 'socket';
    case Lamp = 'lamp';

    /** Whether the type has a `phases` variant (1 or 3). */
    public function hasPhases(): bool
    {
        return self::Socket !== $this;
    }

    /**
     * Allowed terminal role indexes per logical side, in drawing order. An unknown or irrelevant
     * `phases` falls back to the single-phase variant.
     *
     * @return array{input: list<int>, output: list<int>}
     */
    public function terminals(?int $phases): array
    {
        $threePhase = 3 === $phases;

        return match ($this) {
            self::Spd => ['input' => $threePhase ? [0, 1, 2, 3] : [0, 3], 'output' => [4]],
            self::Socket => ['input' => [0, 3, 4], 'output' => []],
            self::Lamp => ['input' => $threePhase ? [0, 1, 2, 3] : [0, 3], 'output' => []],
        };
    }
}
