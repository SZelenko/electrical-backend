<?php

declare(strict_types=1);

namespace App\ApiResource\Auth;

use ApiPlatform\Metadata\ApiProperty;
use App\Entity\UserLocale;
use Symfony\Component\Validator\Constraints as Assert;

final class LocaleSettings
{
    // Nullable on purpose (verified): with a non-nullable `UserLocale`, API Platform turns a JSON null
    // into a denormalization type error (`value.invalid_type`) instead of reaching NotNull
    // (`value.required`). The `schema` override keeps the OpenAPI property a required string enum.
    #[ApiProperty(required: true, schema: ['type' => 'string', 'enum' => ['uk', 'en']])]
    #[Assert\NotNull]
    public ?UserLocale $locale = null;
}
