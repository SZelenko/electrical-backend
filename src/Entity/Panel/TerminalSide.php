<?php

declare(strict_types=1);

namespace App\Entity\Panel;

/** Logical side of an element terminal (drawing may swap the sides, the logic does not). */
enum TerminalSide: string
{
    case Input = 'input';
    case Output = 'output';
    /** Coil terminals of a contactor / impulse relay: poleIndex 0 = A1, 1 = A2. */
    case Coil = 'coil';
}
