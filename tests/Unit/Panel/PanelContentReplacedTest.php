<?php

declare(strict_types=1);

namespace App\Tests\Unit\Panel;

use App\Entity\Panel\CableSide;
use App\Entity\Panel\Panel;
use App\Entity\User;
use App\Panel\PanelName;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Panel::class)]
final class PanelContentReplacedTest extends TestCase
{
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-11-28 12:00:00');
    }

    private function panel(int $storedLayoutVersion): Panel
    {
        $panel = new Panel(new User('a@example.com', 'hash', $this->now), new PanelName('Main', 'main'), $this->now);
        new \ReflectionProperty(Panel::class, 'layoutVersion')->setValue($panel, $storedLayoutVersion);

        return $panel;
    }

    /** @return iterable<string, array{int, int}> stored, submitted */
    public static function allowed(): iterable
    {
        yield '1 to 2' => [1, 2];
        yield '2 to 2' => [2, 2];
        yield '1 to 1' => [1, 1];
    }

    #[DataProvider('allowed')]
    public function testLayoutVersionRaisedOrKeptSuccess(int $stored, int $submitted): void
    {
        $panel = $this->panel($stored);
        $version = $panel->version;

        $panel->contentReplaced($this->now, 24, CableSide::Top, CableSide::Bottom, $submitted);

        self::assertSame($submitted, $panel->layoutVersion);
        self::assertSame($version + 1, $panel->version);
    }

    /** @return iterable<string, array{int, int}> stored, submitted */
    public static function rejected(): iterable
    {
        yield 'zero' => [2, 0];
        yield 'three' => [2, 3];
        yield 'downgrade 2 to 1' => [2, 1];
    }

    #[DataProvider('rejected')]
    public function testLayoutVersionRejectedError(int $stored, int $submitted): void
    {
        $panel = $this->panel($stored);
        $version = $panel->version;

        try {
            $panel->contentReplaced($this->now, 24, CableSide::Top, CableSide::Bottom, $submitted);
            self::fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException) {
            self::assertSame($stored, $panel->layoutVersion);
            self::assertSame($version, $panel->version);
        }
    }
}
