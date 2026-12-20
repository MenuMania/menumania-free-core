<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Updater\Contract;

/**
 * Deployment-wide exclusive lock for updater mutations.
 *
 * Every process that can stage/promote/activate releases or migrate persistent
 * data must use the same lock implementation and lock identity.
 */
interface UpdaterLock
{
    /** Acquire the exclusive lock without waiting; fail if another updater holds it. */
    public function acquire(): void;

    /** Release the lock held by this instance. Releasing an unheld lock is a no-op. */
    public function release(): void;

    /** Whether this instance currently owns the lock. */
    public function isHeld(): bool;
}
