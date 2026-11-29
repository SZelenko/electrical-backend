<?php

declare(strict_types=1);

namespace App\Entity\Panel;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

/**
 * A wire drawn in the panel: one row with `id`, `panel`, `position` (draw order) and a JSONB `params` column:
 *
 *     {"colour": "brown", "crossSection": "2.5", "start": {...}, "end": {...}, "bends": [{"x": 256.3, "y": 222.0}]}
 *
 * All wire keys are always present, no key is null. `colour` is a WireColour value, `crossSection` a WireCrossSection
 * value (string), bends are floats rounded to one decimal. An endpoint holds exactly the keys of its kind (see
 * WireEndpoint::toArray()): pole {kind, elementId, poleIndex, side}, terminal {kind, terminalBlockId, terminalIndex,
 * contactSide}, cableWire {kind, cableWireId}, busbar {kind, busbarId, feedIndex}.
 *
 * The database CHECK `chk_panel_wire__params_shape` guarantees: params is an object, start/end are objects,
 * bends is an array of at most 50 items.
 *
 * Endpoint references are NOT enforced by foreign keys any more. This is safe only because the panel content is always
 * replaced as a whole (deleteContent + reinsert in one transaction) and deleting a panel cascades through panel_id.
 * Any future partial-delete path (deleting one element, block, busbar or cable) must handle the wires that
 * reference it.
 */
#[ORM\Entity]
#[ORM\Table(name: 'panel_wire')]
#[ORM\UniqueConstraint(name: 'uniq_panel_wire__panel_position', fields: ['panel', 'position'])]
class PanelWire
{
    /**
     * The same limit is hard-coded in the DB CHECK chk_panel_wire__params_shape (migration Version20261129200000).
     * Both must change together via a new migration, otherwise more bends would pass the validator and hit the
     * CHECK as a 500.
     */
    public const int MAX_BENDS = 50;
    public const int BEND_SCALE = 1;
    public const float BEND_MAX_COORDINATE_MM = 99999.9;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME)]
    public private(set) Uuid $id;

    #[ORM\ManyToOne(targetEntity: Panel::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    public private(set) Panel $panel;

    /** Draw order. */
    #[ORM\Column]
    public private(set) int $position;

    /** @var array<string, mixed> */
    #[ORM\Column(type: Types::JSONB)]
    private array $params;

    /**
     * @param list<array{x: float, y: float}> $bends
     */
    public function __construct(
        Uuid $id,
        Panel $panel,
        int $position,
        WireColour $colour,
        WireCrossSection $crossSection,
        WireEndpoint $start,
        WireEndpoint $end,
        array $bends = [],
    ) {
        if (\count($bends) > self::MAX_BENDS) {
            throw new \InvalidArgumentException(\sprintf('A wire has at most %d bends.', self::MAX_BENDS));
        }
        $this->id = $id;
        $this->panel = $panel;
        $this->position = $position;
        $this->params = [
            'colour' => $colour->value,
            'crossSection' => $crossSection->value,
            'start' => $start->toArray(),
            'end' => $end->toArray(),
            'bends' => array_map(
                static fn(array $bend): array => [
                    'x' => round($bend['x'], self::BEND_SCALE),
                    'y' => round($bend['y'], self::BEND_SCALE),
                ],
                $bends,
            ),
        ];
    }

    public function colour(): WireColour
    {
        $value = $this->params['colour'] ?? null;

        return (\is_string($value) ? WireColour::tryFrom($value) : null)
            ?? throw new \LogicException('Corrupt wire params: unknown colour.');
    }

    public function crossSection(): WireCrossSection
    {
        $value = $this->params['crossSection'] ?? null;

        return (\is_string($value) ? WireCrossSection::tryFrom($value) : null)
            ?? throw new \LogicException('Corrupt wire params: unknown crossSection.');
    }

    public function start(): WireEndpoint
    {
        return WireEndpoint::fromArray($this->params['start'] ?? null);
    }

    public function end(): WireEndpoint
    {
        return WireEndpoint::fromArray($this->params['end'] ?? null);
    }

    /**
     * @return list<array{x: float, y: float}>
     */
    public function bends(): array
    {
        $bends = $this->params['bends'] ?? null;
        if (!\is_array($bends)) {
            throw new \LogicException('Corrupt wire params: bends.');
        }
        $result = [];
        foreach ($bends as $bend) {
            if (!\is_array($bend) || !self::isNumber($bend['x'] ?? null) || !self::isNumber($bend['y'] ?? null)) {
                throw new \LogicException('Corrupt wire params: bend.');
            }
            $result[] = ['x' => (float) $bend['x'], 'y' => (float) $bend['y']];
        }

        return $result;
    }

    /** @phpstan-assert-if-true int|float $value */
    private static function isNumber(mixed $value): bool
    {
        return \is_int($value) || \is_float($value);
    }
}
