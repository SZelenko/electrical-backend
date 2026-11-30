<?php

declare(strict_types=1);

namespace App\Panel\Exchange;

/** An integer literal that does not fit a PHP int (kept distinct from a decimal). */
final readonly class JsonBigInteger
{
    public function __construct(public bool $negative) {}
}
