<?php

declare(strict_types=1);

namespace App\Pdf;

use Symfony\Component\Lock\SharedLockInterface;

/** The per-user lock and the global render slot held by one export; released together. */
final readonly class PdfExportPermit
{
    public function __construct(
        private SharedLockInterface $userLock,
        private SharedLockInterface $slotLock,
    ) {}

    public function release(): void
    {
        try {
            $this->slotLock->release();
        } finally {
            $this->userLock->release();
        }
    }
}
