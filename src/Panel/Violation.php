<?php

declare(strict_types=1);

namespace App\Panel;

/**
 * One validation failure: where (payload path), a stable machine-readable `code` (`<area>.<rule>`,
 * see the "Violation codes" contract in panel-domain), the English `message`, the named scalar
 * `parameters` the text uses, and the id of the offending item if it has one.
 */
final readonly class Violation
{
    /** @param array<string, scalar> $parameters camelCase names, flat */
    public function __construct(
        public string $propertyPath,
        public string $code,
        public string $message,
        public array $parameters = [],
        public ?string $id = null,
    ) {}
}
