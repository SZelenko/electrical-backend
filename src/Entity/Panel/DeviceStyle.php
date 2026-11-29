<?php

declare(strict_types=1);

namespace App\Entity\Panel;

/**
 * Style of a device (decides whether coil terminals exist; no effect on the short-circuit check); the string value is the wire format.
 * Adding a case requires a migration that updates the chk_element__style CHECK constraint.
 */
enum DeviceStyle: string
{
    case Breaker = 'breaker';
    case Rcd = 'rcd';
    case VoltageRelay = 'voltageRelay';
    case Rcbo = 'rcbo';
    case Switch = 'switch';
    case Contactor = 'contactor';
    case ImpulseRelay = 'impulseRelay';

    /** Whether the device has coil terminals A1/A2 (derived from the style, not stored). */
    public function hasCoil(): bool
    {
        return match ($this) {
            self::Contactor, self::ImpulseRelay => true,
            default => false,
        };
    }
}
