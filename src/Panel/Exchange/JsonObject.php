<?php

declare(strict_types=1);

namespace App\Panel\Exchange;

/** A parsed JSON object (kept apart from a list: both are empty PHP arrays when empty). */
final readonly class JsonObject
{
    /** @param array<array-key, mixed> $members member name => value, in document order */
    public function __construct(public array $members) {}
}
