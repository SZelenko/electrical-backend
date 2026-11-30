<?php

declare(strict_types=1);

namespace App\Tests\Unit\Panel\Exchange;

use App\Panel\Exchange\ExchangeTempDir;
use PHPUnit\Framework\TestCase;

final class ExchangeTempDirTest extends TestCase
{
    /** @var list<string> */
    private array $created = [];

    protected function tearDown(): void
    {
        foreach ($this->created as $path) {
            if (is_dir($path)) {
                @rmdir($path);
            } else {
                @unlink($path);
            }
        }
        parent::tearDown();
    }

    public function testTempFileIsAnEmptyPrivateFileInTheExchangeDirectorySuccess(): void
    {
        $path = $this->track(new ExchangeTempDir()->tempFile('unit-'));

        self::assertFileExists($path);
        self::assertSame(0, filesize($path));
        self::assertSame(sys_get_temp_dir() . '/electrical-exchange', \dirname($path));
        self::assertStringStartsWith('unit-', basename($path));
        self::assertSame('0600', substr(sprintf('%o', fileperms($path)), -4));
        self::assertSame('0700', substr(sprintf('%o', fileperms(\dirname($path))), -4));
    }

    public function testPurgeStaleDeletesOnlyOldFilesSuccess(): void
    {
        $dir = new ExchangeTempDir();
        $old = $this->track($dir->tempFile('unit-old-'));
        $edge = $this->track($dir->tempFile('unit-edge-'));
        $fresh = $this->track($dir->tempFile('unit-fresh-'));
        touch($old, time() - ExchangeTempDir::MAX_AGE_SECONDS - 60);
        touch($edge, time() - ExchangeTempDir::MAX_AGE_SECONDS + 60);

        $dir->purgeStale();

        self::assertFileDoesNotExist($old);
        self::assertFileExists($edge, 'Younger than the limit.');
        self::assertFileExists($fresh);
    }

    public function testPurgeStaleLeavesSubdirectoriesAloneError(): void
    {
        $dir = new ExchangeTempDir();
        $anchor = $this->track($dir->tempFile('unit-anchor-'));
        $sub = \dirname($anchor) . '/unit-sub-' . bin2hex(random_bytes(4));
        mkdir($sub, 0700);
        $this->track($sub);
        touch($sub, time() - ExchangeTempDir::MAX_AGE_SECONDS - 60);

        $dir->purgeStale();

        self::assertDirectoryExists($sub);
    }

    public function testPurgeStaleWithNothingToDeleteIsHarmlessSuccess(): void
    {
        $dir = new ExchangeTempDir();
        $fresh = $this->track($dir->tempFile('unit-fresh-'));

        $dir->purgeStale();
        $dir->purgeStale();

        self::assertFileExists($fresh);
    }

    private function track(string $path): string
    {
        $this->created[] = $path;

        return $path;
    }
}
