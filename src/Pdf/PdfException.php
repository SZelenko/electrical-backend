<?php

declare(strict_types=1);

namespace App\Pdf;

/** Domain exception of the PDF export problems (see PdfError); rendered as RFC 7807 by PdfExportListener. */
final class PdfException extends \RuntimeException
{
    public function __construct(public readonly PdfError $error, ?\Throwable $previous = null)
    {
        parent::__construct($error->title(), 0, $previous);
    }
}
