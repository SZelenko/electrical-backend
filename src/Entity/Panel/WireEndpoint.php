<?php

declare(strict_types=1);

namespace App\Entity\Panel;

/**
 * Value object: one end of a panel wire, referenced by ids (no entity relations). Exactly one of four shapes:
 * a pole terminal (element id + pole index + logical side), a terminal-block contact (block id + index + contact side),
 * a wire of an input/output cable (cable wire id) or a busbar feed (busbar id + feed index).
 *
 * Stored inside `panel_wire.params` via {@see toArray()} / {@see fromArray()}.
 */
final readonly class WireEndpoint
{
    private function __construct(
        public EndpointKind $kind,
        public ?string $elementId = null,
        public ?int $poleIndex = null,
        public ?TerminalSide $side = null,
        public ?string $terminalBlockId = null,
        public ?int $terminalIndex = null,
        public ?ContactSide $contactSide = null,
        public ?string $cableWireId = null,
        public ?string $busbarId = null,
        public ?int $feedIndex = null,
    ) {}

    public static function pole(string $elementId, int $poleIndex, TerminalSide $side): self
    {
        return new self(EndpointKind::Pole, elementId: $elementId, poleIndex: $poleIndex, side: $side);
    }

    public static function terminal(string $terminalBlockId, int $terminalIndex, ContactSide $contactSide): self
    {
        return new self(
            EndpointKind::Terminal,
            terminalBlockId: $terminalBlockId,
            terminalIndex: $terminalIndex,
            contactSide: $contactSide,
        );
    }

    public static function cableWire(string $cableWireId): self
    {
        return new self(EndpointKind::CableWire, cableWireId: $cableWireId);
    }

    public static function busbar(string $busbarId, int $feedIndex): self
    {
        return new self(EndpointKind::Busbar, busbarId: $busbarId, feedIndex: $feedIndex);
    }

    /**
     * @return array<string, int|string> only the keys of this kind, all non-null
     */
    public function toArray(): array
    {
        return match ($this->kind) {
            EndpointKind::Pole => [
                'kind' => $this->kind->value,
                'elementId' => self::need($this->elementId),
                'poleIndex' => self::need($this->poleIndex),
                'side' => self::need($this->side)->value,
            ],
            EndpointKind::Terminal => [
                'kind' => $this->kind->value,
                'terminalBlockId' => self::need($this->terminalBlockId),
                'terminalIndex' => self::need($this->terminalIndex),
                'contactSide' => self::need($this->contactSide)->value,
            ],
            EndpointKind::CableWire => [
                'kind' => $this->kind->value,
                'cableWireId' => self::need($this->cableWireId),
            ],
            EndpointKind::Busbar => [
                'kind' => $this->kind->value,
                'busbarId' => self::need($this->busbarId),
                'feedIndex' => self::need($this->feedIndex),
            ],
        };
    }

    /**
     * Strict reader of the stored shape.
     *
     * @throws \LogicException on any corrupt shape (missing/extra key, wrong type, unknown enum value)
     */
    public static function fromArray(mixed $data): self
    {
        if (!\is_array($data) || !\is_string($data['kind'] ?? null)) {
            throw new \LogicException('Corrupt wire endpoint: not an object with a kind.');
        }
        $kind = EndpointKind::tryFrom($data['kind'])
            ?? throw new \LogicException('Corrupt wire endpoint: unknown kind.');

        $expected = match ($kind) {
            EndpointKind::Pole => ['kind', 'elementId', 'poleIndex', 'side'],
            EndpointKind::Terminal => ['kind', 'terminalBlockId', 'terminalIndex', 'contactSide'],
            EndpointKind::CableWire => ['kind', 'cableWireId'],
            EndpointKind::Busbar => ['kind', 'busbarId', 'feedIndex'],
        };
        $keys = array_keys($data);
        sort($keys);
        $sorted = $expected;
        sort($sorted);
        if ($keys !== $sorted) {
            throw new \LogicException(\sprintf(
                'Corrupt wire endpoint: keys of a "%s" endpoint must be exactly %s.',
                $kind->value,
                implode(', ', $expected),
            ));
        }

        return match ($kind) {
            EndpointKind::Pole => self::pole(
                self::string($data['elementId']),
                self::int($data['poleIndex']),
                self::enum(TerminalSide::class, $data['side']),
            ),
            EndpointKind::Terminal => self::terminal(
                self::string($data['terminalBlockId']),
                self::int($data['terminalIndex']),
                self::enum(ContactSide::class, $data['contactSide']),
            ),
            EndpointKind::CableWire => self::cableWire(self::string($data['cableWireId'])),
            EndpointKind::Busbar => self::busbar(self::string($data['busbarId']), self::int($data['feedIndex'])),
        };
    }

    /**
     * @template T
     *
     * @param T|null $value
     *
     * @return T
     */
    private static function need(mixed $value): mixed
    {
        return $value ?? throw new \LogicException('Wire endpoint is missing a field of its kind.');
    }

    /**
     * @template T of \BackedEnum
     *
     * @param class-string<T> $enum
     *
     * @return T
     */
    private static function enum(string $enum, mixed $value): \BackedEnum
    {
        return (\is_string($value) ? $enum::tryFrom($value) : null)
            ?? throw new \LogicException('Corrupt wire endpoint: unknown enum value.');
    }

    private static function string(mixed $value): string
    {
        return \is_string($value) ? $value : throw new \LogicException('Corrupt wire endpoint: string expected.');
    }

    private static function int(mixed $value): int
    {
        return \is_int($value) ? $value : throw new \LogicException('Corrupt wire endpoint: integer expected.');
    }
}
