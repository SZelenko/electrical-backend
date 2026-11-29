<?php

declare(strict_types=1);

namespace App\Entity\Panel;

/** Busbar type; the string value is the wire format and the stored value. */
enum BusbarType: string
{
    case L = 'L';
    case LN = 'LN';
    case L3 = 'L3';
    case L3N = 'L3N';

    /**
     * Feed role indexes (0 = L/L1, 1 = N, 2 = L2, 3 = L3) in drawing order, left to right.
     *
     * @return non-empty-list<int>
     */
    public function feeds(): array
    {
        return match ($this) {
            self::L => [0],
            self::LN => [0, 1],
            self::L3 => [0, 2, 3],
            self::L3N => [0, 2, 3, 1],
        };
    }

    /**
     * Phase feed roles (L1, L2, L3) in rotation order, for the three-phase types.
     *
     * @return list<int>
     */
    public function phaseFeeds(): array
    {
        return [0, 2, 3];
    }

    /** True for the three-phase types, whose devices are re-phased per device (see the panel-domain skill). */
    public function rotates(): bool
    {
        return match ($this) {
            self::L, self::LN => false,
            self::L3, self::L3N => true,
        };
    }

    /** True when the type has a neutral feed (role 1). */
    public function hasNeutral(): bool
    {
        return \in_array(1, $this->feeds(), true);
    }
}
