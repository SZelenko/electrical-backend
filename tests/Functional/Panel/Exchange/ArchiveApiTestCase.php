<?php

declare(strict_types=1);

namespace App\Tests\Functional\Panel\Exchange;

use App\Entity\User;
use App\Tests\Support\PanelExchangeFixtures as Fixtures;
use App\Tests\Support\PanelFileDoc;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Helpers of the bulk (ZIP) import / export tests.
 *
 * @phpstan-type FailedResult array{file: string, status: string, violationCount: int, violations: list<array{propertyPath: string, code: string, message: string, parameters: array<string, scalar>}>}
 * @phpstan-type ImportedResult array{file: string, status: string, panel: array{id: string, name: string, version: int, shortCircuitCount: int}}
 * @phpstan-type Report array{imported: int, failed: int, results: list<array<string, mixed>>}
 */
abstract class ArchiveApiTestCase extends ExchangeApiTestCase
{
    protected const string ZIP = 'application/zip';

    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $path) {
            @unlink($path);
        }
        parent::tearDown();
    }

    /** @param array<string, string> $headers */
    protected function importZip(?User $user, string $zip, array $headers = [], string $contentType = self::ZIP): ResponseInterface
    {
        return $this->importRaw($user, $zip, $headers, $contentType);
    }

    /**
     * Imports an archive, asserts 200 and returns the report.
     *
     * @param array<string, string> $headers
     *
     * @return Report
     */
    protected function importZipOk(User $user, string $zip, array $headers = []): array
    {
        $response = $this->importZip($user, $zip, $headers);
        self::assertSame(200, $response->getStatusCode(), substr($response->getContent(false), 0, 600));
        self::assertStringContainsString('application/json', $response->getHeaders()['content-type'][0]);
        /** @var Report $report */
        $report = $this->json($response);
        self::assertSame(\count($report['results']), $report['imported'] + $report['failed']);

        return $report;
    }

    /**
     * Asserts an archive-level refusal (422 with exactly one violation) and returns the violation.
     *
     * @return array{propertyPath: string, code: string, message: string, parameters: array<string, scalar>}
     */
    protected function archiveRefused(ResponseInterface $response): array
    {
        $violation = $this->singleViolation($response);
        self::assertSame('', $violation['propertyPath']);

        return $violation;
    }

    /**
     * @param array<string, mixed> $result
     *
     * @return ImportedResult
     */
    protected function imported(array $result): array
    {
        self::assertSame('imported', $result['status']);
        /** @var ImportedResult $result */
        return $result;
    }

    /**
     * @param array<string, mixed> $result
     *
     * @return FailedResult
     */
    protected function failed(array $result): array
    {
        self::assertSame('failed', $result['status']);
        /** @var FailedResult $result */
        return $result;
    }

    /** A valid panel file of the given name (the minimal fixture). */
    protected function panelFile(string $name = 'Minimal panel'): string
    {
        return PanelFileDoc::fixture('valid/minimal.json')->with('name', $name)->json();
    }

    /** A panel file with `$count` devices on the same place of one rail: `$count - 1` content violations. */
    protected function overlappingPanelFile(int $count): string
    {
        $elements = [];
        for ($i = 1; $i <= $count; ++$i) {
            $elements[] = [
                'kind' => 'device',
                'id' => \sprintf('b%07d-1111-4111-8111-%012d', $i, $i),
                'offsetModules' => 0,
                'widthModules' => 1,
                'label' => '',
                'marking' => '',
                'sidesSwapped' => false,
                'style' => 'breaker',
                'on' => true,
                'poles' => [['transit' => false]],
            ];
        }
        $rail = ['id' => 'c0000001-1111-4111-8111-000000000001', 'spacingTenths' => 1500, 'elements' => $elements, 'terminalBlocks' => [], 'busbars' => []];

        return PanelFileDoc::fixture('valid/minimal.json')->with('content.rails', [$rail])->json();
    }

    /** @return SharedLockInterface a lock the way a running archive import holds it */
    protected function holdImportLock(string $suffix): SharedLockInterface
    {
        /** @var LockFactory $factory */
        $factory = static::getContainer()->get('lock.factory');
        $lock = $factory->createLock('panel-import-archive-' . $suffix, 60);
        self::assertTrue($lock->acquire(), 'The test could not take the lock ' . $suffix);

        return $lock;
    }

    protected function isImportLockFree(string $suffix): bool
    {
        /** @var LockFactory $factory */
        $factory = static::getContainer()->get('lock.factory');
        $lock = $factory->createLock('panel-import-archive-' . $suffix, 60);
        $free = $lock->acquire();
        $lock->release();

        return $free;
    }

    /** GET /panels/export */
    protected function exportAll(?User $user): ResponseInterface
    {
        $headers = ['Accept' => self::ZIP, 'Origin' => self::ORIGIN];
        if (null !== $user) {
            $headers += ['Authorization' => 'Bearer ' . $this->bearerFor($user)];
        }

        return $this->client->request('GET', self::BASE . '/panels/export', ['headers' => $headers]);
    }

    /**
     * Exports all panels, asserts 200 and returns the archive as an opened ZipArchive.
     *
     * @return array{\ZipArchive, string} the archive and its bytes
     */
    protected function exportAllOk(User $user): array
    {
        $response = $this->exportAll($user);
        self::assertSame(200, $response->getStatusCode(), substr($response->getContent(false), 0, 600));

        return [$this->openZip($response->getContent()), $response->getContent()];
    }

    protected function openZip(string $bytes): \ZipArchive
    {
        $path = tempnam(sys_get_temp_dir(), 'ziptest-');
        self::assertNotFalse($path);
        $this->tempFiles[] = $path;
        file_put_contents($path, $bytes);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($path, \ZipArchive::RDONLY), 'The response is not a valid ZIP archive.');

        return $zip;
    }

    /**
     * @return list<string> the entry names in archive order
     */
    protected function entryNames(\ZipArchive $zip): array
    {
        $names = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $names[] = (string) $zip->getNameIndex($i);
        }

        return $names;
    }

    /**
     * The files left in the exchange scratch directory (they must not outlive a request).
     *
     * @return list<string>
     */
    protected function exchangeTempFiles(): array
    {
        return glob(sys_get_temp_dir() . '/electrical-exchange/*') ?: [];
    }

    /** @return array<string, mixed> the file of the shared fixtures decoded */
    protected function fixtureFile(string $relative): array
    {
        return Fixtures::decode($relative);
    }
}
