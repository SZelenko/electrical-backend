<?php

declare(strict_types=1);

namespace App\ApiResource\Auth;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Put;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use App\Entity\User;
use App\State\Auth\MeProvider;
use App\State\Auth\UpdateLocaleProcessor;
use App\State\Auth\UpdateThemeProcessor;
use App\State\Auth\UpdateTwoFactorProcessor;

#[ApiResource(
    shortName: 'Me',
    normalizationContext: ['skip_null_values' => false],
    operations: [
        new Get(
            uriTemplate: '/me',
            formats: ['json'],
            security: "is_granted('ROLE_USER')",
            provider: MeProvider::class,
            openapi: new OpenApiOperation(tags: ['Me'], summary: 'The current user.'),
        ),
        new Patch(
            uriTemplate: '/me/two-factor',
            formats: ['json'],
            inputFormats: ['json' => ['application/merge-patch+json', 'application/json']],
            security: "is_granted('ROLE_USER')",
            input: TwoFactorSettings::class,
            read: false,
            processor: UpdateTwoFactorProcessor::class,
            openapi: new OpenApiOperation(
                tags: ['Me'],
                summary: 'Enables or disables two-factor authentication; requires the current password.',
            ),
        ),
        new Put(
            uriTemplate: '/me/locale',
            formats: ['json'],
            security: "is_granted('ROLE_USER')",
            input: LocaleSettings::class,
            collectDenormalizationErrors: true,
            read: false,
            processor: UpdateLocaleProcessor::class,
            openapi: new OpenApiOperation(
                tags: ['Me'],
                summary: 'Sets the interface language of the current user (`uk` or `en`).',
            ),
        ),
        new Put(
            uriTemplate: '/me/theme',
            formats: ['json'],
            security: "is_granted('ROLE_USER')",
            input: ThemeSettings::class,
            collectDenormalizationErrors: true,
            read: false,
            processor: UpdateThemeProcessor::class,
            openapi: new OpenApiOperation(
                tags: ['Me'],
                summary: 'Sets the UI theme (mode and palette, both required) of the current user.',
            ),
        ),
    ],
)]
final class Me
{
    public function __construct(
        public string $id,
        public string $email,
        public bool $emailVerified,
        public bool $twoFactorEnabled,
        public ?string $locale,
        public ?string $themeMode,
        public ?string $themePalette,
    ) {}

    public static function fromUser(User $user): self
    {
        return new self(
            id: $user->id->toRfc4122(),
            email: $user->email,
            emailVerified: $user->isEmailVerified,
            twoFactorEnabled: $user->twoFactorEnabled,
            locale: $user->locale?->value,
            themeMode: $user->themeMode?->value,
            themePalette: $user->themePalette?->value,
        );
    }
}
