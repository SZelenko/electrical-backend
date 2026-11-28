<?php

declare(strict_types=1);

namespace App\ApiResource\Auth;

use ApiPlatform\Metadata\ApiProperty;
use App\Entity\ThemeMode;
use App\Entity\ThemePalette;
use Symfony\Component\Validator\Constraints as Assert;

final class ThemeSettings
{
    // Nullable on purpose (verified, see LocaleSettings): with a non-nullable enum, API Platform turns a JSON
    // null into a denormalization type error (`value.invalid_type`) instead of reaching NotNull
    // (`value.required`). The `schema` override keeps the OpenAPI property a required string enum.
    #[ApiProperty(required: true, schema: ['type' => 'string', 'enum' => ['light', 'dark', 'system']])]
    #[Assert\NotNull]
    public ?ThemeMode $mode = null;

    #[ApiProperty(required: true, schema: ['type' => 'string', 'enum' => ['blue', 'green', 'orange', 'violet']])]
    #[Assert\NotNull]
    public ?ThemePalette $palette = null;
}
