<?php

declare(strict_types=1);

namespace App\Tests\Unit\Panel\Exchange;

use App\Panel\Exchange\ArchiveImportEntry;
use App\Panel\Violation;
use PHPUnit\Framework\TestCase;

final class ArchiveImportEntryTest extends TestCase
{
    public function testImportedEntrySuccess(): void
    {
        $entry = ArchiveImportEntry::imported('a.json', 'id-1', 'Щит', 2, 3);

        self::assertTrue($entry->isImported());
        self::assertSame('a.json', $entry->file);
        self::assertSame('id-1', $entry->panelId);
        self::assertSame('Щит', $entry->panelName);
        self::assertSame(2, $entry->version);
        self::assertSame(3, $entry->shortCircuitCount);
        self::assertSame([], $entry->violations);
        self::assertSame(0, $entry->violationCount);
    }

    public function testFailedEntryKeepsItsViolationsSuccess(): void
    {
        $violations = [new Violation('a', 'import.invalid_json', 'x'), new Violation('b', 'import.missing_property', 'y')];

        $entry = ArchiveImportEntry::failed('b.json', $violations);

        self::assertFalse($entry->isImported());
        self::assertNull($entry->panelId);
        self::assertNull($entry->panelName);
        self::assertNull($entry->version);
        self::assertSame(0, $entry->shortCircuitCount);
        self::assertSame($violations, $entry->violations);
        self::assertSame(2, $entry->violationCount);
    }

    public function testExactlyTwentyViolationsAreAllKeptSuccess(): void
    {
        $entry = ArchiveImportEntry::failed('b.json', $this->violations(20));

        self::assertCount(20, $entry->violations);
        self::assertSame(20, $entry->violationCount);
    }

    public function testMoreThanTwentyViolationsAreCutAndCountedError(): void
    {
        $entry = ArchiveImportEntry::failed('b.json', $this->violations(21));

        self::assertCount(ArchiveImportEntry::MAX_REPORTED_VIOLATIONS, $entry->violations);
        self::assertSame(20, ArchiveImportEntry::MAX_REPORTED_VIOLATIONS);
        self::assertSame(21, $entry->violationCount);
        self::assertSame('path0', $entry->violations[0]->propertyPath, 'The first ones are kept, in order.');
        self::assertSame('path19', $entry->violations[19]->propertyPath);
        self::assertFalse($entry->isImported());
    }

    /** @return non-empty-list<Violation> */
    private function violations(int $count): array
    {
        $list = [new Violation('path0', 'value.invalid', 'm')];
        for ($i = 1; $i < $count; ++$i) {
            $list[] = new Violation('path' . $i, 'value.invalid', 'm');
        }

        return $list;
    }
}
