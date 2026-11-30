<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * Builds ZIP archives in memory-friendly temporary files for the bulk import / export tests.
 *
 * An entry is its content, or `['data' => string, 'method' => ZipArchive::CM_*, 'symlink' => bool]`;
 * a name ending in `/` is a directory entry.
 */
final class ZipBuilder
{
    /** An archive without any record (just the end-of-central-directory record). */
    public const string EMPTY_ARCHIVE = "PK\x05\x06\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00";

    private function __construct() {}

    /**
     * @param array<string, string|array{data?: string, method?: int, symlink?: bool}> $entries
     */
    public static function build(array $entries): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ziptest-');
        self::ok(false !== $path);
        @unlink($path);

        try {
            $zip = new \ZipArchive();
            self::ok(true === $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
            foreach ($entries as $name => $entry) {
                $name = (string) $name;
                if (str_ends_with($name, '/')) {
                    self::ok($zip->addEmptyDir($name));

                    continue;
                }
                $spec = \is_array($entry) ? $entry : ['data' => $entry];
                self::ok($zip->addFromString($name, $spec['data'] ?? '', mb_check_encoding($name, 'UTF-8') ? \ZipArchive::FL_ENC_UTF_8 : \ZipArchive::FL_ENC_RAW));
                if (isset($spec['method'])) {
                    self::ok($zip->setCompressionName($name, $spec['method']));
                }
                if ($spec['symlink'] ?? false) {
                    self::ok($zip->setExternalAttributesName($name, \ZipArchive::OPSYS_UNIX, 0120777 << 16));
                }
            }
            self::ok($zip->close());
            $bytes = file_get_contents($path);
            if (false === $bytes) {
                throw new \RuntimeException('Cannot read the test archive.');
            }

            return $bytes;
        } finally {
            @unlink($path);
        }
    }

    /** The archive with the uncompressed size of its (first) entry rewritten in the local and the central header. */
    public static function withDeclaredSize(string $zip, int $size): string
    {
        $packed = pack('V', $size);
        $local = strpos($zip, "PK\x03\x04");
        $central = strpos($zip, "PK\x01\x02");
        self::ok(false !== $local && false !== $central);

        return substr_replace(substr_replace($zip, $packed, $local + 22, 4), $packed, $central + 24, 4);
    }

    private static function ok(bool $condition): void
    {
        if (!$condition) {
            throw new \RuntimeException('Cannot build the test archive.');
        }
    }
}
