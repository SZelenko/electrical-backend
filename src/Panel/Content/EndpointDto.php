<?php

declare(strict_types=1);

namespace App\Panel\Content;

use ApiPlatform\Metadata\ApiProperty;
use App\Entity\Panel\ContactSide;
use App\Entity\Panel\EndpointKind;
use App\Entity\Panel\TerminalSide;

/**
 * One end of a panel wire, a union discriminated by `kind`:
 * `pole` = elementId + poleIndex + side (devices, ATS and accessories; ATS poleIndex is a role index: 1-phase inputs 0..3 and outputs 0..1, 3-phase inputs 0..7 and outputs 0..3; side `coil` = A1 (0) / A2 (1) of a contactor or impulse relay; accessories: poleIndex is the role index 0=L/L1, 1=L2, 2=L3, 3=N, 4=PE);
 * `terminal` = terminalBlockId + terminalIndex + contactSide (top/bottom on a terminal-row block,
 * left/right on a rail block); `cableWire` = cableWireId; `busbar` = busbarId + feedIndex (role: 0 = L/L1, 1 = N, 2 = L2, 3 = L3; allowed roles per busbar type: L [0], LN [0, 1], L3 [0, 2, 3], L3N [0, 2, 3, 1]). Fields of the other kinds must be absent or null.
 */
final readonly class EndpointDto
{
    public function __construct(
        #[ApiProperty(required: true)]
        public EndpointKind $kind,
        public ?string $elementId = null,
        public ?int $poleIndex = null,
        public ?TerminalSide $side = null,
        public ?string $terminalBlockId = null,
        public ?int $terminalIndex = null,
        public ?string $cableWireId = null,
        public ?ContactSide $contactSide = null,
        public ?string $busbarId = null,
        public ?int $feedIndex = null,
    ) {}

    /** The same endpoint without the drawing-only contact side. */
    public function withoutContactSide(): self
    {
        return new self(
            $this->kind,
            $this->elementId,
            $this->poleIndex,
            $this->side,
            $this->terminalBlockId,
            $this->terminalIndex,
            $this->cableWireId,
            null,
            $this->busbarId,
            $this->feedIndex,
        );
    }

    /** Stable identity of the electrical node this endpoint denotes (the contact side is not part of it). */
    public function key(): string
    {
        return match ($this->kind) {
            EndpointKind::Pole => 'p:' . $this->elementId . ':' . $this->poleIndex . ':' . $this->side?->value,
            EndpointKind::Terminal => 't:' . $this->terminalBlockId . ':' . $this->terminalIndex,
            EndpointKind::CableWire => 'w:' . $this->cableWireId,
            EndpointKind::Busbar => 'b:' . $this->busbarId . ':' . $this->feedIndex,
        };
    }
}
