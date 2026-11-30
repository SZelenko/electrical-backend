<?php

declare(strict_types=1);

namespace App\Pdf;

use App\Http\AttachmentFilename;
use Symfony\Component\String\Slugger\SluggerInterface;

/** The `Content-Disposition` of an export: `<panel name>_<dd-mm-yyyy_HH-ii>.pdf` (RFC 6266, `filename*` UTF-8 with an ASCII fallback). */
final readonly class PdfFilename
{
    private AttachmentFilename $attachment;

    public function __construct(SluggerInterface $slugger)
    {
        $this->attachment = new AttachmentFilename($slugger);
    }

    /** @param \DateTimeImmutable $exportedAt the export moment, already in the request time zone */
    public function disposition(string $panelName, \DateTimeImmutable $exportedAt): string
    {
        return $this->attachment->disposition($panelName, '_' . $exportedAt->format('d-m-Y_H-i') . '.pdf');
    }
}
