<?php

declare(strict_types=1);

namespace App\Panel\Exchange;

use App\Panel\Content\PanelContent;

/** A panel read from an exchange file: the (not yet normalised) name and the content with the file's ids. */
final readonly class PanelFile
{
    /** The `formatVersion` this build reads and writes (shared with the Java edition's `PanelCodec`). */
    public const int FORMAT_VERSION = 1;

    /**
     * The drawing layout (`layoutVersion`) every format-1 file implies: the file has no `layoutVersion`, so
     * its coordinates (bends) are only meaningful for this layout. Any change of the drawing geometry (a
     * new layout version) REQUIRES a `formatVersion` bump, in Java and here together; until then the
     * exporter refuses a panel on any other layout instead of writing it silently as format 1.
     */
    public const int LAYOUT_VERSION = 2;

    public function __construct(
        public string $name,
        public PanelContent $content,
    ) {}
}
