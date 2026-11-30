<?php

declare(strict_types=1);

namespace App\Panel\Exchange;

/**
 * The result of a bulk export: the finished ZIP as an already unlinked read handle (nothing stays on disk
 * whatever the client does), its size, how many panels it holds and how many were skipped. The handle is closed by send().
 */
final class PanelArchiveExport
{
    private const int CHUNK = 65536;

    /** @param resource $stream */
    public function __construct(
        private $stream,
        public readonly int $size,
        public readonly int $exported,
        public readonly int $skipped,
    ) {}

    /** Writes the archive to the output; keeps going when the client aborts so the handle is always closed. */
    public function send(): void
    {
        $previous = ignore_user_abort(true);

        try {
            while (!feof($this->stream)) {
                $chunk = fread($this->stream, self::CHUNK);
                if (false === $chunk || '' === $chunk) {
                    break;
                }
                echo $chunk;
                flush();
            }
        } finally {
            fclose($this->stream);
            ignore_user_abort((bool) $previous);
        }
    }
}
