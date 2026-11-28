<?php

declare(strict_types=1);

namespace App\ApiResource\Panel;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\OpenApi\Model\MediaType;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Response as OpenApiResponse;
use App\Panel\Content\PanelContent;
use App\Panel\Content\ShortCircuitGroup;
use App\State\Panel\CreatePanelProcessor;
use App\State\Panel\DeletePermanentlyProcessor;
use App\State\Panel\ExportPanelPdfProcessor;
use App\State\Panel\MoveToTrashProcessor;
use App\State\Panel\PanelCollectionProvider;
use App\State\Panel\PanelProvider;
use App\State\Panel\RenamePanelProcessor;
use App\State\Panel\RestorePanelProcessor;
use App\State\Panel\SavePanelContentProcessor;

/**
 * A panel with its whole content tree; the response of every panel operation except the lists
 * (which return PanelListItem) and the deletes. All operations are owner-scoped: a foreign panel
 * is 404. JSON-LD is the default format so that collections carry `totalItems`.
 */
#[ApiResource(
    shortName: 'Panel',
    formats: ['jsonld', 'json'],
    security: "is_granted('ROLE_USER')",
    normalizationContext: ['skip_null_values' => false],
    operations: [
        new GetCollection(
            uriTemplate: '/panels',
            output: PanelListItem::class,
            provider: PanelCollectionProvider::class,
            paginationItemsPerPage: 30,
            paginationMaximumItemsPerPage: 100,
            paginationClientItemsPerPage: true,
            openapi: new OpenApiOperation(
                tags: ['Panels'],
                summary: 'Lists the current user\'s active panels, most recently updated first.',
            ),
        ),
        new GetCollection(
            uriTemplate: '/panels/trash',
            output: PanelListItem::class,
            provider: PanelCollectionProvider::class,
            paginationItemsPerPage: 30,
            paginationMaximumItemsPerPage: 100,
            paginationClientItemsPerPage: true,
            extraProperties: ['trashed' => true],
            openapi: new OpenApiOperation(
                tags: ['Panels'],
                summary: 'Lists the current user\'s trashed panels, most recently deleted first.',
            ),
        ),
        new Post(
            uriTemplate: '/panels',
            status: 201,
            inputFormats: ['json' => ['application/json'], 'jsonld' => ['application/ld+json']],
            input: CreatePanelInput::class,
            collectDenormalizationErrors: true,
            read: false,
            processor: CreatePanelProcessor::class,
            openapi: new OpenApiOperation(
                tags: ['Panels'],
                summary: 'Creates a panel with one default input cable (2 wires: brown and blue, 230 V, 50 Hz, 4 mm²).',
            ),
        ),
        new Get(
            uriTemplate: '/panels/{id}',
            requirements: ['id' => PanelResource::ID_PATTERN],
            provider: PanelProvider::class,
            openapi: new OpenApiOperation(
                tags: ['Panels'],
                summary: 'Returns an active or trashed panel with its content and short-circuit warnings.',
            ),
        ),
        new Patch(
            uriTemplate: '/panels/{id}',
            requirements: ['id' => PanelResource::ID_PATTERN],
            inputFormats: ['json' => ['application/merge-patch+json']],
            input: RenamePanelInput::class,
            collectDenormalizationErrors: true,
            read: false,
            processor: RenamePanelProcessor::class,
            openapi: new OpenApiOperation(tags: ['Panels'], summary: 'Renames an active or trashed panel.'),
        ),
        new Put(
            uriTemplate: '/panels/{id}/content',
            requirements: ['id' => PanelResource::ID_PATTERN],
            inputFormats: ['json' => ['application/json'], 'jsonld' => ['application/ld+json']],
            input: SavePanelContentInput::class,
            collectDenormalizationErrors: true,
            read: false,
            processor: SavePanelContentProcessor::class,
            openapi: new OpenApiOperation(
                tags: ['Panels'],
                summary: 'Replaces the whole content of an active panel; a stale version gets 409.',
            ),
        ),
        new Post(
            uriTemplate: '/panels/{id}/pdf',
            requirements: ['id' => PanelResource::ID_PATTERN],
            status: 200,
            inputFormats: ['json' => ['application/json'], 'jsonld' => ['application/ld+json']],
            outputFormats: ['pdf' => ['application/pdf'], 'json' => ['application/json'], 'jsonld' => ['application/ld+json']],
            input: ExportPdfInput::class,
            output: false,
            collectDenormalizationErrors: true,
            read: false,
            processor: ExportPanelPdfProcessor::class,
            openapi: new OpenApiOperation(
                tags: ['Panels'],
                summary: 'Exports the saved panel (active or trashed) as a PDF: page 1 the schematic, then the table. Nothing is stored.',
                description: 'Only the saved panel can be exported: `version` must equal the stored version (409) and the panel must use layout version 2 (422 `pdf.layout_outdated`). '
                    . 'The panel name, the date and the short-circuit count in the footer come from the server. `svg` is sanitized (422 `pdf.svg_invalid`, `pdf.svg_too_large`). '
                    . 'Limits: body 6 MiB (413), svg 5 MiB, table 50 sections / 2000 rows / 10 cells per row / 500 characters per cell / 200000 in total, `timeZone` an IANA zone. '
                    . '10 exports per minute and one at a time per user (429 with `Retry-After`). A renderer failure is 502 `pdf_render_failed` (`code`: `pdf.render_failed`).',
                responses: [
                    '200' => new OpenApiResponse(
                        'The PDF; `Content-Disposition: attachment` with the panel name as the file name.',
                        new \ArrayObject(['application/pdf' => new MediaType(new \ArrayObject(['type' => 'string', 'format' => 'binary']))]),
                    ),
                    '401' => new OpenApiResponse('Missing, expired or invalid token.'),
                    '403' => new OpenApiResponse('Request origin or account not allowed.'),
                    '404' => new OpenApiResponse('The panel does not exist or belongs to someone else.'),
                    '409' => new OpenApiResponse('`panel_version_conflict`: `version` is not the stored version; `currentVersion` is returned.'),
                    '413' => new OpenApiResponse('`payload_too_large`: the request body is larger than 6 MiB.'),
                    '422' => new OpenApiResponse('Validation failed (`ViolationProblem`).'),
                    '429' => new OpenApiResponse('`rate_limited`: too many exports or one already running; see `Retry-After`.'),
                    '502' => new OpenApiResponse(
                        '`pdf_render_failed` (`code`: `pdf.render_failed`): the PDF renderer failed; no details.',
                        new \ArrayObject(['application/problem+json' => new MediaType(new \ArrayObject([
                            'type' => 'object',
                            'required' => ['type', 'title', 'status', 'detail', 'code'],
                            'properties' => [
                                'type' => ['type' => 'string', 'example' => 'pdf_render_failed'],
                                'title' => ['type' => 'string'],
                                'status' => ['type' => 'integer', 'example' => 502],
                                'detail' => ['type' => 'string'],
                                'code' => ['type' => 'string', 'example' => 'pdf.render_failed'],
                            ],
                        ]))]),
                    ),
                ],
            ),
        ),
        new Delete(
            uriTemplate: '/panels/{id}',
            requirements: ['id' => PanelResource::ID_PATTERN],
            status: 204,
            output: false,
            read: false,
            deserialize: false,
            processor: MoveToTrashProcessor::class,
            openapi: new OpenApiOperation(tags: ['Panels'], summary: 'Moves an active panel to the trash.'),
        ),
        new Post(
            uriTemplate: '/panels/{id}/restore',
            requirements: ['id' => PanelResource::ID_PATTERN],
            status: 200,
            input: false,
            read: false,
            deserialize: false,
            processor: RestorePanelProcessor::class,
            openapi: new OpenApiOperation(
                tags: ['Panels'],
                summary: 'Restores a trashed panel; 409 if its name is taken by an active panel.',
            ),
        ),
        new Delete(
            uriTemplate: '/panels/{id}/permanent',
            requirements: ['id' => PanelResource::ID_PATTERN],
            status: 204,
            output: false,
            read: false,
            deserialize: false,
            processor: DeletePermanentlyProcessor::class,
            openapi: new OpenApiOperation(tags: ['Panels'], summary: 'Permanently deletes a trashed panel.'),
        ),
    ],
)]
final readonly class PanelResource
{
    public const string ID_PATTERN = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[89abAB][0-9a-fA-F]{3}-[0-9a-fA-F]{12}';

    /** @param list<ShortCircuitGroup> $shortCircuits warnings only; a panel with short circuits is still saved */
    public function __construct(
        #[ApiProperty(identifier: true, required: true)]
        public string $id,
        #[ApiProperty(required: true)]
        public string $name,
        #[ApiProperty(required: true)]
        public int $version,
        #[ApiProperty(required: true)]
        public \DateTimeImmutable $createdAt,
        #[ApiProperty(required: true)]
        public \DateTimeImmutable $updatedAt,
        #[ApiProperty(required: true)]
        public ?\DateTimeImmutable $deletedAt,
        #[ApiProperty(genId: false, required: true)]
        public PanelContent $content,
        #[ApiProperty(genId: false, required: true)]
        public array $shortCircuits,
    ) {}
}
