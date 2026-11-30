<?php

declare(strict_types=1);

namespace App\Panel\Exchange;

use App\Panel\Violation;

/**
 * The outcome of one file of an imported archive: the created panel's summary, or the violations that refused
 * it (at most MAX_REPORTED_VIOLATIONS are kept; `violationCount` is the total).
 */
final readonly class ArchiveImportEntry
{
    public const int MAX_REPORTED_VIOLATIONS = 20;

    /**
     * @param list<Violation> $violations non-empty exactly for a failed entry
     */
    private function __construct(
        public string $file,
        public ?string $panelId,
        public ?string $panelName,
        public ?int $version,
        public int $shortCircuitCount,
        public array $violations,
        public int $violationCount,
    ) {}

    public static function imported(string $file, string $panelId, string $panelName, int $version, int $shortCircuitCount): self
    {
        return new self($file, $panelId, $panelName, $version, $shortCircuitCount, [], 0);
    }

    /** @param non-empty-list<Violation> $violations */
    public static function failed(string $file, array $violations): self
    {
        return new self($file, null, null, null, 0, \array_slice($violations, 0, self::MAX_REPORTED_VIOLATIONS), \count($violations));
    }

    public function isImported(): bool
    {
        return null !== $this->panelId;
    }
}
