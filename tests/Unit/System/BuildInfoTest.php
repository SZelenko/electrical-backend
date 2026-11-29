<?php

declare(strict_types=1);

namespace App\Tests\Unit\System;

use App\System\BuildInfo;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BuildInfoTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/buildinfo_' . bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testVersionIsTrimmedSuccess(): void
    {
        $info = new BuildInfo($this->file("  1.2.3\n"), null);

        self::assertSame('1.2.3', $info->version);
    }

    public function testMissingFileError(): void
    {
        $info = new BuildInfo($this->dir . '/missing', null);

        self::assertSame('unknown', $info->version);
    }

    #[DataProvider('emptyContents')]
    public function testEmptyFileError(string $content): void
    {
        self::assertSame('unknown', new BuildInfo($this->file($content), null)->version);
    }

    /** @return iterable<string, array{string}> */
    public static function emptyContents(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace' => [" \n\t\n"];
    }

    public function testCommitKeptTrimmedSuccess(): void
    {
        $info = new BuildInfo($this->file('1.0.0'), ' abc1234 ');

        self::assertSame('abc1234', $info->commit);
    }

    #[DataProvider('blankCommits')]
    public function testBlankCommitError(?string $commit): void
    {
        self::assertNull(new BuildInfo($this->file('1.0.0'), $commit)->commit);
    }

    /** @return iterable<string, array{?string}> */
    public static function blankCommits(): iterable
    {
        yield 'null' => [null];
        yield 'empty' => [''];
        yield 'spaces' => ['   '];
        yield 'newline' => ["\n"];
    }

    private function file(string $content): string
    {
        $path = $this->dir . '/VERSION';
        file_put_contents($path, $content);

        return $path;
    }
}
