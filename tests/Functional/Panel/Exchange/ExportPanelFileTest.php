<?php

declare(strict_types=1);

namespace App\Tests\Functional\Panel\Exchange;

use App\Panel\Exchange\PanelFileReader;
use App\Tests\Support\PanelContentBuilder as B;
use App\Tests\Support\PanelExchangeFixtures as Fixtures;
use App\Tests\Support\PanelFileDoc;
use PHPUnit\Framework\Attributes\DataProvider;

/** GET /panels/{id}/export: the saved panel as a file in the offline (Java) edition's format. */
final class ExportPanelFileTest extends ExchangeApiTestCase
{
    private const string STAMP = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/';

    // ---- Success

    public function testExportNewPanelSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'Main panel');

        $response = $this->exportFile($user, $panel['id']);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        $file = $this->decode($response->getContent());
        self::assertSame(['formatVersion', 'id', 'name', 'createdAt', 'updatedAt', 'content'], $file->keys());
        self::assertSame(1, $file->get('formatVersion'));
        self::assertSame($panel['id'], $file->get('id'));
        self::assertSame('Main panel', $file->get('name'));
        self::assertMatchesRegularExpression(self::STAMP, $file->string('createdAt'));
        self::assertMatchesRegularExpression(self::STAMP, $file->string('updatedAt'));
        self::assertSame(
            ['railWidthModules', 'inputCableSide', 'outputCableSide', 'inputCables', 'outputCables', 'terminalRow', 'bottomTerminalRow', 'rails', 'wires'],
            $file->keys('content'),
        );
        self::assertSame(60, $file->get('content.railWidthModules'));
        self::assertSame('top', $file->get('content.inputCableSide'));
        self::assertSame('bottom', $file->get('content.outputCableSide'));
        self::assertSame(0, $file->count('content.outputCables'));
        self::assertSame(0, $file->count('content.rails'));
        self::assertSame(0, $file->count('content.wires'));
        self::assertSame(1, $file->count('content.inputCables'));
        self::assertSame(['id', 'label', 'voltageTenths', 'frequencyHundredths', 'crossSectionHundredths', 'wires'], $file->keys('content.inputCables[0]'));
        self::assertSame(
            [2300, 5000, 400],
            [$file->get('content.inputCables[0].voltageTenths'), $file->get('content.inputCables[0].frequencyHundredths'), $file->get('content.inputCables[0].crossSectionHundredths')],
        );
        self::assertSame(['brown', 'blue'], $file->column('content.inputCables[0].wires', 'colour'));
        self::assertFalse($file->has('trashedAt'));
        self::assertFalse($file->has('content.layoutVersion'));
    }

    public function testResponseHeadersSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'Щит №1');

        $response = $this->exportFile($user, $panel['id']);

        self::assertSame(200, $response->getStatusCode());
        $headers = $response->getHeaders();
        self::assertStringStartsWith('application/json', $headers['content-type'][0]);
        self::assertSame("attachment; filename=Sit-No1.json; filename*=utf-8''" . rawurlencode('Щит №1.json'), $headers['content-disposition'][0]);
        self::assertStringContainsString('no-store', $headers['cache-control'][0]);
        self::assertSame('nosniff', $headers['x-content-type-options'][0]);
    }

    public function testHostileNameCannotBreakTheDispositionSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'a"b/c\\d%e;f');

        $header = $this->exportFile($user, $panel['id'])->getHeaders()['content-disposition'][0];

        self::assertSame(1, substr_count($header, 'filename*='));
        self::assertStringNotContainsString("\n", $header);
        self::assertStringContainsString("filename*=utf-8''a_b_c_d_e%3Bf.json", $header);
    }

    public function testFileIsReadableByTheStrictReaderSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'Readable');
        $this->saveContent($user, $panel['id'], B::sample());

        $read = new PanelFileReader()->read($this->exportOk($user, $panel['id']));

        self::assertSame('Readable', $read->name);
        self::assertSame(2, $read->content->layoutVersion);
        self::assertCount(1, $read->content->rails);
    }

    public function testExportOfAnImportedFixtureEqualsTheFixtureModuloIdsSuccess(): void
    {
        $user = $this->createVerifiedUser();
        foreach (['valid/minimal.json', 'valid/full.json', 'valid/short-circuit.json', 'valid/trashed.json'] as $fixture) {
            $imported = $this->importOk($user, Fixtures::raw($fixture));
            $expected = PanelFileDoc::fixture($fixture);

            $file = $this->decode($this->exportOk($user, $imported['id']));

            // assertSame: values, int vs float and the ORDER of every key; the ids are numbered in order of appearance
            self::assertSame(Fixtures::withoutIds($expected->get('content')), Fixtures::withoutIds($file->get('content')), $fixture);
            self::assertSame($imported['id'], $file->get('id'));
            self::assertSame($expected->get('name'), $file->get('name'));
            self::assertNotSame($expected->get('id'), $file->get('id'));
            self::assertFalse($file->has('trashedAt'), $fixture);
        }
    }

    public function testFileHoldsNoFloatsOrExponentsSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $imported = $this->importOk($user, Fixtures::raw('valid/full.json'));

        $json = $this->exportOk($user, $imported['id']);

        self::assertSame(0, preg_match('/:\s*-?\d+\.\d/', $json), 'No decimal numbers.');
        self::assertSame(0, preg_match('/:\s*-?\d+[eE]/', $json), 'No exponents.');
        self::assertStringContainsString('Лампи в коридорі', $json, 'Unicode is not escaped.');
        self::assertStringEndsWith("\n", $json);
    }

    public function testWebSavedContentIsExportedSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'Saved in the web');
        $this->saveContent($user, $panel['id'], B::sample());

        $file = $this->decode($this->exportOk($user, $panel['id']));

        self::assertSame(B::uuid(10), $file->get('content.inputCables[0].id'), 'The web ids are exported as they are.');
        self::assertSame(B::uuid(20), $file->get('content.outputCables[0].id'));
        self::assertSame(1, $file->count('content.rails'));
        self::assertSame(3, $file->count('content.wires'));
        $bends = 0;
        for ($i = 0; $i < 3; ++$i) {
            $bends += $file->count('content.wires[' . $i . '].bends');
        }
        self::assertSame(2, $bends);
    }

    public function testExportIsTheSavedStateOnlySuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'Before');
        $before = $this->exportOk($user, $panel['id']);

        $this->saveContent($user, $panel['id'], B::sample());
        $this->panelApi('PATCH', '/panels/' . $panel['id'], $user, ['name' => 'After']);
        $after = $this->decode($this->exportOk($user, $panel['id']));

        self::assertSame('Before', $this->decode($before)->get('name'));
        self::assertSame('After', $after->get('name'));
        self::assertSame(B::uuid(10), $after->get('content.inputCables[0].id'));
    }

    public function testExportDoesNotChangeThePanelSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'Untouched');
        $this->saveContent($user, $panel['id'], B::sample());
        $before = $this->panelBody($this->panelApi('GET', '/panels/' . $panel['id'], $user));

        $first = $this->exportOk($user, $panel['id']);
        $second = $this->exportOk($user, $panel['id']);

        $after = $this->panelBody($this->panelApi('GET', '/panels/' . $panel['id'], $user));
        self::assertSame($first, $second, 'The same saved panel gives the same bytes.');
        self::assertSame($before['version'], $after['version']);
        self::assertSame($before['updatedAt'], $after['updatedAt']);
    }

    public function testTrashedPanelIsExportedAsActiveSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'In the trash');
        $this->saveContent($user, $panel['id'], B::sample());
        $this->panelApi('DELETE', '/panels/' . $panel['id'], $user);
        self::assertNotNull($this->panelRow($panel['id'])?->deletedAt);

        $response = $this->exportFile($user, $panel['id']);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        $file = $this->decode($response->getContent());
        self::assertSame('In the trash', $file->get('name'));
        self::assertFalse($file->has('trashedAt'));
        self::assertFalse($file->has('deletedAt'));
        self::assertSame(['formatVersion', 'id', 'name', 'createdAt', 'updatedAt', 'content'], $file->keys());
        self::assertSame(3, $file->count('content.wires'));
    }

    public function testMatchingVersionSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'Versioned');
        $this->saveContent($user, $panel['id'], B::sample());
        $version = $this->storedVersion($panel['id']);

        $response = $this->exportFile($user, $panel['id'], '?version=' . $version);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertSame($this->exportOk($user, $panel['id']), $response->getContent());
    }

    public function testVersionZeroPaddedIsAcceptedSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'Versioned');

        $response = $this->exportFile($user, $panel['id'], '?version=0001');

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
    }

    public function testUnrelatedQueryParametersAreIgnoredSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'Query');

        self::assertSame(200, $this->exportFile($user, $panel['id'], '?foo=bar')->getStatusCode());
    }

    public function testWildcardAcceptGetsTheFileSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'Negotiated');

        $response = $this->exportFile($user, $panel['id'], '', ['Accept' => '*/*']);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertSame('Negotiated', $this->decode($response->getContent())->get('name'));
    }

    // ---- Error

    public function testUnauthenticatedExportError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'Private');

        self::assertSame(401, $this->exportFile(null, $panel['id'])->getStatusCode());
    }

    public function testForeignPanelIsNotFoundError(): void
    {
        $owner = $this->createVerifiedUser();
        $other = $this->createVerifiedUser();
        $panel = $this->createPanel($owner, 'Not yours');

        $response = $this->exportFile($other, $panel['id']);

        self::assertSame(404, $response->getStatusCode());
        self::assertStringNotContainsString('Not yours', $response->getContent(false));
    }

    public function testForeignTrashedPanelIsNotFoundError(): void
    {
        $owner = $this->createVerifiedUser();
        $other = $this->createVerifiedUser();
        $panel = $this->createPanel($owner, 'Not yours');
        $this->panelApi('DELETE', '/panels/' . $panel['id'], $owner);

        self::assertSame(404, $this->exportFile($other, $panel['id'])->getStatusCode());
    }

    public function testUnknownAndMalformedIdsAreNotFoundError(): void
    {
        $user = $this->createVerifiedUser();

        self::assertSame(404, $this->exportFile($user, '01a22cc1-971d-7809-b325-6175180baa14')->getStatusCode());
        self::assertSame(404, $this->exportFile($user, 'not-a-uuid')->getStatusCode());
        self::assertSame(404, $this->exportFile($user, '123')->getStatusCode());
    }

    public function testPermanentlyDeletedPanelIsNotFoundError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'Gone');
        $this->panelApi('DELETE', '/panels/' . $panel['id'], $user);
        $this->panelApi('DELETE', '/panels/' . $panel['id'] . '/permanent', $user);

        self::assertSame(404, $this->exportFile($user, $panel['id'])->getStatusCode());
    }

    public function testLegacyLayoutIsNotExportableError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'Legacy');
        $this->setLayoutVersion($panel['id'], 1);

        $response = $this->exportFile($user, $panel['id']);

        self::assertSame(422, $response->getStatusCode(), $response->getContent(false));
        $violation = $this->singleViolation($response);
        self::assertSame('export.layout_outdated', $violation['code']);
        self::assertSame('', $violation['propertyPath']);
        self::assertSame([], $violation['parameters']);
        self::assertStringNotContainsString('formatVersion', $response->getContent(false));
    }

    public function testLegacyTrashedPanelIsNotExportableEitherError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'Legacy trash');
        $this->setLayoutVersion($panel['id'], 1);
        $this->panelApi('DELETE', '/panels/' . $panel['id'], $user);

        self::assertSame('export.layout_outdated', $this->singleViolation($this->exportFile($user, $panel['id']))['code']);
    }

    public function testLegacyPanelBecomesExportableAfterTheEditorSavesItSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'Legacy');
        $this->setLayoutVersion($panel['id'], 1);
        self::assertSame(422, $this->exportFile($user, $panel['id'])->getStatusCode());

        $this->saveContent($user, $panel['id'], B::sample());

        self::assertSame(200, $this->exportFile($user, $panel['id'])->getStatusCode());
    }

    public function testStaleVersionIsAConflictError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'Conflict');
        $this->saveContent($user, $panel['id'], B::sample());
        $current = $this->storedVersion($panel['id']);

        $response = $this->exportFile($user, $panel['id'], '?version=' . ($current - 1));

        $problem = $this->assertPanelProblem($response, 409, 'panel_version_conflict');
        self::assertSame($current, $problem['currentVersion'] ?? null);
    }

    public function testNewerVersionThanStoredIsAConflictToo(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'Conflict');

        $this->assertPanelProblem($this->exportFile($user, $panel['id'], '?version=' . ($this->storedVersion($panel['id']) + 1)), 409, 'panel_version_conflict');
    }

    public function testVersionConflictIsReportedBeforeTheLayoutError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'Both');
        $this->setLayoutVersion($panel['id'], 1);

        $response = $this->exportFile($user, $panel['id'], '?version=' . ($this->storedVersion($panel['id']) + 5));

        self::assertSame(409, $response->getStatusCode());
    }

    public function testForeignPanelIsNotFoundBeforeTheVersionCheckError(): void
    {
        $owner = $this->createVerifiedUser();
        $other = $this->createVerifiedUser();
        $panel = $this->createPanel($owner, 'Not yours');

        self::assertSame(404, $this->exportFile($other, $panel['id'], '?version=99')->getStatusCode());
    }

    /** @return iterable<string, array{string}> */
    public static function invalidVersions(): iterable
    {
        yield 'text' => ['abc'];
        yield 'negative' => ['-1'];
        yield 'decimal' => ['1.5'];
        yield 'exponent' => ['1e3'];
        yield 'empty' => [''];
        yield 'plus sign' => ['%2B1'];
        yield 'space' => ['%201'];
        yield 'too many digits' => ['1234567890'];
        yield 'huge' => ['99999999999999999999'];
    }

    #[DataProvider('invalidVersions')]
    public function testInvalidVersionParameterError(string $value): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'Bad version');

        $response = $this->exportFile($user, $panel['id'], '?version=' . $value);

        self::assertSame(422, $response->getStatusCode(), $response->getContent(false));
        $violation = $this->singleViolation($response);
        self::assertSame('value.invalid_type', $violation['code']);
        self::assertSame('version', $violation['propertyPath']);
    }

    public function testArrayVersionParameterIsInvalidError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'Bad version');

        $response = $this->exportFile($user, $panel['id'], '?version[]=1');

        self::assertSame(422, $response->getStatusCode());
        $violation = $this->singleViolation($response);
        self::assertSame('value.invalid_type', $violation['code']);
        self::assertSame('version', $violation['propertyPath']);
    }

    public function testOnlyGetIsAllowedError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'Method');

        foreach (['POST', 'PUT', 'DELETE', 'PATCH'] as $method) {
            $response = $this->client->request($method, self::BASE . '/panels/' . $panel['id'] . '/export', ['headers' => [
                'Accept' => 'application/json', 'Authorization' => 'Bearer ' . $this->bearerFor($user), 'Content-Type' => 'application/json',
            ], 'body' => '{}']);

            self::assertContains($response->getStatusCode(), [404, 405], $method);
        }
        self::assertSame(200, $this->exportFile($user, $panel['id'])->getStatusCode());
    }

    public function testExportIsRateLimitedLikeAReadError(): void
    {
        $user = $this->createVerifiedUser();
        $panel = $this->createPanel($user, 'Limited');
        $this->exhaustLimiter($user, 'panel_read_user', 300);

        $response = $this->exportFile($user, $panel['id']);

        self::assertSame(429, $response->getStatusCode());
        self::assertArrayHasKey('retry-after', $response->getHeaders(false));
    }
}
