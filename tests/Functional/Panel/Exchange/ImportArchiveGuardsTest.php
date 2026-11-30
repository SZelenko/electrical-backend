<?php

declare(strict_types=1);

namespace App\Tests\Functional\Panel\Exchange;

use App\Auth\AuthError;
use App\Panel\Exchange\PanelArchiveImporter;
use App\Tests\Support\PanelExchangeFixtures as Fixtures;
use App\Tests\Support\ZipBuilder;

/** The size caps and the abuse guards of the bulk import. */
final class ImportArchiveGuardsTest extends ArchiveApiTestCase
{
    private const int MIB = 1024 * 1024;

    // ---- Success

    public function testArchiveLimiterAllowsThreeArchivesAndTheLockIsReleasedSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $zip = ZipBuilder::build(['a.json' => $this->panelFile()]);

        foreach ([1, 2, 3] as $_) {
            self::assertSame(200, $this->importZip($user, $zip)->getStatusCode());
            self::assertTrue($this->isImportLockFree($user->id->toRfc4122()), 'The per-user lock is released after each import.');
            self::assertTrue($this->isImportLockFree('slot-0') && $this->isImportLockFree('slot-1'), 'The global slot is released too.');
        }

        self::assertSame(3, $this->panelCount());
    }

    public function testArchiveAboveTheJsonCapButUnderFiftyMebibytesPassesTheEdgeSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $zip = ZipBuilder::build(['a.json' => $this->panelFile()]);

        $response = $this->importWithLength($user, $zip, 7 * self::MIB, 'application/zip');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(1, $this->panelCount());
    }

    public function testArchiveOfExactlyTheLimitDeclaredPassesTheEdgeSuccess(): void
    {
        $user = $this->createVerifiedUser();

        $response = $this->importWithLength($user, ZipBuilder::build(['a.json' => $this->panelFile()]), PanelArchiveImporter::MAX_ARCHIVE_BYTES, 'application/zip');

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    }

    public function testZipImportIsNotLimitedByTheSavingLimiterSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $this->exhaustLimiter($user, 'panel_save_user', 60);

        $zip = $this->importZip($user, ZipBuilder::build(['a.json' => $this->panelFile()]));
        $json = $this->importRaw($user, $this->panelFile('Single'));

        self::assertSame(200, $zip->getStatusCode(), $zip->getContent(false));
        self::assertSame(429, $json->getStatusCode(), 'A single file is still limited by the saving limiter.');
    }

    public function testJsonImportIsNotLimitedByTheArchiveLimiterSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $this->exhaustLimiter($user, 'panel_import_archive_user', 3);

        $json = $this->importRaw($user, $this->panelFile('Single'));

        self::assertSame(201, $json->getStatusCode(), $json->getContent(false));
    }

    public function testLimitersArePerUserSuccess(): void
    {
        $busy = $this->createVerifiedUser();
        $other = $this->createVerifiedUser();
        $this->exhaustLimiter($busy, 'panel_import_archive_user', 3);

        $response = $this->importZip($other, ZipBuilder::build(['a.json' => $this->panelFile()]));

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
    }

    // ---- Error: 413

    public function testArchiveDeclaringMoreThanFiftyMebibytesError(): void
    {
        $user = $this->createVerifiedUser();

        $response = $this->importWithLength($user, ZipBuilder::build(['a.json' => $this->panelFile()]), PanelArchiveImporter::MAX_ARCHIVE_BYTES + 1, 'application/zip');

        $this->assertPayloadTooLarge($response);
        self::assertSame(0, $this->panelCount());
    }

    public function testXZipCompressedDeclaringMoreThanFiftyMebibytesError(): void
    {
        $user = $this->createVerifiedUser();

        $response = $this->importWithLength($user, 'x', PanelArchiveImporter::MAX_ARCHIVE_BYTES + 1, 'application/x-zip-compressed');

        $this->assertPayloadTooLarge($response);
    }

    public function testArchiveBodyAboveFiftyMebibytesWithoutDeclaredLengthError(): void
    {
        $user = $this->createVerifiedUser();
        $body = str_repeat("\0", PanelArchiveImporter::MAX_ARCHIVE_BYTES + 1);

        $response = $this->importWithLength($user, $body, null, 'application/zip');

        $this->assertPayloadTooLarge($response);
        self::assertSame(0, $this->panelCount());
        self::assertTrue($this->isImportLockFree($user->id->toRfc4122()), 'The lock is released after a refused body.');
        self::assertSame([], array_filter($this->exchangeTempFiles(), static fn(string $f): bool => str_contains($f, 'import-')), 'The partial spool file is deleted.');
    }

    public function testJsonBodyDeclaringMoreThanSixMebibytesStaysRefusedError(): void
    {
        $user = $this->createVerifiedUser();

        $response = $this->importWithLength($user, Fixtures::raw('valid/minimal.json'), 6 * self::MIB + 1, 'application/json');

        $this->assertPayloadTooLarge($response);
    }

    public function testJsonBodyOfAnArchiveSizeIsNotAnArchiveError(): void
    {
        $user = $this->createVerifiedUser();

        $response = $this->importWithLength($user, $this->panelFile(), 7 * self::MIB, 'application/json; charset=utf-8');

        $this->assertPayloadTooLarge($response);
    }

    // ---- Error: 429

    public function testFourthArchiveWithinTenMinutesIsRateLimitedError(): void
    {
        $user = $this->createVerifiedUser();
        $zip = ZipBuilder::build(['a.json' => $this->panelFile()]);
        foreach ([1, 2, 3] as $_) {
            self::assertSame(200, $this->importZip($user, $zip)->getStatusCode());
        }

        $response = $this->importZip($user, $zip);

        $this->assertProblem($response, AuthError::RateLimited);
        $retryAfter = $response->getHeaders(false)['retry-after'][0] ?? null;
        self::assertNotNull($retryAfter);
        self::assertGreaterThan(0, (int) $retryAfter);
        self::assertLessThanOrEqual(1200, (int) $retryAfter, 'Within the ten minute window (sliding).');
        self::assertSame(3, $this->panelCount());
        self::assertTrue($this->isImportLockFree($user->id->toRfc4122()), 'A refused request holds no lock.');
    }

    public function testRefusedArchiveStillConsumesTheArchiveLimitError(): void
    {
        $user = $this->createVerifiedUser();
        foreach ([1, 2, 3] as $_) {
            $this->importZip($user, 'not a zip');
        }

        $response = $this->importZip($user, ZipBuilder::build(['a.json' => $this->panelFile()]));

        self::assertSame(429, $response->getStatusCode(), 'Broken archives count too: they cost a spool and an open.');
    }

    public function testOtherArchiveImportOfTheUserRunningIsRateLimitedError(): void
    {
        $user = $this->createVerifiedUser();
        $lock = $this->holdImportLock($user->id->toRfc4122());

        $response = $this->importZip($user, ZipBuilder::build(['a.json' => $this->panelFile()]));

        $this->assertProblem($response, AuthError::RateLimited);
        self::assertSame('10', $response->getHeaders(false)['retry-after'][0] ?? null);
        self::assertTrue($lock->isAcquired(), 'The refused request must not release the lock of the running import.');
        self::assertSame(0, $this->panelCount());
        $lock->release();
    }

    public function testBusyLockOfAnotherUserDoesNotBlockSuccess(): void
    {
        $busy = $this->createVerifiedUser();
        $other = $this->createVerifiedUser();
        $lock = $this->holdImportLock($busy->id->toRfc4122());

        $response = $this->importZip($other, ZipBuilder::build(['a.json' => $this->panelFile()]));

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        $lock->release();
    }

    public function testBothGlobalSlotsBusyIsRateLimitedError(): void
    {
        $user = $this->createVerifiedUser();
        $slot0 = $this->holdImportLock('slot-0');
        $slot1 = $this->holdImportLock('slot-1');

        $response = $this->importZip($user, ZipBuilder::build(['a.json' => $this->panelFile()]));

        $this->assertProblem($response, AuthError::RateLimited);
        self::assertSame('10', $response->getHeaders(false)['retry-after'][0] ?? null);
        self::assertTrue($this->isImportLockFree($user->id->toRfc4122()), 'The user lock taken for the attempt is released again.');
        self::assertSame(0, $this->panelCount());
        $slot0->release();
        $slot1->release();
    }

    public function testOneFreeGlobalSlotIsEnoughSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $slot0 = $this->holdImportLock('slot-0');

        $response = $this->importZip($user, ZipBuilder::build(['a.json' => $this->panelFile()]));

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertTrue($slot0->isAcquired(), 'The slot of the other import is untouched.');
        self::assertTrue($this->isImportLockFree('slot-1'), 'The used slot is released.');
        $slot0->release();
    }

    public function testLocksAreReleasedAfterAnArchiveLevelRefusalError(): void
    {
        $user = $this->createVerifiedUser();

        self::assertSame(422, $this->importZip($user, 'not a zip')->getStatusCode());

        self::assertTrue($this->isImportLockFree($user->id->toRfc4122()));
        self::assertTrue($this->isImportLockFree('slot-0') && $this->isImportLockFree('slot-1'));
    }

    public function testSingleFileImportTakesNoArchiveLockSuccess(): void
    {
        $user = $this->createVerifiedUser();
        $lock = $this->holdImportLock($user->id->toRfc4122());
        $slot0 = $this->holdImportLock('slot-0');
        $slot1 = $this->holdImportLock('slot-1');

        $response = $this->importRaw($user, $this->panelFile());

        self::assertSame(201, $response->getStatusCode(), $response->getContent(false));
        $lock->release();
        $slot0->release();
        $slot1->release();
    }

    private function assertPayloadTooLarge(\Symfony\Component\HttpFoundation\Response $response): void
    {
        self::assertSame(413, $response->getStatusCode(), substr((string) $response->getContent(), 0, 300));
        self::assertStringContainsString('application/problem+json', (string) $response->headers->get('Content-Type'));
        $data = json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame('payload_too_large', $data['type']);
        self::assertSame(413, $data['status']);
    }
}
