<?php

declare(strict_types=1);

namespace App\State\Panel;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Panel\PanelRateLimiter;
use App\Panel\PanelService;
use Symfony\Component\HttpFoundation\JsonResponse;

/** @implements ProcessorInterface<mixed, JsonResponse> */
final readonly class EmptyTrashProcessor implements ProcessorInterface
{
    public function __construct(
        private PanelRequest $request,
        private PanelRateLimiter $limiter,
        private PanelService $panels,
    ) {}

    public function process(mixed $data, Operation $operation, array $uriVariables = [], array $context = []): JsonResponse
    {
        $owner = $this->request->owner();
        $this->limiter->checkSave($owner);
        $result = $this->panels->emptyTrash($owner);

        return new JsonResponse(['deleted' => $result->deleted, 'remaining' => $result->remaining]);
    }
}
