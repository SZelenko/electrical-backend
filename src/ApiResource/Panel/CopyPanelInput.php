<?php

declare(strict_types=1);

namespace App\ApiResource\Panel;

use ApiPlatform\Metadata\ApiProperty;
use App\Panel\Content\PanelContent;

final readonly class CopyPanelInput
{
    /**
     * @param string $name    the new panel's name (same rules as creating a panel)
     * @param PanelContent $content the editor's current, possibly unsaved content (same shape as saving the content)
     */
    public function __construct(
        #[ApiProperty(required: true)]
        public string $name,
        #[ApiProperty(required: true)]
        public PanelContent $content,
    ) {}
}
