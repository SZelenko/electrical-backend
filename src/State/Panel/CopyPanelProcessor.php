<?php

declare(strict_types=1);

namespace App\State\Panel;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\ApiResource\Panel\CopyPanelInput;
use App\ApiResource\Panel\PanelResource;
use App\Panel\PanelRateLimiter;
use App\Panel\PanelService;

/** @implements ProcessorInterface<CopyPanelInput, PanelResource> */
final readonly class CopyPanelProcessor implements ProcessorInterface
{
    public function __construct(
        private PanelRequest $request,
        private PanelRateLimiter $limiter,
        private PanelService $panels,
        private PanelResourceFactory $resources,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): PanelResource
    {
        $owner = $this->request->owner();
        $this->limiter->checkSave($owner);

        return $this->resources->create(
            $this->panels->copy($owner, $this->request->panelId($uriVariables), $data->name, $data->content),
        );
    }
}
