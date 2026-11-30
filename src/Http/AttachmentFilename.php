<?php

declare(strict_types=1);

namespace App\Http;

use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\String\Slugger\SluggerInterface;

/**
 * A `Content-Disposition: attachment` header named after a user-supplied title (RFC 6266: `filename*` UTF-8
 * with an ASCII fallback). The title is cut to 100 characters and stripped of path separators, quotes, `%`
 * and control characters; an empty result becomes `panel`. Shared by the PDF and the panel file exports.
 */
final readonly class AttachmentFilename
{
    private const int MAX_NAME_LENGTH = 100;

    public function __construct(private SluggerInterface $slugger) {}

    /** @param string $suffix appended to the name incl. the extension, e.g. `.json` or `_28-11-2026_23-54.pdf` */
    public function disposition(string $title, string $suffix): string
    {
        $name = $this->safeName($title);
        $fallback = $this->slugger->slug($name)->toString();

        return HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            $name . $suffix,
            ('' === $fallback ? 'panel' : $fallback) . $suffix,
        );
    }

    /** The title as a file name stem: cut, path separators / quotes / `%` / control characters replaced, never empty. */
    public function safeName(string $title): string
    {
        $name = trim((string) preg_replace('/[\\\\\/"%\p{Cc}]+/u', '_', mb_substr($title, 0, self::MAX_NAME_LENGTH)));

        return '' === $name ? 'panel' : $name;
    }
}
