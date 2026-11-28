<?php

declare(strict_types=1);

namespace App\Pdf;

use App\ApiResource\Panel\PdfTable;
use App\Entity\UserLocale;
use Twig\Environment;

/** Renders the two HTML documents of an export (body and footer stamp) from the Twig templates; Twig escapes everything. */
final readonly class PdfHtmlRenderer
{
    /** Stamp labels per locale (uk is the default and the reference). */
    private const array LABELS = [
        'uk' => ['page' => 'Сторінка', 'of' => 'з', 'shortCircuits' => 'Коротких замикань'],
        'en' => ['page' => 'Page', 'of' => 'of', 'shortCircuits' => 'Short circuits'],
    ];

    public function __construct(private Environment $twig) {}

    public function body(PdfTable $table, PageGeometry $page, string $panelName, UserLocale $locale): string
    {
        return $this->twig->render('pdf/index.html.twig', [
            'lang' => $locale->value,
            'panelName' => $panelName,
            'table' => $table,
            'widthMm' => number_format($page->printableWidthMm(), 2, '.', ''),
            // A millimetre less than the printable height, so rounding never pushes the image onto a page of its own.
            'heightMm' => number_format($page->printableHeightMm() - 1.0, 2, '.', ''),
        ]);
    }

    public function footer(PageGeometry $page, string $panelName, string $date, int $shortCircuits, UserLocale $locale): string
    {
        return $this->twig->render('pdf/footer.html.twig', [
            'lang' => $locale->value,
            'panelName' => $panelName,
            'date' => $date,
            'shortCircuits' => $shortCircuits,
            'labels' => self::LABELS[$locale->value],
            'marginMm' => number_format($page->marginSideMm(), 2, '.', ''),
        ]);
    }
}
