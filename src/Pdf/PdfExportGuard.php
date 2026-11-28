<?php

declare(strict_types=1);

namespace App\Pdf;

use App\Auth\AuthError;
use App\Auth\AuthException;
use App\Entity\User;
use Psr\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * Protection of the expensive export: per user 10 exports per minute and at most one at a time, and
 * globally at most SLOTS exports rendering at once (fixed advisory-lock keys).
 * A refusal is the auth catalogue's `rate_limited` problem (429 with `Retry-After`).
 */
final readonly class PdfExportGuard
{
    private const int LOCK_TTL_SECONDS = 120;
    private const int BUSY_RETRY_AFTER_SECONDS = 5;
    private const int SLOTS = 2;

    public function __construct(
        private RateLimiterFactoryInterface $panelPdfUserLimiter,
        private LockFactory $lockFactory,
        private ClockInterface $clock,
    ) {}

    /** The caller must release the returned permit when the export is over (it also expires and is released on destruction). */
    public function acquire(User $owner): PdfExportPermit
    {
        $key = $owner->id->toRfc4122();

        $limit = $this->panelPdfUserLimiter->create($key)->consume();
        if (!$limit->isAccepted()) {
            throw new AuthException(AuthError::RateLimited, max(1, $limit->getRetryAfter()->getTimestamp() - $this->clock->now()->getTimestamp()));
        }

        $lock = $this->lockFactory->createLock('pdf-export-' . $key, self::LOCK_TTL_SECONDS);
        if (!$lock->acquire()) {
            throw new AuthException(AuthError::RateLimited, self::BUSY_RETRY_AFTER_SECONDS);
        }

        for ($slot = 0; $slot < self::SLOTS; ++$slot) {
            $slotLock = $this->lockFactory->createLock('pdf-export-slot-' . $slot, self::LOCK_TTL_SECONDS);
            if ($slotLock->acquire()) {
                return new PdfExportPermit($lock, $slotLock);
            }
        }

        $lock->release();

        throw new AuthException(AuthError::RateLimited, self::BUSY_RETRY_AFTER_SECONDS);
    }
}
