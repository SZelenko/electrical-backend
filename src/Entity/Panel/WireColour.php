<?php

declare(strict_types=1);

namespace App\Entity\Panel;

/** The only allowed wire colours (cable wires, panel wires, terminal blocks and busbars); grey is the L3 colour. */
enum WireColour: string
{
    case Black = 'black';
    case Brown = 'brown';
    case Red = 'red';
    case Blue = 'blue';
    case Grey = 'grey';
    case GreenYellow = 'green-yellow';
}
