<?php

declare(strict_types=1);

namespace App\Pdf;

use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\String\Slugger\SluggerInterface;

/** The `Content-Disposition` of an export: `<panel name>_<dd-mm-yyyy_HH-ii>.pdf` (RFC 6266, `filename*` UTF-8 with an ASCII fallback). */
final readonly class PdfFilename
{
    private const int MAX_NAME_LENGTH = 100;

    public function __construct(private SluggerInterface $slugger) {}

    /** @param \DateTimeImmutable $exportedAt the export moment, already in the request time zone */
    public function disposition(string $panelName, \DateTimeImmutable $exportedAt): string
    {
        $name = trim((string) preg_replace('/[\\\\\/"%\p{Cc}]+/u', '_', mb_substr($panelName, 0, self::MAX_NAME_LENGTH)));
        $name = '' === $name ? 'panel' : $name;
        $suffix = '_' . $exportedAt->format('d-m-Y_H-i') . '.pdf';
        $fallback = $this->slugger->slug($name)->toString();

        return HeaderUtils::makeDisposition(
            HeaderUtils::DISPOSITION_ATTACHMENT,
            $name . $suffix,
            ('' === $fallback ? 'panel' : $fallback) . $suffix,
        );
    }
}
