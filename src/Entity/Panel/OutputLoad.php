<?php

declare(strict_types=1);

namespace App\Entity\Panel;

/** Load behind an output cable; drawing-only, it selects the icon of the cable box and has no electrical meaning. */
enum OutputLoad: string
{
    case Socket = 'socket';
    case Lighting = 'lighting';
}
