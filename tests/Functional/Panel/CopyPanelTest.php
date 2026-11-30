<?php

declare(strict_types=1);

namespace App\Tests\Functional\Panel;

use App\Entity\User;
use App\Tests\Support\PanelContentBuilder as B;
use App\Tests\Support\PanelContentCases;
use App\Tests\Support\PanelExchangeFixtures as Fixtures;
use App\Tests\Support\PanelShapes;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;

/**
 * POST /panels/{id}/copy ("save as"): a NEW panel from the editor's submitted content.
 *
 * @phpstan-import-type PanelBody from PanelShapes
 */
final class CopyPanelTest extends PanelApiTestCase
{
    private const string MISSING_ID = '0198a1b2-c3d4-7e5f-8a6b-7c8d9e0f1a2b';

    // ---- Success

    public function testCopySuccess(): void
    {
        $user = $this->createVerifiedUser();
        $source = $this->createPanel($user, 'Source');
        $saved = $this->saveContent($user, $source['id'], B::minimal());
        $sourceVersion = $this->storedVersion($source['id']);

        $response = $this->copy($user, $source['id'], 'Copy', B::sample());

        self::assertSame(201, $response->getStatusCode(), $response->getContent(false));
        self::assertStringContainsString('application/ld+json', $response->getHeaders()['content-type'][0]);
        $body = $this->panelBody($response);
        self::assertNotSame($source['id'], $body['id']);
        self::assertSame('Copy', $body['name']);
        self::assertSame(2, $body['version']);
        self::assertSame(2, $body['content']['layoutVersion']);
        self::assertSame([], $body['shortCircuits']);
        self::assertCount(3, $body['content']['wires']);
        self::assertSame(24, $body['content']['railWidthModules']);
        self::assertSame(2, $this->panelRow($body['id'])?->version);
        self::assertSame(3, $this->countRows('panel_wire', $body['id']));
        self::assertSame(1, $this->countRows('din_rail', $body['id']));
        self::assertSame($user->id->toRfc4122(), $this->panelRow($body['id'])?->owner->id->toRfc4122());
        // GET returns the same content
        $get = $this->panelBody($this->panelApi('GET', '/panels/' . $body['id'], $user));
        self::assertEquals($body['content'], $get['content']);
        // The source is untouched.
        self::assertSame($sourceVersion, $this->storedVersion($source['id']));
        $sourceGet = $this->panelBody($this->panelApi('GET', '/panels/' . $source['id'], $user));
        self::assertEquals($saved['content'], $sourceGet['content']);
        self::assertSame('Source', $sourceGet['name']);
        self::assertSame(2, $this->panelCount());
    }

    public function testCopyRegeneratesEveryContentIdSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $source = $this->createPanel($user, 'Source');
        $submitted = B::sample();
        $this->saveContent($user, $source['id'], $submitted);
        $submittedIds = Fixtures::idsIn($submitted);

        $body = $this->copyOk($user, $source['id'], 'Copy', $submitted);

        $newIds = Fixtures::idsIn($body['content']);
        self::assertSame([], array_intersect($submittedIds, $newIds), 'No submitted id is kept.');
        self::assertSame(\count(array_unique($submittedIds)), \count(array_unique($newIds)));
        $sourceContent = $this->panelBody($this->panelApi('GET', '/panels/' . $source['id'], $user))['content'];
        self::assertSame(Fixtures::withoutIds($sourceContent), Fixtures::withoutIds($body['content']), 'Same drawing, references rewritten.');
        // References resolve inside the new panel.
        $known = array_flip($newIds);
        foreach ($body['content']['wires'] as $wire) {
            foreach (['start', 'end'] as $end) {
                foreach (['elementId', 'terminalBlockId', 'cableWireId', 'busbarId'] as $key) {
                    if (isset($wire[$end][$key])) {
                        self::assertArrayHasKey($wire[$end][$key], $known);
                    }
                }
            }
        }
        // The source keeps its own ids.
        self::assertSame(1, $this->sqlInt('SELECT COUNT(*) FROM cable WHERE id = ?', [B::uuid(10)]));
        self::assertSame(4, $this->sqlInt('SELECT COUNT(*) FROM cable'));
    }

    public function testCopyUsesSubmittedContentNotStoredOneSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $source = $this->createPanel($user, 'Source');
        $this->saveContent($user, $source['id'], B::sample());

        $body = $this->copyOk($user, $source['id'], 'Unsaved edit', B::minimal());

        self::assertSame([], $body['content']['wires']);
        self::assertSame([], $body['content']['rails']);
        self::assertSame(3, $this->countRows('panel_wire', $source['id']));
        self::assertSame(0, $this->countRows('panel_wire', $body['id']));
    }

    public function testCopyReturnsShortCircuitWarningSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $source = $this->createPanel($user, 'Source');
        $content = B::minimal();
        $content['inputCables'] = [B::inputCable(10, [B::uuid(11), B::uuid(12)])];
        $content['wires'] = [B::wire(40, B::cableWireEnd(11), B::cableWireEnd(12))];

        $body = $this->copyOk($user, $source['id'], 'Shorted', $content);

        self::assertSame(2, $body['version'], 'Saved despite the short circuit.');
        self::assertCount(1, $body['shortCircuits']);
        $group = $body['shortCircuits'][0];
        self::assertCount(2, $group['sources']);
        self::assertSame([$body['content']['wires'][0]['id']], $group['wireIds']);
        $newCableWires = array_column($body['content']['inputCables'][0]['wires'], 'id');
        self::assertEqualsCanonicalizing($newCableWires, $group['sources'], 'The warning refers to the NEW ids.');
    }

    public function testCopyNameIsTrimmedSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $source = $this->createPanel($user, 'Source');

        $body = $this->copyOk($user, $source['id'], '  Padded  ', B::minimal());

        self::assertSame('Padded', $body['name']);
    }

    public function testCopyWithNameOfTrashedPanelSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $source = $this->createPanel($user, 'Source');
        $old = $this->createPanel($user, 'Taken');
        $this->panelApi('DELETE', '/panels/' . $old['id'], $user);

        $body = $this->copyOk($user, $source['id'], 'Taken', B::minimal());

        self::assertSame('Taken', $body['name']);
    }

    public function testCopyNameOfAnotherUsersPanelSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $this->createPanel($this->createVerifiedUser(), 'Shared name');
        $source = $this->createPanel($user, 'Source');

        self::assertSame('Shared name', $this->copyOk($user, $source['id'], 'Shared name', B::minimal())['name']);
    }

    // ---- Error: 401 / 404

    public function testCopyUnauthorizedError(): void
    {
        $user = $this->createVerifiedUser();
        $source = $this->createPanel($user, 'Source');

        $response = $this->panelApi('POST', '/panels/' . $source['id'] . '/copy', null, ['name' => 'Copy', 'content' => B::minimal()]);

        self::assertSame(401, $response->getStatusCode());
        self::assertSame(1, $this->panelCount());
    }

    public function testCopyMissingSourceError(): void
    {
        $user = $this->createVerifiedUser();

        self::assertSame(404, $this->copy($user, self::MISSING_ID, 'Copy', B::minimal())->getStatusCode());
        self::assertSame(0, $this->panelCount());
    }

    public function testCopyForeignSourceError(): void
    {
        $source = $this->createPanel($this->createVerifiedUser(), 'Foreign');
        $user = $this->createVerifiedUser();

        self::assertSame(404, $this->copy($user, $source['id'], 'Copy', B::minimal())->getStatusCode());
        self::assertSame(1, $this->panelCount());
    }

    public function testCopyTrashedSourceError(): void
    {
        $user = $this->createVerifiedUser();
        $source = $this->createPanel($user, 'Source');
        $this->panelApi('DELETE', '/panels/' . $source['id'], $user);

        self::assertSame(404, $this->copy($user, $source['id'], 'Copy', B::minimal())->getStatusCode());
        self::assertSame(1, $this->panelCount());
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function invalidBodies(): iterable
    {
        yield 'blank name' => ['blank name', ['name' => '', 'content' => B::minimal()]];
        yield 'too long name' => ['long name', ['name' => str_repeat('x', 101), 'content' => B::minimal()]];
        yield 'content violation' => ['content', ['name' => 'X', 'content' => B::with(B::minimal(), ['railWidthModules' => 999])]];
        yield 'downgrade' => ['downgrade', ['name' => 'X', 'content' => B::with(B::minimal(), ['layoutVersion' => 1])]];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('invalidBodies')]
    public function testCopyForeignSourceIs404BeforeBodyValidationError(string $_case, array $body): void
    {
        $source = $this->createPanel($this->createVerifiedUser(), 'Foreign');
        $user = $this->createVerifiedUser();

        $response = $this->panelApi('POST', '/panels/' . $source['id'] . '/copy', $user, $body);

        self::assertSame(404, $response->getStatusCode(), $response->getContent(false));
    }

    public function testCopyMissingSourceWithInvalidNameIs404Error(): void
    {
        $user = $this->createVerifiedUser();

        self::assertSame(404, $this->copy($user, self::MISSING_ID, '', B::minimal())->getStatusCode());
    }

    // ---- Error: 422 name

    /** @return iterable<string, array{string, string, array<string, scalar>}> */
    public static function invalidNames(): iterable
    {
        yield 'empty' => ['', 'name.blank', []];
        yield 'blank' => ['   ', 'name.blank', []];
        yield '101 characters' => [str_repeat('x', 101), 'name.too_long', ['max' => 100]];
        yield 'leading NBSP' => ["\u{00A0}Main", 'name.surrounding_whitespace', []];
        yield 'control character' => ["Ma\u{0007}in", 'name.control_characters', []];
    }

    /** @param array<string, scalar> $parameters */
    #[DataProvider('invalidNames')]
    public function testCopyInvalidNameError(string $name, string $code, array $parameters): void
    {
        $user = $this->createVerifiedUser();
        $source = $this->createPanel($user, 'Source');

        $response = $this->copy($user, $source['id'], $name, B::minimal());

        self::assertSame([['code' => $code, 'parameters' => $parameters]], $this->violationCodesAt($response, 'name'));
        self::assertSame(1, $this->panelCount());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function malformedBodies(): iterable
    {
        yield 'name is a number' => [['name' => 5, 'content' => 'minimal'], 'name'];
        yield 'name is null' => [['name' => null, 'content' => 'minimal'], 'name'];
        yield 'name is missing' => [['content' => 'minimal'], 'name'];
        yield 'content is missing' => [['name' => 'X'], 'content'];
        yield 'content is a string' => [['name' => 'X', 'content' => 'nope'], 'content.rails'];
        yield 'content is null' => [['name' => 'X', 'content' => null], 'content.rails'];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('malformedBodies')]
    public function testCopyMalformedBodyError(array $body, string $path): void
    {
        $user = $this->createVerifiedUser();
        $source = $this->createPanel($user, 'Source');
        if (($body['content'] ?? null) === 'minimal') {
            $body['content'] = B::minimal();
        }

        $response = $this->panelApi('POST', '/panels/' . $source['id'] . '/copy', $user, $body);

        self::assertSame(422, $response->getStatusCode(), $response->getContent(false));
        self::assertContains($path, $this->violationPaths($response), $response->getContent(false));
        self::assertSame(1, $this->panelCount());
    }

    // ---- Error: 422 content

    public function testCopyContentViolationsRefToSubmittedContentError(): void
    {
        $user = $this->createVerifiedUser();
        $source = $this->createPanel($user, 'Source');
        $cases = iterator_to_array(PanelContentCases::invalid());
        [$content] = $cases['element overlaps element'];

        $response = $this->copy($user, $source['id'], 'Copy', $content);

        self::assertSame(
            [['code' => 'rail.overlap', 'parameters' => []]],
            $this->violationCodesAt($response, 'content.rails[0].elements[1].offsetModules'),
        );
        self::assertSame(1, $this->panelCount(), 'Nothing persisted.');
        self::assertSame(0, $this->sqlInt('SELECT COUNT(*) FROM din_rail'));
    }

    public function testCopyContentViolationCarriesSubmittedIdError(): void
    {
        $user = $this->createVerifiedUser();
        $source = $this->createPanel($user, 'Source');
        $content = B::with(B::minimal(), ['railWidthModules' => 61]);

        $response = $this->copy($user, $source['id'], 'Copy', $content);

        self::assertSame(
            [['code' => 'value.out_of_range', 'parameters' => ['min' => 1, 'max' => 60]]],
            $this->violationCodesAt($response, 'content.railWidthModules'),
        );
        self::assertSame(1, $this->panelCount());
    }

    public function testCopyDuplicateIdsInContentError(): void
    {
        $user = $this->createVerifiedUser();
        $source = $this->createPanel($user, 'Source');
        $content = B::minimal();
        $content['inputCables'][] = $content['inputCables'][0];

        $response = $this->copy($user, $source['id'], 'Copy', $content);

        self::assertContains('id.duplicate', array_column($this->violations($response), 'code'));
        self::assertSame(1, $this->panelCount());
    }

    public function testCopyLayoutVersionDowngradeError(): void
    {
        $user = $this->createVerifiedUser();
        $source = $this->createPanel($user, 'Source');

        $response = $this->copy($user, $source['id'], 'Copy', B::with(B::minimal(), ['layoutVersion' => 1]));

        self::assertSame(
            [['code' => 'layout_version.downgrade', 'parameters' => ['current' => 2]]],
            $this->violationCodesAt($response, 'content.layoutVersion'),
        );
        self::assertSame(1, $this->panelCount());
    }

    public function testCopyLayoutVersionOutOfRangeError(): void
    {
        $user = $this->createVerifiedUser();
        $source = $this->createPanel($user, 'Source');

        $response = $this->copy($user, $source['id'], 'Copy', B::with(B::minimal(), ['layoutVersion' => 3]));

        self::assertSame(
            [['code' => 'value.out_of_range', 'parameters' => ['min' => 1, 'max' => 2]]],
            $this->violationCodesAt($response, 'content.layoutVersion'),
        );
    }

    // ---- Error: 409

    public function testCopyNameConflictError(): void
    {
        $user = $this->createVerifiedUser();
        $source = $this->createPanel($user, 'Source');
        $this->createPanel($user, 'Taken');

        $response = $this->copy($user, $source['id'], '  taken ', B::sample());

        $this->assertPanelProblem($response, 409, 'panel_name_conflict');
        self::assertSame(2, $this->panelCount());
        self::assertSame(0, $this->sqlInt('SELECT COUNT(*) FROM panel_wire'));
    }

    public function testCopyWithOwnSourceNameConflictsError(): void
    {
        $user = $this->createVerifiedUser();
        $source = $this->createPanel($user, 'Source');

        $this->assertPanelProblem($this->copy($user, $source['id'], 'SOURCE', B::minimal()), 409, 'panel_name_conflict');
        self::assertSame(1, $this->panelCount());
    }

    // ---- Error: 413 / 429

    public function testCopyBodyOverSixMebibytesError(): void
    {
        $user = $this->createVerifiedUser();
        $source = $this->createPanel($user, 'Source');

        $response = $this->copyWithLength($user, $source['id'], 6 * 1024 * 1024 + 1);

        self::assertSame(413, $response->getStatusCode(), (string) $response->getContent());
        self::assertStringContainsString('application/problem+json', (string) $response->headers->get('Content-Type'));
        $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame('payload_too_large', $data['type']);
        self::assertSame(413, $data['status']);
        self::assertSame(1, $this->panelCount());
    }

    public function testCopyBodyOfExactlySixMebibytesPassesTheCapSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $source = $this->createPanel($user, 'Source');

        $response = $this->copyWithLength($user, $source['id'], 6 * 1024 * 1024);

        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testCopyOverTheSaveLimitError(): void
    {
        $user = $this->createVerifiedUser();
        $source = $this->createPanel($user, 'Source');
        $this->exhaust($user);

        $response = $this->copy($user, $source['id'], 'Copy', B::minimal());

        self::assertSame(429, $response->getStatusCode());
        self::assertSame('rate_limited', $this->json($response)['type']);
        self::assertGreaterThanOrEqual(1, (int) ($response->getHeaders(false)['retry-after'][0] ?? 0));
        self::assertSame(1, $this->panelCount());
    }

    public function testCopySharesTheSaveLimitSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $other = $this->createVerifiedUser();
        $source = $this->createPanel($other, 'Source');
        $this->exhaust($user);

        self::assertSame(201, $this->copy($other, $source['id'], 'Copy', B::minimal())->getStatusCode());
    }

    // ---- helpers

    /** @param array<string, mixed> $content */
    private function copy(User $user, string $sourceId, string $name, array $content): \Symfony\Contracts\HttpClient\ResponseInterface
    {
        return $this->panelApi('POST', '/panels/' . $sourceId . '/copy', $user, ['name' => $name, 'content' => $content]);
    }

    /**
     * @param array<string, mixed> $content
     *
     * @return PanelBody
     */
    private function copyOk(User $user, string $sourceId, string $name, array $content): array
    {
        $response = $this->copy($user, $sourceId, $name, $content);
        self::assertSame(201, $response->getStatusCode(), $response->getContent(false));

        return $this->panelBody($response);
    }

    /** A copy request that declares a Content-Length (the test client would not pass the header on). */
    private function copyWithLength(User $user, string $sourceId, int $length): Response
    {
        $browser = $this->client->getKernelBrowser();
        $browser->request('POST', self::BASE . '/panels/' . $sourceId . '/copy', [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => self::LD,
            'HTTP_AUTHORIZATION' => 'Bearer ' . $this->bearerFor($user),
            'HTTP_ORIGIN' => self::ORIGIN,
            'CONTENT_LENGTH' => (string) $length,
        ], json_encode(['name' => 'Copy', 'content' => B::minimal()], JSON_THROW_ON_ERROR));

        return $browser->getResponse();
    }

    private function exhaust(User $user): void
    {
        /** @var \Symfony\Component\RateLimiter\RateLimiterFactoryInterface $factory */
        $factory = static::getContainer()->get('limiter.panel_save_user');
        self::assertTrue($factory->create($user->id->toRfc4122())->consume(60)->isAccepted());
    }

    private function panelCount(): int
    {
        return $this->sqlInt('SELECT COUNT(*) FROM panel');
    }
}
