<?php

declare(strict_types=1);

namespace App\Entity;

/** Light/dark mode a user chose; `null` on the user means "never chosen". */
enum ThemeMode: string
{
    case Light = 'light';
    case Dark = 'dark';
    case System = 'system';
}
