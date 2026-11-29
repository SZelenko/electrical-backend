<?php

declare(strict_types=1);

namespace App\ApiResource\System;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use App\State\System\VersionProvider;

#[ApiResource(
    shortName: 'Version',
    normalizationContext: ['skip_null_values' => false],
    operations: [
        new Get(
            uriTemplate: '/version',
            formats: ['json'],
            cacheHeaders: ['max_age' => 60, 'shared_max_age' => 60, 'public' => true],
            provider: VersionProvider::class,
            openapi: new OpenApiOperation(
                tags: ['System'],
                summary: 'The running backend build: SemVer version and optional short commit hash. Public.',
            ),
        ),
    ],
)]
final class Version
{
    public function __construct(
        public string $version,
        public ?string $commit,
    ) {}
}
