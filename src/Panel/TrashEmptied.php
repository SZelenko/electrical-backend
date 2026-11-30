<?php

declare(strict_types=1);

namespace App\Panel;

/** Result of emptying the trash: panels deleted, and whether the time budget stopped it with panels possibly left. */
final readonly class TrashEmptied
{
    public function __construct(
        public int $deleted,
        public bool $remaining,
    ) {}
}
