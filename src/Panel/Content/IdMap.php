<?php

declare(strict_types=1);

namespace App\Panel\Content;

use Symfony\Component\Uid\Uuid;

/** Old id => new id of one regeneration run; a reference to an unknown id is left as it is. */
final class IdMap
{
    /** @var array<string, string> */
    private array $map = [];

    public function claim(string $id): void
    {
        $this->map[$id] ??= Uuid::v7()->toRfc4122();
    }

    public function id(string $old): string
    {
        return $this->map[$old] ?? $old;
    }

    public function idOrNull(?string $old): ?string
    {
        return null === $old ? null : $this->id($old);
    }
}
