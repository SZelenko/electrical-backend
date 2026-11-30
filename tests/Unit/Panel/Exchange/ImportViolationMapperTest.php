<?php

declare(strict_types=1);

namespace App\Tests\Unit\Panel\Exchange;

use App\Panel\Exchange\ImportViolationMapper;
use App\Panel\Violation;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ImportViolationMapper::class)]
final class ImportViolationMapperTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, int|float, int|float, string, int, int}> web path, file path, web min, web max, code, file min, file max
     */
    public static function mappedUnits(): iterable
    {
        yield 'voltage' => ['content.inputCables[0].voltage', 'content.inputCables[0].voltageTenths', 0.0, 99999.9, 'value.out_of_range_above_min', 0, 999999];
        yield 'voltage of the third cable' => ['content.inputCables[2].voltage', 'content.inputCables[2].voltageTenths', 0.0, 99999.9, 'value.out_of_range_above_min', 0, 999999];
        yield 'frequency' => ['content.inputCables[1].frequency', 'content.inputCables[1].frequencyHundredths', 0.0, 999.99, 'value.out_of_range', 0, 99999];
        yield 'cross-section' => ['content.inputCables[0].crossSection', 'content.inputCables[0].crossSectionHundredths', 0.0, 999.99, 'value.out_of_range_above_min', 0, 99999];
        yield 'rail spacing' => ['content.rails[7].spacingMm', 'content.rails[7].spacingTenths', 0.0, 99999.9, 'value.out_of_range_above_min', 0, 999999];
        yield 'bend x' => ['content.wires[12].bends[3].x', 'content.wires[12].bends[3].x', 0.0, 99999.9, 'value.out_of_range', 0, 999999];
        yield 'bend y' => ['content.wires[0].bends[49].y', 'content.wires[0].bends[49].y', 0.0, 99999.9, 'value.out_of_range', 0, 999999];
    }

    #[DataProvider('mappedUnits')]
    public function testPathAndUnitsAreRestatedInFileTermsSuccess(string $webPath, string $filePath, float $min, float $max, string $code, int $fileMin, int $fileMax): void
    {
        $violation = new Violation($webPath, $code, 'Must be ...', ['min' => $min, 'max' => $max], 'a0000000-0000-4000-8000-000000000001');

        $mapped = new ImportViolationMapper()->map($violation);

        self::assertSame($filePath, $mapped->propertyPath);
        self::assertSame($code, $mapped->code);
        self::assertSame(['min' => $fileMin, 'max' => $fileMax], $mapped->parameters);
        self::assertSame('a0000000-0000-4000-8000-000000000001', $mapped->id);
        self::assertSame(
            'value.out_of_range_above_min' === $code
                ? \sprintf('Must be greater than %d and at most %d.', $fileMin, $fileMax)
                : \sprintf('Must be at least %d and at most %d.', $fileMin, $fileMax),
            $mapped->message,
        );
    }

    public function testScaledParametersAreIntegersWithoutFloatNoiseSuccess(): void
    {
        $violation = new Violation('content.inputCables[0].frequency', 'value.out_of_range', 'm', ['min' => 0.29, 'max' => 0.57]);

        $mapped = new ImportViolationMapper()->map($violation);

        self::assertSame(['min' => 29, 'max' => 57], $mapped->parameters, '0.29 * 100 is 28.999999999999996 in floating point.');
    }

    public function testRenamedViolationWithoutRangeKeepsItsParametersAndMessageSuccess(): void
    {
        $violation = new Violation('content.inputCables[0].voltage', 'value.negative', 'Must not be negative.', []);

        $mapped = new ImportViolationMapper()->map($violation);

        self::assertSame('content.inputCables[0].voltageTenths', $mapped->propertyPath);
        self::assertSame('Must not be negative.', $mapped->message);
        self::assertSame([], $mapped->parameters);
    }

    public function testWireCrossSectionEnumIsNotTheCableCrossSectionError(): void
    {
        $violation = new Violation('content.wires[0].crossSection', 'value.invalid_type', 'Bad.', []);

        self::assertSame($violation, new ImportViolationMapper()->map($violation));
    }

    /** @return iterable<string, array{string}> */
    public static function untouchedPaths(): iterable
    {
        yield 'name' => ['name'];
        yield 'empty path' => [''];
        yield 'rail width' => ['content.railWidthModules'];
        yield 'wire crossSection' => ['content.wires[0].crossSection'];
        yield 'cable wire' => ['content.inputCables[0].wires[0].colour'];
        yield 'voltage of an output cable' => ['content.outputCables[0].voltage'];
        yield 'voltage with a suffix' => ['content.inputCables[0].voltageTenths'];
        yield 'voltage with a prefix' => ['xcontent.inputCables[0].voltage'];
        yield 'voltage without an index' => ['content.inputCables.voltage'];
        yield 'frequency of a rail' => ['content.rails[0].frequency'];
        yield 'spacing of a cable' => ['content.inputCables[0].spacingMm'];
        yield 'bend z' => ['content.wires[0].bends[0].z'];
        yield 'bends list' => ['content.wires[0].bends'];
        yield 'wire x' => ['content.wires[0].x'];
        yield 'nested voltage' => ['content.inputCables[0].wires[0].voltage'];
    }

    #[DataProvider('untouchedPaths')]
    public function testOtherViolationsAreReturnedUnchangedError(string $path): void
    {
        $violation = new Violation($path, 'value.out_of_range', 'Must be between 1 and 60.', ['min' => 1, 'max' => 60], 'x');

        $mapped = new ImportViolationMapper()->map($violation);

        self::assertSame($violation, $mapped, 'The very same object: nothing to restate.');
        self::assertSame(['min' => 1, 'max' => 60], $mapped->parameters);
    }

    public function testRangeCodeWithNonNumericParametersIsLeftAloneError(): void
    {
        $violation = new Violation('content.inputCables[0].voltage', 'value.out_of_range', 'm', ['min' => 'a', 'max' => 'b']);

        $mapped = new ImportViolationMapper()->map($violation);

        self::assertSame('content.inputCables[0].voltageTenths', $mapped->propertyPath);
        self::assertSame(['min' => 'a', 'max' => 'b'], $mapped->parameters);
    }
}
