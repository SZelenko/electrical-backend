<?php

declare(strict_types=1);

namespace App\Entity;

/** Accent colour palette a user chose; `null` on the user means "never chosen". */
enum ThemePalette: string
{
    case Blue = 'blue';
    case Green = 'green';
    case Orange = 'orange';
    case Violet = 'violet';
}
