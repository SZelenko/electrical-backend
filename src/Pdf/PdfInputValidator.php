<?php

declare(strict_types=1);

namespace App\Pdf;

use App\ApiResource\Panel\ExportPdfInput;
use App\ApiResource\Panel\PdfTableSection;
use App\Panel\PanelValidationException;
use App\Panel\ValidationRun;

/**
 * Limits of the export body that the type system cannot express: the time zone and the table size
 * (contract: panel-domain, "PDF export" > "Limits"; table title, section heading and every cell are
 * at most 500 characters, 200 000 in total).
 */
final readonly class PdfInputValidator
{
    private const int MAX_SECTIONS = 50;
    private const int MAX_ROWS = 2000;
    private const int MAX_CELLS = 10;
    private const int MAX_CELL_LENGTH = 500;
    private const int MAX_TOTAL_LENGTH = 200_000;

    public function validate(ExportPdfInput $input): void
    {
        $run = new ValidationRun();

        if (!$this->isTimeZone($input->timeZone)) {
            $run->add('timeZone', 'value.invalid_type', 'This value should be of type IANA time zone.');
        }

        $table = $input->table;
        $total = mb_strlen($table->title);
        $run->intRange(mb_strlen($table->title), 0, self::MAX_CELL_LENGTH, 'table.title');

        /** @var array<mixed> $sections the DTO docblock is a hint only, the payload can hold anything */
        $sections = $table->sections;
        $run->intRange(\count($sections), 0, self::MAX_SECTIONS, 'table.sections');

        $rows = 0;
        foreach ($sections as $s => $section) {
            $path = "table.sections[$s]";
            if (!$section instanceof PdfTableSection) {
                $this->invalidType($run, $path);

                continue;
            }

            $length = mb_strlen($section->heading);
            $total += $length;
            $run->intRange($length, 0, self::MAX_CELL_LENGTH, "$path.heading");

            /** @var array<mixed> $sectionRows the DTO docblock is a hint only */
            $sectionRows = $section->rows;

            foreach ($sectionRows as $r => $row) {
                ++$rows;
                if (!\is_array($row)) {
                    $this->invalidType($run, "$path.rows[$r]");

                    continue;
                }
                $run->intRange(\count($row), 0, self::MAX_CELLS, "$path.rows[$r]");
                foreach ($row as $c => $cell) {
                    if (!\is_string($cell)) {
                        $this->invalidType($run, "$path.rows[$r][$c]");

                        continue;
                    }
                    $length = mb_strlen($cell);
                    $total += $length;
                    $run->intRange($length, 0, self::MAX_CELL_LENGTH, "$path.rows[$r][$c]");
                }
            }
        }
        $run->intRange($rows, 0, self::MAX_ROWS, 'table.sections');
        $run->intRange($total, 0, self::MAX_TOTAL_LENGTH, 'table');

        $violations = $run->violations();
        if (null !== $violations) {
            throw new PanelValidationException($violations);
        }
    }

    /**
     * Accepts canonical and backward-compatible IANA names ("Europe/Kiev" is what browsers still report);
     * rejects offsets ("+02:00") and the bare legacy abbreviations the BC list also holds ("EET", "CET").
     */
    private function isTimeZone(string $name): bool
    {
        return ('UTC' === $name || str_contains($name, '/'))
            && \in_array($name, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true);
    }

    private function invalidType(ValidationRun $run, string $path): void
    {
        $run->add($path, 'value.invalid_type', 'This value should be of type string.');
    }
}
