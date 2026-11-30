<?php

declare(strict_types=1);

namespace App\Panel\Exchange;

use App\Panel\Violation;

/**
 * Restates a content violation found on an imported file in the FILE's terms: the web model keeps
 * decimals (`voltage`, `frequency`, `crossSection`, `spacingMm`, bend `x`/`y`), the file keeps integers in
 * scaled units (`voltageTenths`, `frequencyHundredths`, `crossSectionHundredths`, `spacingTenths`, bend
 * `x`/`y` in tenths of a mm). For those keys the path is renamed and the `min` / `max` parameters (and the
 * message) are scaled to the file's units; every other violation is returned unchanged.
 */
final readonly class ImportViolationMapper
{
    /** @var list<array{pattern: string, key: ?string, scale: int}> */
    private const array RULES = [
        ['pattern' => '#^(content\.inputCables\[\d+\]\.)voltage$#', 'key' => 'voltageTenths', 'scale' => 10],
        ['pattern' => '#^(content\.inputCables\[\d+\]\.)frequency$#', 'key' => 'frequencyHundredths', 'scale' => 100],
        ['pattern' => '#^(content\.inputCables\[\d+\]\.)crossSection$#', 'key' => 'crossSectionHundredths', 'scale' => 100],
        ['pattern' => '#^(content\.rails\[\d+\]\.)spacingMm$#', 'key' => 'spacingTenths', 'scale' => 10],
        ['pattern' => '#^(content\.wires\[\d+\]\.bends\[\d+\]\.)[xy]$#', 'key' => null, 'scale' => 10],
    ];

    public function map(Violation $violation): Violation
    {
        foreach (self::RULES as $rule) {
            if (1 !== preg_match($rule['pattern'], $violation->propertyPath, $m)) {
                continue;
            }
            $path = null === $rule['key'] ? $violation->propertyPath : $m[1] . $rule['key'];

            return $this->scaled($violation, $path, $rule['scale']);
        }

        return $violation;
    }

    private function scaled(Violation $violation, string $path, int $scale): Violation
    {
        $parameters = $violation->parameters;
        $message = $violation->message;
        if (isset($parameters['min'], $parameters['max']) && is_numeric($parameters['min']) && is_numeric($parameters['max'])) {
            $min = (int) round((float) $parameters['min'] * $scale);
            $max = (int) round((float) $parameters['max'] * $scale);
            $parameters['min'] = $min;
            $parameters['max'] = $max;
            $message = 'value.out_of_range_above_min' === $violation->code
                ? \sprintf('Must be greater than %d and at most %d.', $min, $max)
                : \sprintf('Must be at least %d and at most %d.', $min, $max);
        }

        return new Violation($path, $violation->code, $message, $parameters, $violation->id);
    }
}
