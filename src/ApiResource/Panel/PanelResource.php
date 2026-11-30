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
use ApiPlatform\OpenApi\Model\Parameter;
use ApiPlatform\OpenApi\Model\RequestBody;
use ApiPlatform\OpenApi\Model\Response as OpenApiResponse;
use App\Panel\Content\PanelContent;
use App\Panel\Content\ShortCircuitGroup;
use App\State\Panel\CopyPanelProcessor;
use App\State\Panel\CreatePanelProcessor;
use App\State\Panel\DeletePermanentlyProcessor;
use App\State\Panel\EmptyTrashProcessor;
use App\State\Panel\ExportPanelArchiveProcessor;
use App\State\Panel\ExportPanelFileProcessor;
use App\State\Panel\ExportPanelPdfProcessor;
use App\State\Panel\ImportPanelProcessor;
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
        new Get(
            uriTemplate: '/panels/export',
            outputFormats: ['zip' => ['application/zip'], 'json' => ['application/json'], 'jsonld' => ['application/ld+json']],
            output: false,
            read: false,
            write: true,
            processor: ExportPanelArchiveProcessor::class,
            openapi: new OpenApiOperation(
                tags: ['Panels'],
                summary: 'Exports all the caller\'s ACTIVE panels (trash excluded) as one ZIP of panel files.',
                description: 'One entry per panel at the archive root: exactly the bytes of the single export (`GET /panels/{id}/export`), named `<panel name>.json` '
                    . '(the name sanitised like the single export\'s file name, Cyrillic kept; UTF-8 entry names with the ZIP UTF-8 flag; a name equal to an earlier one ignoring case gets ` (2)`, ` (3)`, ... before `.json`). '
                    . 'Panels whose layout cannot be written as format 1 (`layoutVersion` other than 2) are skipped; their number is the `X-Panels-Skipped` header (always present, may be `0`; exposed through CORS). '
                    . 'No exportable panel (none, or all skipped) is 422 `export.nothing_to_export` (propertyPath ""). '
                    . '200 is `application/zip` with `Content-Disposition: attachment; filename="electrical-panels-<YYYY-MM-DD>.zip"` (UTC date), `Cache-Control: no-store`, `X-Content-Type-Options: nosniff`. '
                    . 'The archive is built in a temporary file and streamed; it is never stored. Own rate limit: 5 per minute per user (429 with `Retry-After`). The archive is built panel by panel with bounded memory.',
                responses: [
                    '200' => new OpenApiResponse(
                        'The ZIP archive of panel files.',
                        new \ArrayObject(['application/zip' => new MediaType(new \ArrayObject(['type' => 'string', 'format' => 'binary']))]),
                        new \ArrayObject([
                            'Content-Disposition' => ['description' => '`attachment; filename="electrical-panels-<YYYY-MM-DD>.zip"` (UTC date).', 'schema' => ['type' => 'string']],
                            'X-Panels-Skipped' => ['description' => 'Number of panels left out because their layout is not the one format 1 implies (0 when none).', 'schema' => ['type' => 'integer', 'minimum' => 0]],
                        ]),
                    ),
                    '401' => new OpenApiResponse('Missing, expired or invalid token.'),
                    '422' => new OpenApiResponse('`export.nothing_to_export` (`ViolationProblem`, propertyPath ""): no panel can be exported.'),
                    '429' => new OpenApiResponse('`rate_limited`; see `Retry-After`.'),
                ],
            ),
        ),
        new Get(
            uriTemplate: '/panels/{id}/export',
            requirements: ['id' => PanelResource::ID_PATTERN],
            outputFormats: ['json' => ['application/json'], 'jsonld' => ['application/ld+json']],
            output: false,
            read: false,
            write: true,
            processor: ExportPanelFileProcessor::class,
            openapi: new OpenApiOperation(
                tags: ['Panels'],
                summary: 'Exports the saved panel (active or trashed) as a file in the offline (Java) edition\'s format, version 1.',
                description: 'The file holds only the saved state. The optional query parameter `version` is the version the client expects: '
                    . 'when it differs from the stored one the response is 409 (`panel_version_conflict`, like the PDF export); without it the stored state is exported. '
                    . 'A panel whose layout is not the one format 1 implies (`layoutVersion` 2; i.e. a legacy `layoutVersion = 1` panel) is refused with 422 `export.layout_outdated` '
                    . '(propertyPath ""; open and save it in the editor first). A `version` that is not a non-negative integer is 422 `value.invalid_type` (propertyPath `version`). The file is always an active panel (no `trashedAt`), carries no `layoutVersion`, '
                    . 'and holds integers only (tenths of a mm / volt, hundredths of a Hz / mm²). 200 is `application/json` with '
                    . '`Content-Disposition: attachment; filename="<name>.json"; filename*=UTF-8\'\'<name>.json`. A state the format cannot hold is 422 `export.unrepresentable` (not reachable for saved panels).',
                parameters: [
                    new Parameter(
                        name: 'version',
                        in: 'query',
                        description: 'Optional: the panel version the client expects; a different stored version is 409.',
                        required: false,
                        schema: ['type' => 'integer', 'minimum' => 0],
                    ),
                ],
                responses: [
                    '200' => new OpenApiResponse(
                        'The panel file.',
                        new \ArrayObject(['application/json' => new MediaType(new \ArrayObject(['type' => 'object', 'description' => 'The panel exchange file (see the import request body).']))]),
                    ),
                    '401' => new OpenApiResponse('Missing, expired or invalid token.'),
                    '404' => new OpenApiResponse('The panel does not exist or belongs to someone else.'),
                    '409' => new OpenApiResponse('`panel_version_conflict`: the `version` parameter differs from the stored version (the current one is in the problem).'),
                    '422' => new OpenApiResponse('Validation failed (`ViolationProblem`): `export.layout_outdated`, `value.invalid_type` (`version`).'),
                    '429' => new OpenApiResponse('`rate_limited`; see `Retry-After`.'),
                ],
            ),
        ),
        new Post(
            uriTemplate: '/panels/import',
            status: 201,
            input: false,
            read: false,
            deserialize: false,
            processor: ImportPanelProcessor::class,
            openapi: new OpenApiOperation(
                tags: ['Panels'],
                summary: 'Creates a NEW panel from a panel file of the offline (Java) edition (format version 1), or NEW panels from a ZIP of such files.',
                description: '**Bulk import** (`Content-Type: application/zip` or `application/x-zip-compressed`, at most 50 MiB; larger is 413 `payload_too_large`, checked on `Content-Length` and on the bytes read): '
                    . 'the archive must be a valid ZIP using only STORE / DEFLATE entries (else 422 `import.invalid_archive`). Only regular-file entries ending in `.json` (case-insensitive) at any depth are considered; the entry\'s base name is the reported `file`; an entry with a path segment (other than `.`) that starts with `.` or equals `__MACOSX` is ignored. '
                    . 'More than 5000 records in the archive, or more than 500 `.json` entries: 422 `import.too_many_files` (`max`: 500); an entry above 6 MiB or more than 200 MiB in total, counted on the really decompressed bytes (not the headers): 422 `import.archive_too_large` (`max`: the violated limit in bytes); none: 422 `import.empty_archive`. '
                    . 'These archive-level checks run before anything is created. Then every entry is imported in archive order, each in its own transaction, exactly like a single file (same strict reading, name suffix incl. panels imported earlier from the same archive, new ids, validation, `Accept-Language`); '
                    . '**guards**: its own rate limit (3 archives per 10 minutes per user, not the saving limit), one archive import at a time per user and at most 2 at once across all users (429 `rate_limited` with `Retry-After`). A refused file does not stop the others. The response is **200** `application/json` '
                    . '`{imported, failed, results: [{file, status: "imported", panel: {id, name, version, shortCircuitCount}} | {file, status: "failed", violations: [{code, message, propertyPath, parameters}]}]}`; '
                    . 'the violations are those a single import returns in its 422, at most 20 per file (`violationCount` is the total). '
                    . 'A failure of one file never fails the request: a name taken by a concurrent create/rename is retried once, then reported as `import.name_conflict`; a database failure as `import.not_processed`. '
                    . 'No new file is started after about 90 seconds; the files not reached are reported as `import.not_processed` (import them again).'
                    . "\n\n**Single file** (`Content-Type: application/json`): "
                    . 'The body is the raw file (`Content-Type: application/json`, at most 6 MiB, nesting at most 32 levels; larger is 413 `payload_too_large`). It is read strictly: '
                    . 'unknown properties, duplicate keys, decimals and exponents, wrong types and unknown values are rejected. '
                    . 'The panel gets a new id, every content id is regenerated (references rewritten), `layoutVersion` 2; the content is validated like a save '
                    . '(violations: 422, nothing is created); short circuits are allowed and returned as `shortCircuits`. '
                    . 'A name taken by an active panel gets the suffix `(імпорт)` (`Accept-Language: en` → `(imported)`), then `(імпорт) 2`, ..., truncated to 100 characters. '
                    . 'Structure errors are 422 with one violation (`propertyPath` is the path in the file, e.g. `content.rails[0].id`): '
                    . '`import.invalid_json`, `import.unsupported_version`, `import.newer_version`, `import.invalid_type` (`expected`), `import.missing_property`, '
                    . '`import.unknown_property` (a long member name is cut to 60 characters in the path), `import.invalid_number`, `import.invalid_value`; a name or content error uses the usual codes (`name.*`, `rails.too_many`, ...). '
                    . 'Content violations are stated in the FILE\'s terms: `propertyPath` uses the file keys and `min`/`max` the file units, i.e. '
                    . '`content.inputCables[i].voltageTenths` (tenths of a V), `.frequencyHundredths` (hundredths of a Hz), `.crossSectionHundredths` (hundredths of a mm²), '
                    . '`content.rails[i].spacingTenths` (tenths of a mm) and `content.wires[i].bends[k].x|y` (tenths of a mm); all other paths are identical in both models. '
                    . 'A name taken by a concurrent create/rename while importing is 409 `panel_name_conflict`. '
                    . 'The file `id`, `createdAt`, `updatedAt` and `trashedAt` are validated but not used.',
                requestBody: new RequestBody(
                    description: 'The panel file (`application/json`), or a ZIP archive of panel files (`application/zip` / `application/x-zip-compressed`, bulk import).',
                    content: new \ArrayObject(['application/zip' => new MediaType(new \ArrayObject(['type' => 'string', 'format' => 'binary', 'description' => 'A ZIP archive of panel files (bulk import, at most 50 MiB).'])), 'application/json' => new MediaType(new \ArrayObject([
                        'type' => 'object',
                        'required' => ['formatVersion', 'id', 'name', 'createdAt', 'updatedAt', 'content'],
                        'properties' => [
                            'formatVersion' => ['type' => 'integer', 'enum' => [1]],
                            'id' => ['type' => 'string', 'description' => 'Ignored.'],
                            'name' => ['type' => 'string'],
                            'createdAt' => ['type' => 'string', 'description' => 'UTC ISO-8601, whole seconds, e.g. 2026-11-29T10:15:30Z. Ignored.'],
                            'updatedAt' => ['type' => 'string', 'description' => 'Same format. Ignored.'],
                            'trashedAt' => ['type' => 'string', 'description' => 'Optional, same format. Ignored (the panel is created active).'],
                            'content' => ['type' => 'object', 'description' => 'Panel content as in the offline edition (no `layoutVersion`; integer-scaled numbers).'],
                        ],
                        'additionalProperties' => false,
                    ]))]),
                    required: true,
                ),
                responses: [
                    '200' => new OpenApiResponse(
                        'Bulk import (ZIP): the per-file report.',
                        new \ArrayObject(['application/json' => new MediaType(new \ArrayObject([
                            'type' => 'object',
                            'required' => ['imported', 'failed', 'results'],
                            'properties' => [
                                'imported' => ['type' => 'integer'],
                                'failed' => ['type' => 'integer'],
                                'results' => ['type' => 'array', 'items' => ['oneOf' => [
                                    [
                                        'type' => 'object',
                                        'required' => ['file', 'status', 'panel'],
                                        'properties' => [
                                            'file' => ['type' => 'string'],
                                            'status' => ['type' => 'string', 'enum' => ['imported']],
                                            'panel' => [
                                                'type' => 'object',
                                                'required' => ['id', 'name', 'version', 'shortCircuitCount'],
                                                'properties' => [
                                                    'id' => ['type' => 'string', 'format' => 'uuid'],
                                                    'name' => ['type' => 'string'],
                                                    'version' => ['type' => 'integer'],
                                                    'shortCircuitCount' => ['type' => 'integer', 'minimum' => 0],
                                                ],
                                            ],
                                        ],
                                    ],
                                    [
                                        'type' => 'object',
                                        'required' => ['file', 'status', 'violationCount', 'violations'],
                                        'properties' => [
                                            'file' => ['type' => 'string'],
                                            'status' => ['type' => 'string', 'enum' => ['failed']],
                                            'violationCount' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The total number of violations; `violations` holds the first 20.'],
                                            'violations' => ['type' => 'array', 'maxItems' => 20, 'items' => [
                                                'type' => 'object',
                                                'required' => ['code', 'message', 'propertyPath', 'parameters'],
                                                'properties' => [
                                                    'code' => ['type' => 'string'],
                                                    'message' => ['type' => 'string'],
                                                    'propertyPath' => ['type' => 'string'],
                                                    'parameters' => ['type' => 'object'],
                                                    'id' => ['type' => 'string', 'description' => 'The id of the offending item, when it has one.'],
                                                ],
                                            ]],
                                        ],
                                    ],
                                ]]],
                            ],
                        ]))]),
                    ),
                    '201' => new OpenApiResponse('Single file: the created panel with its content and short-circuit warnings.'),
                    '401' => new OpenApiResponse('Missing, expired or invalid token.'),
                    '409' => new OpenApiResponse('Single file: `panel_name_conflict`: the name was taken by a concurrent request; retry the import.'),
                    '413' => new OpenApiResponse('`payload_too_large`: a JSON file is larger than 6 MiB, an archive larger than 50 MiB.'),
                    '415' => new OpenApiResponse('The body is neither `application/json` nor `application/zip`.'),
                    '422' => new OpenApiResponse('The file is malformed or invalid, or the archive is refused as a whole (`ViolationProblem`): `import.invalid_archive`, `import.too_many_files` (`max`), `import.archive_too_large` (`max`), `import.empty_archive`.'),
                    '429' => new OpenApiResponse('`rate_limited`; see `Retry-After` (single file: saving limit; archive: the archive limit, another archive import of the user running, or no free global slot).'),
                ],
            ),
        ),
        new Post(
            uriTemplate: '/panels/{id}/copy',
            requirements: ['id' => PanelResource::ID_PATTERN],
            status: 201,
            inputFormats: ['json' => ['application/json'], 'jsonld' => ['application/ld+json']],
            input: CopyPanelInput::class,
            collectDenormalizationErrors: true,
            read: false,
            processor: CopyPanelProcessor::class,
            openapi: new OpenApiOperation(
                tags: ['Panels'],
                summary: 'Save as: creates a NEW panel with the given name from the editor\'s current (possibly unsaved) content of an active panel.',
                description: 'Body `{name, content}` (`content` as in `PUT /panels/{id}/content`, no `version`). The source panel must be an active panel of the caller (404 otherwise, also when trashed; checked before the body is validated). '
                    . 'The name follows the create rules (`name.*` 422; taken by an active panel: 409 `panel_name_conflict`). The content is validated like a save (422, violation paths and ids refer to the SUBMITTED content); '
                    . '`layoutVersion` must be the current one (2): a lower value is 422 `layout_version.downgrade` (a copy is a new panel on the current layout). Then every content id is regenerated (they are global keys). Nothing is persisted on any error. The source panel is not changed. Same rate limit as saving (429). '
                    . '201 is the new panel (version 2, the submitted `layoutVersion`) with its content and short-circuit warnings.',
                responses: [
                    '201' => new OpenApiResponse('The new panel with its content and short-circuit warnings.'),
                    '401' => new OpenApiResponse('Missing, expired or invalid token.'),
                    '403' => new OpenApiResponse('Request origin or account not allowed.'),
                    '404' => new OpenApiResponse('The source panel does not exist, belongs to someone else or is trashed.'),
                    '409' => new OpenApiResponse('`panel_name_conflict`: the name is taken by an active panel (or by a concurrent request).'),
                    '413' => new OpenApiResponse('`payload_too_large`: the request body is larger than 6 MiB.'),
                    '422' => new OpenApiResponse('Validation failed (`ViolationProblem`): `name.*`, content violations (paths and ids of the submitted content), `layout_version.downgrade`; a body of the wrong shape or type is `value.invalid_type`.'),
                    '429' => new OpenApiResponse('`rate_limited`; see `Retry-After`.'),
                ],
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
            uriTemplate: '/panels/trash',
            status: 200,
            output: false,
            read: false,
            deserialize: false,
            processor: EmptyTrashProcessor::class,
            openapi: new OpenApiOperation(
                tags: ['Panels'],
                summary: 'Empties the trash: permanently deletes all of the caller\'s trashed panels.',
                description: 'Active panels are untouched. An empty trash is not an error. Deleted in batches of 100 (each batch is atomic; a failure midway leaves the rest in the trash, repeat the call). A time budget of about 20 seconds stops between batches: `remaining: true` means trashed panels may be left, call again. Same rate limit as saving (429 with `Retry-After`).',
                responses: [
                    '200' => new OpenApiResponse(
                        'The number of permanently deleted panels and whether more may remain.',
                        new \ArrayObject(['application/json' => new MediaType(new \ArrayObject([
                            'type' => 'object',
                            'required' => ['deleted', 'remaining'],
                            'properties' => [
                                'deleted' => ['type' => 'integer', 'minimum' => 0],
                                'remaining' => ['type' => 'boolean', 'description' => 'True when the time budget stopped the deletion and trashed panels may be left.'],
                            ],
                        ]))]),
                    ),
                    '401' => new OpenApiResponse('Missing, expired or invalid token.'),
                    '429' => new OpenApiResponse('`rate_limited`; see `Retry-After`.'),
                ],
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
