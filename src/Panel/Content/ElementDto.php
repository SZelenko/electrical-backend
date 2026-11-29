<?php

declare(strict_types=1);

namespace App\Panel\Content;

use ApiPlatform\Metadata\ApiProperty;
use App\Entity\Panel\AccessoryType;
use App\Entity\Panel\AtsState;
use App\Entity\Panel\DeviceStyle;
use App\Entity\Panel\ElementKind;

/**
 * A device (`on` and `poles` set, `state` null, `style` set), an ATS (`state` set, `style` null,
 * `on` and `poles` null; `phases` 1 or 3: 4 inputs and 2 outputs, or 8 and 4) or an accessory (`accessoryType` set,
 * `phases` set for spd/lamp; `on`, `poles`, `state` and `style` null). All fields are always
 * present in responses; the ones that do not apply are null.
 */
final readonly class ElementDto
{
    /**
     * @param string             $label   at most 16 characters
     * @param string             $marking at most 6 characters
     * @param list<PoleDto>|null $poles   device: 1 to 4 x widthModules poles, the array index is the pole index; ATS and accessory: null
     */
    public function __construct(
        #[ApiProperty(required: true)]
        public ElementKind $kind,
        #[ApiProperty(required: true)]
        public string $id,
        #[ApiProperty(required: true)]
        public int $offsetModules,
        #[ApiProperty(required: true)]
        public int $widthModules,
        #[ApiProperty(required: true)]
        public string $label,
        #[ApiProperty(required: true)]
        public string $marking,
        #[ApiProperty(required: true)]
        public bool $sidesSwapped,
        #[ApiProperty(required: true)]
        public ?bool $on,
        #[ApiProperty(required: true)]
        public ?array $poles,
        #[ApiProperty(required: true)]
        public ?AtsState $state,
        #[ApiProperty(required: true)]
        public ?DeviceStyle $style,
        #[ApiProperty(description: 'Accessory only; null for a device and an ATS. Optional in requests (default null).')]
        public ?AccessoryType $accessoryType = null,
        #[ApiProperty(
            description: 'Accessory spd and lamp: 1 or 3. ATS: 1 or 3, optional in requests (null or absent = 1), always set in responses. Null for a socket and a device. Optional in requests (default null).',
            openapiContext: ['type' => ['integer', 'null'], 'enum' => [1, 3, null]],
        )]
        public ?int $phases = null,
    ) {}
}
