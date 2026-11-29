<?php

declare(strict_types=1);

namespace App\Panel;

use App\Entity\Panel\AccessoryType;
use App\Entity\Panel\ElementKind;
use App\Panel\Content\ElementDto;

/**
 * The terminals an element offers to wires (validation helper). Devices and an ATS have contiguous
 * input/output index ranges (`inputs`/`outputs` counts) plus an optional coil (A1/A2); an accessory
 * has explicit role-index sets per side (see {@see AccessoryType::terminals()}).
 */
final readonly class ElementTerminals
{
    public const int ATS_INPUTS = 4;
    public const int ATS_OUTPUTS = 2;
    public const int ATS_INPUTS_3P = 8;
    public const int ATS_OUTPUTS_3P = 4;

    /** Role indexes accepted when the accessory itself is invalid (only the element violation is reported). */
    private const array ANY_ROLE = [0, 1, 2, 3, 4];

    /**
     * @param array{input: list<int>, output: list<int>}|null $accessory role indexes per side,
     *                                                         null for contiguous kinds
     */
    private function __construct(
        public int $inputs,
        public int $outputs,
        public bool $coil,
        public ?array $accessory,
    ) {}

    public static function of(ElementDto $element): self
    {
        return match ($element->kind) {
            // An invalid `phases` is reported on the element itself; it gets the 3-phase ranges so no extra terminal violation appears.
            ElementKind::Ats => 1 === ($element->phases ?? 1)
                ? new self(self::ATS_INPUTS, self::ATS_OUTPUTS, false, null)
                : new self(self::ATS_INPUTS_3P, self::ATS_OUTPUTS_3P, false, null),
            ElementKind::Device => new self(
                \count($element->poles ?? []),
                \count($element->poles ?? []),
                true === $element->style?->hasCoil(),
                null,
            ),
            ElementKind::Accessory => new self(0, 0, false, self::accessoryTerminals($element)),
        };
    }

    /**
     * @return array{input: list<int>, output: list<int>}
     */
    private static function accessoryTerminals(ElementDto $element): array
    {
        $type = $element->accessoryType;
        if (null === $type || ($type->hasPhases() && 1 !== $element->phases && 3 !== $element->phases)) {
            // Invalid accessory: the element violation is reported, no extra terminal violations.
            return ['input' => self::ANY_ROLE, 'output' => self::ANY_ROLE];
        }

        return $type->terminals($element->phases);
    }
}
