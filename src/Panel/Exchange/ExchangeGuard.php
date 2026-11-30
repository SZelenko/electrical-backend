<?php

declare(strict_types=1);

namespace App\Panel\Exchange;

use App\Auth\AuthError;
use App\Auth\AuthException;
use App\Entity\User;
use App\Pdf\PdfExportPermit;
use Psr\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Protection of the expensive bulk operations (same mechanism as PdfExportGuard): an archive import has its
 * own per-user rate limit, at most one at a time per user and SLOTS at once across all users; export-all has
 * its own stricter rate limit. A refusal is the auth catalogue's `rate_limited` problem (429 with `Retry-After`).
 */
final readonly class ExchangeGuard
{
    private const int LOCK_TTL_SECONDS = 120;
    private const int BUSY_RETRY_AFTER_SECONDS = 10;
    private const int SLOTS = 2;

    public function __construct(
        private RateLimiterFactoryInterface $panelImportArchiveUserLimiter,
        private RateLimiterFactoryInterface $panelExportAllUserLimiter,
        private LockFactory $lockFactory,
        private ClockInterface $clock,
    ) {}

    /** The caller releases the permit when the import is over (it also expires and is released on destruction). */
    public function acquireArchiveImport(User $owner): PdfExportPermit
    {
        $key = $owner->id->toRfc4122();
        $this->consume($this->panelImportArchiveUserLimiter, $key);

        $lock = $this->lockFactory->createLock('panel-import-archive-' . $key, self::LOCK_TTL_SECONDS);
        if (!$lock->acquire()) {
            throw new AuthException(AuthError::RateLimited, self::BUSY_RETRY_AFTER_SECONDS);
        }

        for ($slot = 0; $slot < self::SLOTS; ++$slot) {
            $slotLock = $this->lockFactory->createLock('panel-import-archive-slot-' . $slot, self::LOCK_TTL_SECONDS);
            if ($slotLock->acquire()) {
                return new PdfExportPermit($lock, $slotLock);
            }
        }

        $lock->release();

        throw new AuthException(AuthError::RateLimited, self::BUSY_RETRY_AFTER_SECONDS);
    }

    public function checkExportAll(User $owner): void
    {
        $this->consume($this->panelExportAllUserLimiter, $owner->id->toRfc4122());
    }

    private function consume(RateLimiterFactoryInterface $factory, string $key): void
    {
        $limit = $factory->create($key)->consume();
        if (!$limit->isAccepted()) {
            throw new AuthException(AuthError::RateLimited, max(1, $limit->getRetryAfter()->getTimestamp() - $this->clock->now()->getTimestamp()));
        }
    }
}
