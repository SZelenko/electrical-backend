<?php

declare(strict_types=1);

namespace App\System;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** Build identity of this deployment: SemVer from the VERSION file, optional short commit hash. */
final readonly class BuildInfo
{
    public string $version;
    public ?string $commit;

    public function __construct(
        #[Autowire('%kernel.project_dir%/VERSION')]
        string $versionFile,
        #[Autowire(env: 'default::APP_COMMIT')]
        ?string $commit,
    ) {
        $version = is_file($versionFile) ? file_get_contents($versionFile) : false;
        $this->version = false === $version || '' === trim($version) ? 'unknown' : trim($version);
        $commit = null === $commit ? '' : trim($commit);
        $this->commit = '' === $commit ? null : $commit;
    }
}
