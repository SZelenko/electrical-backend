<?php

declare(strict_types=1);

namespace App\Tests\Functional\Panel\Exchange;

use ApiPlatform\Test\ApiTestCase;
use App\Tests\Support\PanelFileDoc;
use PHPUnit\Framework\Attributes\DataProvider;

/** The OpenAPI document describes the panel file import and export. */
final class ExchangeOpenApiTest extends ApiTestCase
{
    protected static ?bool $alwaysBootKernel = false;

    private function operation(string $path, string $method): PanelFileDoc
    {
        $response = static::createClient()->request('GET', '/api/v1/docs', ['headers' => ['Accept' => 'application/vnd.openapi+json']]);
        self::assertResponseStatusCodeSame(200);

        return PanelFileDoc::of($response->toArray())->at('paths')->at($path)->at($method);
    }

    public function testImportOperationIsDocumentedSuccess(): void
    {
        $operation = $this->operation('/api/v1/panels/import', 'post');

        foreach (['201', '401', '409', '413', '415', '422', '429'] as $status) {
            self::assertTrue($operation->has('responses.' . $status), $status);
        }
        $types = $operation->keys('requestBody.content');
        sort($types);
        self::assertSame(['application/json', 'application/zip'], $types);
        self::assertStringContainsString('application/x-zip-compressed', $operation->string('description'), 'The Windows type is documented in the text.');
        self::assertTrue($operation->get('requestBody.required'));
        self::assertStringContainsString('6 MiB', $operation->string('description'));
        self::assertStringContainsString('voltageTenths', $operation->string('description'));
        self::assertStringContainsString('(imported)', $operation->string('description'));
        foreach (['50 MiB', 'import.invalid_archive', 'import.too_many_files', 'import.archive_too_large', 'import.empty_archive', 'import.not_processed', 'import.name_conflict', 'violationCount'] as $needle) {
            self::assertStringContainsString($needle, $operation->string('description'), $needle);
        }
        self::assertTrue($operation->has('responses.200'), 'The bulk report.');
        self::assertSame(['imported', 'failed', 'results'], $operation->get('responses.200.content.application/json.schema.required'));
    }

    public function testExportAllOperationIsDocumentedSuccess(): void
    {
        $operation = $this->operation('/api/v1/panels/export', 'get');

        foreach (['200', '401', '422', '429'] as $status) {
            self::assertTrue($operation->has('responses.' . $status), $status);
        }
        self::assertSame(['application/zip'], $operation->keys('responses.200.content'));
        self::assertTrue($operation->has('responses.200.headers.X-Panels-Skipped'));
        self::assertTrue($operation->has('responses.200.headers.Content-Disposition'));
        self::assertStringContainsString('export.nothing_to_export', $operation->string('description'));
        self::assertSame(['Panels'], $operation->at('tags')->toArray());
    }

    public function testExportOperationIsDocumentedSuccess(): void
    {
        $operation = $this->operation('/api/v1/panels/{id}/export', 'get');

        foreach (['200', '401', '404', '409', '422', '429'] as $status) {
            self::assertTrue($operation->has('responses.' . $status), $status);
        }
        $names = $operation->strings('parameters', 'name');
        self::assertContains('version', $names);
        $index = (int) array_search('version', $names, true);
        self::assertSame('query', $operation->get('parameters[' . $index . '].in'));
        self::assertNotTrue($operation->has('parameters[' . $index . '].required') && $operation->get('parameters[' . $index . '].required'), 'The version parameter is optional.');
        self::assertStringContainsString('export.layout_outdated', $operation->string('description'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function operations(): iterable
    {
        yield 'import' => ['/api/v1/panels/import', 'post'];
        yield 'export' => ['/api/v1/panels/{id}/export', 'get'];
    }

    #[DataProvider('operations')]
    public function testOperationsAreTaggedWithPanelsSuccess(string $path, string $method): void
    {
        self::assertSame(['Panels'], $this->operation($path, $method)->at('tags')->toArray());
    }
}
