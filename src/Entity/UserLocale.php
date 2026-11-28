<?php

declare(strict_types=1);

namespace App\Entity;

/** Interface language a user chose; `null` on the user means "never chosen". */
enum UserLocale: string
{
    case Uk = 'uk';
    case En = 'en';
}
