<?php

declare(strict_types=1);

namespace App\Tests\Functional\Panel\Exchange;

use App\Tests\Support\PanelContentBuilder as B;
use App\Tests\Support\PanelExchangeFixtures as Fixtures;
use App\Tests\Support\PanelFileDoc;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** POST /panels/import: the file of the offline (Java) edition becomes a NEW panel. */
final class ImportPanelTest extends ExchangeApiTestCase
{
    // ---- Success

    public function testImportMinimalFileSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $file = PanelFileDoc::fixture('valid/minimal.json');

        $response = $this->importFixture($user, 'valid/minimal.json');

        self::assertSame(201, $response->getStatusCode(), $response->getContent(false));
        self::assertStringContainsString('application/ld+json', $response->getHeaders()['content-type'][0]);
        $body = $this->panelBody($response);
        self::assertSame('Minimal panel', $body['name']);
        self::assertNotSame($file->get('id'), $body['id'], 'The panel gets a new id.');
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $body['id']);
        self::assertSame(2, $body['version'], 'Created, then its content replaced.');
        self::assertSame(2, $body['content']['layoutVersion']);
        self::assertSame([], $body['shortCircuits']);
        self::assertNotSame('2026-11-26T20:15:00+00:00', $body['createdAt'], 'The file timestamps are not used.');
        self::assertArrayNotHasKey('deletedAt', array_filter($body, static fn($v) => null !== $v));
        $cable = $body['content']['inputCables'][0];
        self::assertSame(230, $cable['voltage']);
        self::assertSame(50, $cable['frequency']);
        self::assertSame(4, $cable['crossSection']);
        self::assertSame(['brown', 'blue'], array_column($cable['wires'], 'colour'));
        self::assertSame(20, $body['content']['railWidthModules']);
        self::assertSame('top', $body['content']['inputCableSide']);
        self::assertSame('bottom', $body['content']['outputCableSide']);
        // Persisted state
        $stored = $this->panelRow($body['id']);
        self::assertNotNull($stored);
        self::assertSame($user->id->toRfc4122(), $stored->owner->id->toRfc4122());
        self::assertNull($stored->deletedAt);
        self::assertSame(2, $stored->layoutVersion);
        self::assertSame(1, $this->countRows('cable', $body['id']));
        self::assertSame(2, $this->sqlInt('SELECT COUNT(*) FROM cable_wire'));
        // The content comes back the same from GET and the panel is in the user's list.
        $get = $this->panelBody($this->panelApi('GET', '/panels/' . $body['id'], $user));
        self::assertEquals($body['content'], $get['content']);
        self::assertSame([$body['id']], array_column($this->listBody($this->panelApi('GET', '/panels', $user))['member'], 'id'));
    }

    public function testImportFullFileSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $file = PanelFileDoc::fixture('valid/full.json');

        $body = $this->importOk($user, Fixtures::raw('valid/full.json'));

        $id = $body['id'];
        $content = PanelFileDoc::of($body['content']);
        self::assertSame('Повний щит: all kinds', $body['name']);
        self::assertSame(2, $body['version']);
        self::assertSame(5, $this->countRows('cable', $id), 'Two input and three output cables share one table.');
        self::assertSame(2, $content->count('inputCables'));
        self::assertSame(3, $content->count('outputCables'));
        self::assertSame($file->count('content.terminalRow'), $content->count('terminalRow'));
        self::assertSame($file->count('content.bottomTerminalRow'), $content->count('bottomTerminalRow'));
        self::assertSame(2, $this->countRows('din_rail', $id));
        self::assertSame($file->count('content.wires'), $this->countRows('panel_wire', $id));
        $bends = 0;
        for ($i = 0; $i < $file->count('content.wires'); ++$i) {
            $bends += $file->count('content.wires[' . $i . '].bends');
        }
        self::assertSame($bends, $this->bendCount($id));
        self::assertSame(14 + 9, $this->sqlInt('SELECT COUNT(*) FROM element e JOIN din_rail r ON r.id = e.rail_id WHERE r.panel_id = ?', [$id]));
        self::assertSame(3, $this->sqlInt('SELECT COUNT(*) FROM busbar b JOIN element e ON e.id = b.first_element_id JOIN din_rail r ON r.id = e.rail_id WHERE r.panel_id = ?', [$id]));
        // scaled numbers became the web model's decimals
        self::assertSame(400, $content->get('inputCables[1].voltage'));
        self::assertSame(60, $content->get('inputCables[1].frequency'));
        self::assertSame(6, $content->get('inputCables[1].crossSection'));
        self::assertSame(150, $content->get('rails[0].spacingMm'));
        self::assertEquals(10.0, $content->get('wires[0].bends[0].x'));
        self::assertEquals(24.4, $content->get('wires[0].bends[1].x'));
        self::assertSame(['socket', 'lighting', 'socket'], $content->column('outputCables', 'load'));
        // every kind came through
        self::assertSame(['device', 'ats', 'accessory'], array_values(array_unique($content->strings('rails[0].elements', 'kind'))));
        self::assertNull($content->get('rails[0].elements[11].phases'), 'A socket has no phases.');
        self::assertSame(3, $content->get('rails[0].elements[8].phases'));
    }

    public function testImportTrashedFileCreatesAnActivePanelSuccess(): void
    {
        $user = $this->createVerifiedUser();
        self::assertTrue(PanelFileDoc::fixture('valid/trashed.json')->has('trashedAt'));

        $body = $this->importOk($user, Fixtures::raw('valid/trashed.json'));

        self::assertSame('Trashed panel', $body['name']);
        self::assertNull($this->panelRow($body['id'])?->deletedAt);
        self::assertSame([$body['id']], array_column($this->listBody($this->panelApi('GET', '/panels', $user))['member'], 'id'));
        self::assertSame([], $this->listBody($this->panelApi('GET', '/panels/trash', $user))['member']);
    }

    public function testImportFileWithAShortCircuitReturnsAWarningSuccess(): void
    {
        $user = $this->createVerifiedUser();

        $body = $this->importOk($user, Fixtures::raw('valid/short-circuit.json'));

        self::assertSame(2, $body['version'], 'The panel is saved despite the short circuit.');
        self::assertCount(1, $body['shortCircuits']);
        $group = $body['shortCircuits'][0];
        $cableWires = array_column($body['content']['inputCables'][0]['wires'], 'id');
        self::assertEqualsCanonicalizing($cableWires, $group['sources']);
        self::assertCount(1, $group['wireIds']);
        self::assertSame($body['content']['wires'][0]['id'], $group['wireIds'][0]);
        $get = $this->panelBody($this->panelApi('GET', '/panels/' . $body['id'], $user));
        self::assertEquals($body['shortCircuits'], $get['shortCircuits']);
    }

    /** @return iterable<string, array{string}> */
    public static function validFixtures(): iterable
    {
        foreach (Fixtures::validFiles() as $file) {
            yield $file => [$file];
        }
    }

    #[DataProvider('validFixtures')]
    public function testEveryValidFixtureImportsSuccess(string $file): void
    {
        $user = $this->createVerifiedUser();

        $response = $this->importFixture($user, $file);

        self::assertSame(201, $response->getStatusCode(), $response->getContent(false));
        self::assertSame(1, $this->panelCount());
    }

    public function testEveryContentIdIsNewAndReferencesAreConsistentSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $fileIds = Fixtures::idsIn(PanelFileDoc::fixture('valid/full.json')->at('content')->toArray());

        $first = $this->importOk($user, Fixtures::raw('valid/full.json'));
        $second = $this->importOk($user, Fixtures::raw('valid/full.json'));

        $firstIds = Fixtures::idsIn($first['content']);
        $secondIds = Fixtures::idsIn($second['content']);
        self::assertSame([], array_intersect($fileIds, $firstIds), 'No id of the file is kept.');
        self::assertSame([], array_intersect($fileIds, $secondIds));
        self::assertSame([], array_intersect($firstIds, $secondIds), 'Importing the same file twice never shares an id.');
        self::assertSame(\count(array_unique($fileIds)), \count(array_unique($firstIds)));
        // The two panels are the same drawing: only the ids differ, references point at the same items.
        self::assertSame(Fixtures::withoutIds($first['content']), Fixtures::withoutIds($second['content']));
        // every reference resolves to an item of the same panel
        $known = array_flip($firstIds);
        foreach ($first['content']['wires'] as $wire) {
            foreach (['start', 'end'] as $end) {
                foreach (['elementId', 'terminalBlockId', 'cableWireId', 'busbarId'] as $key) {
                    if (isset($wire[$end][$key])) {
                        self::assertArrayHasKey($wire[$end][$key], $known);
                    }
                }
            }
        }
        foreach ($first['content']['rails'] as $rail) {
            foreach ($rail['busbars'] as $busbar) {
                self::assertContains($busbar['firstElementId'], array_column($rail['elements'], 'id'));
            }
        }
    }

    public function testSameFileTwiceGetsTheImportSuffixSuccess(): void
    {
        $user = $this->createVerifiedUser();

        $names = [];
        foreach ([1, 2, 3, 4] as $_) {
            $names[] = $this->importOk($user, Fixtures::raw('valid/minimal.json'))['name'];
        }

        self::assertSame(
            ['Minimal panel', 'Minimal panel (імпорт)', 'Minimal panel (імпорт) 2', 'Minimal panel (імпорт) 3'],
            $names,
        );
        self::assertSame(4, $this->panelCount());
    }

    /** @return iterable<string, array{string, string}> */
    public static function languages(): iterable
    {
        // The test client sends `en-us,en;q=0.5` unless told otherwise; an EMPTY header means "no preference".
        yield 'no preference (default Ukrainian)' => ['', self::UK_SUFFIX];
        yield 'uk' => ['uk', self::UK_SUFFIX];
        yield 'uk-UA' => ['uk-UA,uk;q=0.9', self::UK_SUFFIX];
        yield 'en' => ['en', self::EN_SUFFIX];
        yield 'en-US' => ['en-US,en;q=0.9', self::EN_SUFFIX];
        yield 'en preferred over uk' => ['en;q=0.9, uk;q=0.5', self::EN_SUFFIX];
        yield 'uk preferred over en' => ['uk;q=0.9, en;q=0.5', self::UK_SUFFIX];
        yield 'unsupported language falls back to the default' => ['de', self::UK_SUFFIX];
        yield 'unsupported first, en second' => ['fr, en;q=0.5', self::EN_SUFFIX];
        yield 'wildcard' => ['*', self::UK_SUFFIX];
    }

    #[DataProvider('languages')]
    public function testSuffixFollowsAcceptLanguageSuccess(string $acceptLanguage, string $suffix): void
    {
        $user = $this->createVerifiedUser();
        $headers = ['Accept-Language' => $acceptLanguage];
        $this->importOk($user, Fixtures::raw('valid/minimal.json'), $headers);

        $second = $this->importOk($user, Fixtures::raw('valid/minimal.json'), $headers);
        $third = $this->importOk($user, Fixtures::raw('valid/minimal.json'), $headers);

        self::assertSame('Minimal panel ' . $suffix, $second['name']);
        self::assertSame('Minimal panel ' . $suffix . ' 2', $third['name']);
    }

    public function testNameCollisionIsCaseInsensitiveAndIgnoresTheTrashAndOtherUsersSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $other = $this->createVerifiedUser();
        $this->createPanel($other, 'Minimal panel');
        $trashed = $this->createPanel($user, 'Minimal panel');
        $this->panelApi('DELETE', '/panels/' . $trashed['id'], $user);

        $first = $this->importOk($user, Fixtures::raw('valid/minimal.json'));
        $this->createPanel($user, 'MINIMAL PANEL (ІМПОРТ)');
        $second = $this->importOk($user, Fixtures::raw('valid/minimal.json'));

        self::assertSame('Minimal panel', $first['name'], 'A trashed panel and another user\'s panel do not take the name.');
        self::assertSame('Minimal panel (імпорт) 2', $second['name'], 'Case-insensitive, also for Cyrillic.');
    }

    public function testNextFreeSuffixSkipsTakenOnesSuccess(): void
    {
        $user = $this->createVerifiedUser();
        foreach (['Minimal panel', 'Minimal panel (імпорт)', 'Minimal panel (імпорт) 2', 'Minimal panel (імпорт) 4'] as $name) {
            $this->createPanel($user, $name);
        }

        $body = $this->importOk($user, Fixtures::raw('valid/minimal.json'));

        self::assertSame('Minimal panel (імпорт) 3', $body['name']);
    }

    /** @return iterable<string, array{string, list<string>, string}> */
    public static function metacharacterNames(): iterable
    {
        yield 'percent' => ['50%', ['50%', '50% (імпорт)'], '50% (імпорт) 2'];
        yield 'underscore' => ['a_b', ['a_b'], 'a_b (імпорт)'];
        yield 'backslash' => ['a\\b', ['a\\b'], 'a\\b (імпорт)'];
        yield 'only wildcards' => ['%_%', ['%_%'], '%_% (імпорт)'];
        yield 'single percent' => ['%', ['%'], '% (імпорт)'];
        yield 'LIKE escape sequences' => ['a\\%b\\_', ['a\\%b\\_'], 'a\\%b\\_ (імпорт)'];
        yield 'quote' => ["it's", ["it's"], "it's (імпорт)"];
    }

    /**
     * @param list<string> $existing
     */
    #[DataProvider('metacharacterNames')]
    public function testNameWithLikeMetacharactersSuccess(string $name, array $existing, string $expected): void
    {
        $user = $this->createVerifiedUser();
        foreach ($existing as $taken) {
            $this->createPanel($user, $taken);
        }
        // lookalikes a wildcard would wrongly match must not matter
        $this->createPanel($user, 'axb');
        $this->createPanel($user, '50 other');
        $file = PanelFileDoc::fixture('valid/minimal.json');
        $file = $file->with('name', $name);

        $body = $this->importDocOk($user, $file);

        self::assertSame($expected, $body['name']);
    }

    public function testWildcardNameDoesNotCollideWithLookalikesSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $this->createPanel($user, 'axb');
        $this->createPanel($user, 'a%b (імпорт)');
        $file = PanelFileDoc::fixture('valid/minimal.json');
        $file = $file->with('name', 'a_b');

        $body = $this->importDocOk($user, $file);

        self::assertSame('a_b', $body['name'], 'An underscore is not a wildcard: "axb" does not take the name "a_b".');
    }

    public function testLongNameIsCutToTheLimitWithTheSuffixSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $name = str_repeat('щ', 100);
        $file = PanelFileDoc::fixture('valid/minimal.json');
        $file = $file->with('name', $name);

        $first = $this->importDocOk($user, $file);
        $second = $this->importDocOk($user, $file);
        $third = $this->importDocOk($user, $file);

        self::assertSame($name, $first['name']);
        self::assertSame(str_repeat('щ', 91) . ' (імпорт)', $second['name']);
        self::assertSame(100, mb_strlen($second['name']));
        self::assertSame(str_repeat('щ', 89) . ' (імпорт) 2', $third['name']);
        self::assertSame(100, mb_strlen($third['name']));
    }

    public function testEnglishSuffixIsCutToTheLimitToo(): void
    {
        $user = $this->createVerifiedUser();
        $file = PanelFileDoc::fixture('valid/minimal.json');
        $file = $file->with('name', str_repeat('x', 100));
        $headers = ['Accept-Language' => 'en'];
        $this->importDocOk($user, $file, $headers);

        $second = $this->importDocOk($user, $file, $headers);

        self::assertSame(str_repeat('x', 89) . ' (imported)', $second['name']);
        self::assertSame(100, mb_strlen($second['name']));
    }

    public function testWhitespaceBeforeTheCutIsNotLeftInTheNameSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $file = PanelFileDoc::fixture('valid/minimal.json');
        $file = $file->with('name', str_repeat('x', 90) . ' ' . str_repeat('y', 9)); // the 91st character is a space
        $this->importDocOk($user, $file);

        $second = $this->importDocOk($user, $file);

        self::assertSame(str_repeat('x', 90) . ' (імпорт)', $second['name'], 'No double space before the suffix.');
    }

    public function testNameIsNormalisedLikeOnCreateSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $file = PanelFileDoc::fixture('valid/minimal.json');
        $file = $file->with('name', "  Cafe\u{0301} \t");

        $body = $this->importDocOk($user, $file);

        self::assertSame("Caf\u{e9}", $body['name'], 'Trimmed and NFC-normalised.');
    }

    public function testContentTypeWithCharsetIsAcceptedSuccess(): void
    {
        $user = $this->createVerifiedUser();

        $response = $this->importRaw($user, Fixtures::raw('valid/minimal.json'), [], 'application/json; charset=utf-8');

        self::assertSame(201, $response->getStatusCode(), $response->getContent(false));
    }

    public function testFileMayBeCompactOrPrettyPrintedSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $file = PanelFileDoc::fixture('valid/full.json');
        $file = $file->with('name', 'Compact');

        $compact = $this->importDocOk($user, $file);
        $file = $file->with('name', 'Pretty');
        $pretty = $this->importOk($user, $file->pretty());

        self::assertSame(Fixtures::withoutIds($compact['content']), Fixtures::withoutIds($pretty['content']));
    }

    public function testBodyOfExactlySixMebibytesPassesTheCapSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $json = Fixtures::raw('valid/minimal.json');
        $body = $json . str_repeat(' ', 6 * 1024 * 1024 - \strlen($json));
        self::assertSame(6 * 1024 * 1024, \strlen($body));

        $response = $this->importWithLength($user, $body, 6 * 1024 * 1024);
        $withoutLength = $this->importWithLength($user, $body, null);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(201, $withoutLength->getStatusCode(), (string) $withoutLength->getContent());
    }

    /**
     * A maximal valid panel (5000 wires, 4 bends each: 20000 bends in total) is far above 1 MiB (the reason for the
     * 6 MiB cap shared with PUT /content) and still imports.
     */
    #[Group('slow')]
    public function testPanelNearTheLimitsImportsUnderSixMebibytesSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $json = $this->maximalPanelFile();
        self::assertGreaterThan(1024 * 1024, \strlen($json), 'The file is above 1 MiB.');
        self::assertLessThan(6 * 1024 * 1024, \strlen($json));

        $response = $this->importRaw($user, $json);

        self::assertSame(201, $response->getStatusCode(), substr($response->getContent(false), 0, 600));
        $id = $this->panelBody($response)['id'];
        self::assertSame(5000, $this->countRows('panel_wire', $id));
        self::assertSame(20000, $this->bendCount($id));
        self::assertSame(60, $this->sqlInt('SELECT COUNT(*) FROM element e JOIN din_rail r ON r.id = e.rail_id WHERE r.panel_id = ?', [$id]));
    }

    // ---- Error: access, type, size

    public function testUnauthenticatedImportError(): void
    {
        $response = $this->importRaw(null, Fixtures::raw('valid/minimal.json'));

        self::assertSame(401, $response->getStatusCode());
        self::assertSame(0, $this->panelCount());
    }

    public function testInvalidTokenImportError(): void
    {
        $response = $this->client->request('POST', self::BASE . '/panels/import', ['headers' => [
            'Accept' => self::LD, 'Content-Type' => 'application/json', 'Authorization' => 'Bearer not-a-token',
        ], 'body' => Fixtures::raw('valid/minimal.json')]);

        self::assertSame(401, $response->getStatusCode());
    }

    /** @return iterable<string, array{string|null}> */
    public static function wrongContentTypes(): iterable
    {
        yield 'text/plain' => ['text/plain'];
        yield 'xml' => ['application/xml'];
        yield 'form' => ['application/x-www-form-urlencoded'];
        yield 'octet-stream' => ['application/octet-stream'];
        yield 'multipart' => ['multipart/form-data; boundary=x'];
        yield 'no content type' => [null];
    }

    #[DataProvider('wrongContentTypes')]
    public function testOtherContentTypeIsUnsupportedError(?string $contentType): void
    {
        $user = $this->createVerifiedUser();

        $response = $this->importRaw($user, Fixtures::raw('valid/minimal.json'), [], $contentType);

        self::assertSame(415, $response->getStatusCode(), $response->getContent(false));
        self::assertSame(0, $this->panelCount());
    }

    public function testBodyOverSixMebibytesByContentLengthError(): void
    {
        $user = $this->createVerifiedUser();

        $response = $this->importWithLength($user, Fixtures::raw('valid/minimal.json'), 6 * 1024 * 1024 + 1);

        self::assertSame(413, $response->getStatusCode(), (string) $response->getContent());
        self::assertStringContainsString('application/problem+json', (string) $response->headers->get('Content-Type'));
        $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame('payload_too_large', $data['type']);
        self::assertSame(413, $data['status']);
        self::assertArrayNotHasKey('code', $data);
        self::assertSame(0, $this->panelCount());
    }

    public function testBodyOverSixMebibytesWithoutADeclaredLengthError(): void
    {
        $user = $this->createVerifiedUser();
        $json = Fixtures::raw('valid/minimal.json');
        $body = $json . str_repeat(' ', 6 * 1024 * 1024 + 1 - \strlen($json));
        self::assertSame(6 * 1024 * 1024 + 1, \strlen($body));

        $response = $this->importWithLength($user, $body, null);

        self::assertSame(413, $response->getStatusCode(), substr((string) $response->getContent(), 0, 300));
        $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame('payload_too_large', $data['type']);
        self::assertSame(0, $this->panelCount());
    }

    public function testBodyOverSixMebibytesThroughTheHttpClientError(): void
    {
        $user = $this->createVerifiedUser();
        $json = Fixtures::raw('valid/minimal.json');

        $response = $this->importRaw($user, $json . str_repeat(' ', 6 * 1024 * 1024 + 1 - \strlen($json)));

        self::assertSame(413, $response->getStatusCode(), substr($response->getContent(false), 0, 300));
        self::assertSame(0, $this->panelCount());
    }

    public function testSizeCapDoesNotApplyToOtherImportLikeRoutesSuccess(): void
    {
        $user = $this->createVerifiedUser();

        $browser = $this->client->getKernelBrowser();
        $browser->request('GET', self::BASE . '/panels', [], [], [
            'HTTP_ACCEPT' => self::LD, 'HTTP_AUTHORIZATION' => 'Bearer ' . $this->bearerFor($user), 'HTTP_ORIGIN' => self::ORIGIN,
            'CONTENT_LENGTH' => (string) (7 * 1024 * 1024),
        ]);

        self::assertNotSame(413, $browser->getResponse()->getStatusCode());
    }

    public function testImportIsRateLimitedLikeASaveError(): void
    {
        $user = $this->createVerifiedUser();
        $this->exhaustLimiter($user, 'panel_save_user', 60);

        $response = $this->importRaw($user, Fixtures::raw('valid/minimal.json'));

        self::assertSame(429, $response->getStatusCode());
        self::assertArrayHasKey('retry-after', $response->getHeaders(false));
        self::assertSame(0, $this->panelCount());
    }

    // ---- Error: the file

    /** @return iterable<string, array{string, string, string}> */
    public static function invalidFixtures(): iterable
    {
        foreach (Fixtures::expectedInvalid() as $file => $expected) {
            yield $file => [$file, $expected['code'], $expected['propertyPath']];
        }
    }

    #[DataProvider('invalidFixtures')]
    public function testEveryInvalidFixtureIsRejectedAsExpectedError(string $file, string $code, string $path): void
    {
        $user = $this->createVerifiedUser();

        $response = $this->importFixture($user, 'invalid/' . $file);

        $violation = $this->singleViolation($response);
        self::assertSame($code, $violation['code'], $file);
        self::assertSame($path, $violation['propertyPath'], $file);
        $this->assertNothingPersisted();
    }

    public function testViolationCarriesParametersAndAMessageError(): void
    {
        $user = $this->createVerifiedUser();

        $newer = $this->singleViolation($this->importFixture($user, 'invalid/newer-format-version.json'));
        $type = $this->singleViolation($this->importFixture($user, 'invalid/wrong-type-number-as-string.json'));
        $unknown = $this->singleViolation($this->importFixture($user, 'invalid/unknown-property-top-level.json'));

        self::assertSame(['supported' => 1], $newer['parameters']);
        self::assertSame(['expected' => 'integer'], $type['parameters']);
        self::assertSame([], $unknown['parameters']);
        foreach ([$newer, $type, $unknown] as $violation) {
            self::assertNotSame('', $violation['message']);
        }
    }

    public function testRejectionIsRfc7807ProblemWithViolationsError(): void
    {
        $user = $this->createVerifiedUser();

        $response = $this->importFixture($user, 'invalid/duplicate-key.json');

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('json', $response->getHeaders(false)['content-type'][0]);
        $data = $this->json($response);
        self::assertSame(422, $data['status']);
        self::assertArrayHasKey('violations', $data);
    }

    public function testLongUnknownPropertyNameIsCutInTheViolationPathError(): void
    {
        $user = $this->createVerifiedUser();
        $json = str_replace('"name"', '"' . str_repeat('k', 5000) . '": 1, "name"', PanelFileDoc::fixture('valid/minimal.json')->json());

        $violation = $this->singleViolation($this->importRaw($user, $json));

        self::assertSame('import.unknown_property', $violation['code']);
        self::assertSame(str_repeat('k', 59) . '…', $violation['propertyPath']);
    }

    public function testNonJsonBodiesAreRejectedError(): void
    {
        $user = $this->createVerifiedUser();

        foreach (['', '   ', 'null', '[]', '"x"', '{', "\xEF\xBB\xBF" . Fixtures::raw('valid/minimal.json'), "{\"a\": \xff}"] as $body) {
            $response = $this->importRaw($user, $body);

            self::assertSame(422, $response->getStatusCode(), substr($body, 0, 40));
            self::assertContains($this->singleViolation($response)['code'], ['import.invalid_json', 'import.invalid_type'], substr($body, 0, 40));
        }
        self::assertSame(0, $this->panelCount());
    }

    public function testFirstOfSeveralStructureErrorsIsReportedError(): void
    {
        $user = $this->createVerifiedUser();
        $file = PanelFileDoc::fixture('valid/minimal.json');
        $file = $file->with('content.railWidthModules', '20');
        $file = $file->with('content.inputCableSide', 'middle');

        $violation = $this->singleViolation($this->importRaw($user, $file->json()));

        self::assertSame('content.railWidthModules', $violation['propertyPath']);
    }

    // ---- Error: the name

    /** @return iterable<string, array{string, string, string, array<string, scalar>}> */
    public static function badNames(): iterable
    {
        yield 'empty' => ['', 'name.blank', 'name', []];
        yield 'blank' => ["  \t ", 'name.blank', 'name', []];
        yield 'too long' => [str_repeat('щ', 101), 'name.too_long', 'name', ['max' => 100]];
        yield 'control character' => ["a\x07b", 'name.control_characters', 'name', []];
        yield 'new line' => ["a\nb", 'name.control_characters', 'name', []];
        yield 'surrounding no-break space' => ["a\u{a0}", 'name.surrounding_whitespace', 'name', []];
    }

    /**
     * @param array<string, scalar> $parameters
     */
    #[DataProvider('badNames')]
    public function testInvalidNameError(string $name, string $code, string $path, array $parameters): void
    {
        $user = $this->createVerifiedUser();
        $file = PanelFileDoc::fixture('valid/minimal.json');
        $file = $file->with('name', $name);

        $response = $this->importRaw($user, $file->json());

        self::assertSame([['code' => $code, 'parameters' => $parameters]], $this->violationCodesAt($response, $path));
        $this->assertNothingPersisted();
    }

    public function testNameOfExactlyTheLimitIsAcceptedSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $file = PanelFileDoc::fixture('valid/minimal.json');
        $file = $file->with('name', str_repeat('щ', 100));

        $body = $this->importDocOk($user, $file);

        self::assertSame(100, mb_strlen($body['name']));
    }

    // ---- Error: the content (validated like a save, restated in the file's terms)

    /**
     * @return iterable<string, array{list<array{string, mixed}>, string, string, array<string, scalar>}>
     */
    public static function contentViolations(): iterable
    {
        yield 'voltage zero' => [[['content.inputCables[0].voltageTenths', 0]], 'content.inputCables[0].voltageTenths', 'value.out_of_range_above_min', ['min' => 0, 'max' => 999999]];
        yield 'voltage too high' => [[['content.inputCables[1].voltageTenths', 1000000]], 'content.inputCables[1].voltageTenths', 'value.out_of_range_above_min', ['min' => 0, 'max' => 999999]];
        yield 'voltage negative' => [[['content.inputCables[0].voltageTenths', -5]], 'content.inputCables[0].voltageTenths', 'value.out_of_range_above_min', ['min' => 0, 'max' => 999999]];
        yield 'frequency too high' => [[['content.inputCables[0].frequencyHundredths', 100000]], 'content.inputCables[0].frequencyHundredths', 'value.out_of_range', ['min' => 0, 'max' => 99999]];
        yield 'frequency negative' => [[['content.inputCables[0].frequencyHundredths', -1]], 'content.inputCables[0].frequencyHundredths', 'value.out_of_range', ['min' => 0, 'max' => 99999]];
        yield 'cross-section zero' => [[['content.inputCables[0].crossSectionHundredths', 0]], 'content.inputCables[0].crossSectionHundredths', 'value.out_of_range_above_min', ['min' => 0, 'max' => 99999]];
        yield 'cross-section too high' => [[['content.inputCables[0].crossSectionHundredths', 100000]], 'content.inputCables[0].crossSectionHundredths', 'value.out_of_range_above_min', ['min' => 0, 'max' => 99999]];
        yield 'rail spacing negative' => [[['content.rails[1].spacingTenths', -1]], 'content.rails[1].spacingTenths', 'value.out_of_range', ['min' => 0, 'max' => 999999]];
        yield 'rail spacing too high' => [[['content.rails[0].spacingTenths', 1000000]], 'content.rails[0].spacingTenths', 'value.out_of_range', ['min' => 0, 'max' => 999999]];
        yield 'bend x too high' => [[['content.wires[0].bends[1].x', 1000000]], 'content.wires[0].bends[1].x', 'value.out_of_range', ['min' => 0, 'max' => 999999]];
        yield 'bend y negative' => [[['content.wires[0].bends[0].y', -1]], 'content.wires[0].bends[0].y', 'value.out_of_range', ['min' => 0, 'max' => 999999]];
        yield 'rail width zero' => [[['content.railWidthModules', 0]], 'content.railWidthModules', 'value.out_of_range', ['min' => 1, 'max' => 60]];
        yield 'rail width 61' => [[['content.railWidthModules', 61]], 'content.railWidthModules', 'value.out_of_range', ['min' => 1, 'max' => 60]];
        yield 'no input cable' => [[['content.inputCables', []]], 'content.inputCables', 'input_cables.required', []];
        yield 'five wires in a cable' => [[['content.outputCables[0].wires[]', ['id' => 'a0ffff01-1111-4111-8111-00000000ff01', 'colour' => 'red']], ['content.outputCables[0].wires[]', ['id' => 'a0ffff02-1111-4111-8111-00000000ff02', 'colour' => 'red']]], 'content.outputCables[0].wires', 'cable.wire_count', ['min' => 1, 'max' => 4]];
        yield 'id not a uuid' => [[['content.rails[0].id', 'not-a-uuid']], 'content.rails[0].id', 'id.invalid', []];
        yield 'id in capitals' => [[['content.rails[1].elements[0].id', 'A0000083-1111-4111-8111-000000000083']], 'content.rails[1].elements[0].id', 'id.invalid', []];
        yield 'duplicate id' => [[['content.rails[1].id', 'a0000064-1111-4111-8111-000000000064']], 'content.rails[1].id', 'id.duplicate', []];
        yield 'element does not fit' => [[['content.rails[0].elements[0].offsetModules', 39], ['content.rails[0].elements[0].widthModules', 2]], 'content.rails[0].elements[0].offsetModules', 'rail.does_not_fit', []];
        yield 'elements overlap' => [[['content.rails[1].elements[1].offsetModules', 0]], 'content.rails[1].elements[1].offsetModules', 'rail.overlap', []];
        yield 'ats too narrow' => [[['content.rails[0].elements[7].widthModules', 1]], 'content.rails[0].elements[7].widthModules', 'ats.too_narrow', ['min' => 2]];
        yield 'too many poles' => [[['content.rails[1].elements[0].poles', [['transit' => false], ['transit' => false], ['transit' => false], ['transit' => false], ['transit' => false]]]], 'content.rails[1].elements[0].poles', 'device.pole_count', ['max' => 4, 'perModule' => 4]];
        yield 'label too long' => [[['content.rails[0].elements[0].label', str_repeat('x', 17)]], 'content.rails[0].elements[0].label', 'value.too_long', ['max' => 16]];
        yield 'row block width mismatch' => [[['content.terminalRow[0].widthModules', 3]], 'content.terminalRow[0].widthModules', 'row.block_width_mismatch', ['expected' => 2]];
        yield 'busbar anchor missing' => [[['content.rails[0].busbars[0].firstElementId', 'a0ffff03-1111-4111-8111-00000000ff03']], 'content.rails[0].busbars[0].firstElementId', 'busbar.anchor_missing', []];
        yield 'wire to an unknown element' => [[['content.wires[0].end.elementId', 'a0ffff04-1111-4111-8111-00000000ff04']], 'content.wires[0].end', 'endpoint.element_unknown', []];
        yield 'wire to a missing terminal' => [[['content.wires[3].end.terminalIndex', 3]], 'content.wires[3].end.terminalIndex', 'value.out_of_range', ['min' => 0, 'max' => 2]];
        yield 'wire with equal ends' => [[['content.wires[0].end', ['kind' => 'cableWire', 'cableWireId' => 'a0000002-1111-4111-8111-000000000002']]], 'content.wires[0].end', 'wire.same_ends', []];
        yield 'too many bends in a wire' => [[['content.wires[0].bends', array_fill(0, 51, ['x' => 1, 'y' => 1])]], 'content.wires[0].bends', 'bends.too_many_per_wire', ['max' => 50]];
    }

    /**
     * @param list<array{string, mixed}> $changes
     * @param array<string, scalar>                                $parameters
     */
    #[DataProvider('contentViolations')]
    public function testContentViolationIsReportedInFileTermsError(array $changes, string $path, string $code, array $parameters): void
    {
        $user = $this->createVerifiedUser();
        $file = PanelFileDoc::fixture('valid/full.json')->withAll($changes);

        $response = $this->importRaw($user, $file->json());

        self::assertContains(['code' => $code, 'parameters' => $parameters], $this->violationCodesAt($response, $path), json_encode($this->violations($response), JSON_THROW_ON_ERROR));
        $this->assertNothingPersisted();
    }

    public function testViolationNamesTheFilesOwnItemIdError(): void
    {
        $user = $this->createVerifiedUser();
        $file = PanelFileDoc::fixture('valid/full.json');
        $file = $file->with('content.inputCables[0].voltageTenths', 0);
        $cableId = $file->get('content.inputCables[0].id');

        $violations = $this->violations($this->importRaw($user, $file->json()));

        self::assertSame($cableId, $violations[0]['id'] ?? null, 'The id is the one written in the file (nothing is regenerated for a rejected file).');
    }

    public function testSeveralContentViolationsAreAllReportedError(): void
    {
        $user = $this->createVerifiedUser();
        $file = PanelFileDoc::fixture('valid/full.json');
        $file = $file->with('content.inputCables[0].voltageTenths', 0);
        $file = $file->with('content.inputCables[0].frequencyHundredths', -1);
        $file = $file->with('content.rails[0].spacingTenths', -1);
        $file = $file->with('content.wires[0].bends[0].x', -1);

        $paths = array_column($this->violations($this->importRaw($user, $file->json())), 'propertyPath');

        foreach (['content.inputCables[0].voltageTenths', 'content.inputCables[0].frequencyHundredths', 'content.rails[0].spacingTenths', 'content.wires[0].bends[0].x'] as $path) {
            self::assertContains($path, $paths);
        }
        $this->assertNothingPersisted();
    }

    public function testViolationPathsNeverUseTheWebModelNamesError(): void
    {
        $user = $this->createVerifiedUser();
        $file = PanelFileDoc::fixture('valid/full.json');
        $file = $file->with('content.inputCables[0].voltageTenths', 0);
        $file = $file->with('content.inputCables[0].frequencyHundredths', -1);
        $file = $file->with('content.inputCables[0].crossSectionHundredths', 0);
        $file = $file->with('content.rails[0].spacingTenths', -1);

        $json = json_encode($this->violations($this->importRaw($user, $file->json())), JSON_THROW_ON_ERROR);

        self::assertDoesNotMatchRegularExpression('/\.(voltage|frequency|crossSection|spacingMm)"/', $json);
        self::assertStringNotContainsString('layoutVersion', $json);
    }

    public function testRejectedImportLeavesExistingPanelsAloneError(): void
    {
        $user = $this->createVerifiedUser();
        $existing = $this->createPanel($user, 'Existing');
        $this->saveContent($user, $existing['id'], B::sample());
        $before = $this->panelCount();
        $file = PanelFileDoc::fixture('valid/full.json');
        $file = $file->with('content.inputCables[0].voltageTenths', 0);

        $this->violations($this->importRaw($user, $file->json()));

        self::assertSame($before, $this->panelCount());
        self::assertSame(3, $this->countRows('panel_wire', $existing['id']));
    }

    // ---- isolation

    public function testImportedPanelBelongsToTheImporterOnlySuccess(): void
    {
        $user = $this->createVerifiedUser();
        $other = $this->createVerifiedUser();

        $body = $this->importOk($user, Fixtures::raw('valid/minimal.json'));

        self::assertSame(404, $this->panelApi('GET', '/panels/' . $body['id'], $other)->getStatusCode());
        self::assertSame([], $this->listBody($this->panelApi('GET', '/panels', $other))['member']);
        self::assertSame(404, $this->exportFile($other, $body['id'])->getStatusCode());
    }

    // ---- helpers

    /** A valid file at the caps: 60 devices, 5000 wires with 4 bends each. */
    private function maximalPanelFile(): string
    {
        $id = static fn(int $n): string => \sprintf('b%07x-2222-4222-8222-%012x', $n, $n);
        $elements = [];
        for ($i = 0; $i < 60; ++$i) {
            $elements[] = [
                'kind' => 'device', 'id' => $id(100 + $i), 'offsetModules' => $i, 'widthModules' => 1, 'label' => 'Q' . $i, 'marking' => 'QF' . $i,
                'sidesSwapped' => false, 'style' => 'breaker', 'on' => true, 'poles' => [['transit' => false]],
            ];
        }
        $wires = [];
        for ($i = 0; $i < 5000; ++$i) {
            $from = $i % 60;
            $to = ($i + 7) % 60;
            $wires[] = [
                'id' => $id(1000 + $i), 'colour' => ['black', 'brown', 'red', 'blue', 'grey', 'green-yellow'][$i % 6], 'crossSection' => ['1', '1.5', '2.5', '4', '6'][$i % 5],
                'start' => ['kind' => 'pole', 'elementId' => $id(100 + $from), 'poleIndex' => 0, 'side' => 'output'],
                'end' => ['kind' => 'pole', 'elementId' => $id(100 + $to), 'poleIndex' => 0, 'side' => 'input'],
                'bends' => [['x' => 99999, 'y' => 99999 - $i], ['x' => 100 + $i, 'y' => 99999], ['x' => 100 + $i, 'y' => 12345], ['x' => 54321, 'y' => 12345]],
            ];
        }
        $file = PanelFileDoc::fixture('valid/minimal.json');
        $file = $file->with('name', 'Maximal');
        $file = $file->with('content.railWidthModules', 60);
        $file = $file->with('content.rails', [['id' => $id(10), 'spacingTenths' => 1500, 'elements' => $elements, 'terminalBlocks' => [], 'busbars' => []]]);
        $file = $file->with('content.wires', $wires);

        return $file->json();
    }
}
