<?php

declare(strict_types=1);

namespace App\Tests\Unit\Pdf;

use App\Panel\PanelValidationException;
use App\Panel\Violation;
use App\Pdf\SvgSanitizer;
use App\Tests\Support\SharedFixtures;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/** The `pdf.*` codes of the shared violation list match what the sanitizer emits (layout_outdated: ExportPdfTest). */
#[CoversClass(SvgSanitizer::class)]
final class PdfViolationCodesTest extends TestCase
{
    public function testPdfCodesAreInTheSharedListSuccess(): void
    {
        $codes = SharedFixtures::violationCodes();

        self::assertSame([], $codes['pdf.layout_outdated']);
        self::assertSame([], $codes['pdf.svg_invalid']);
        self::assertSame(['max'], $codes['pdf.svg_too_large']);
    }

    public function testSvgTooLargeCarriesTheSharedParametersError(): void
    {
        $violation = $this->violation(str_repeat('a', SvgSanitizer::MAX_BYTES + 1));

        self::assertSame('pdf.svg_too_large', $violation->code);
        self::assertSame(['max'], array_keys($violation->parameters));
        self::assertSame(SharedFixtures::violationCodes()['pdf.svg_too_large'], array_keys($violation->parameters));
        self::assertSame(5 * 1024 * 1024, $violation->parameters['max']);
        self::assertSame('svg', $violation->propertyPath);
        self::assertMatchesRegularExpression('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/', $violation->code);
    }

    public function testSvgInvalidCarriesNoParametersError(): void
    {
        $violation = $this->violation('not xml');

        self::assertSame('pdf.svg_invalid', $violation->code);
        self::assertSame([], $violation->parameters);
        self::assertSame('svg', $violation->propertyPath);
        self::assertNotSame('', $violation->message);
    }

    private function violation(string $svg): Violation
    {
        try {
            new SvgSanitizer()->sanitize($svg, 190.0, 269.0);
        } catch (PanelValidationException $e) {
            self::assertCount(1, $e->violations);

            return $e->violations[0];
        }

        self::fail('Expected a violation.');
    }
}
