<?php

declare(strict_types=1);

namespace App\Panel\Exchange;

/**
 * The dedicated scratch directory of the import / export (`<system temp>/electrical-exchange`, mode 0700):
 * spooled archives, per-panel bodies and the archive being built live here. Files older than
 * MAX_AGE_SECONDS (left by a killed worker) are deleted at the start of every import / export.
 */
final readonly class ExchangeTempDir
{
    public const int MAX_AGE_SECONDS = 600;

    /** A new empty file (mode 0600) in the directory. */
    public function tempFile(string $prefix): string
    {
        $path = tempnam($this->directory(), $prefix);
        if (false === $path) {
            throw new \RuntimeException('Cannot create a temporary file.');
        }

        return $path;
    }

    public function purgeStale(): void
    {
        $limit = time() - self::MAX_AGE_SECONDS;
        foreach (new \FilesystemIterator($this->directory()) as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && $file->getMTime() < $limit) {
                @unlink($file->getPathname());
            }
        }
    }

    private function directory(): string
    {
        $directory = sys_get_temp_dir() . '/electrical-exchange';
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create the exchange temporary directory.');
        }

        return $directory;
    }
}
