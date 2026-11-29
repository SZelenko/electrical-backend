<?php

declare(strict_types=1);

namespace App\State\System;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\System\Version;
use App\System\BuildInfo;

/** @implements ProviderInterface<Version> */
final readonly class VersionProvider implements ProviderInterface
{
    public function __construct(private BuildInfo $build) {}

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): Version
    {
        return new Version($this->build->version, $this->build->commit);
    }
}
