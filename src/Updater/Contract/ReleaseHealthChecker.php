<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Updater\Contract;

/**
 * Host-specific post-switch health check for an installed release.
 */
interface ReleaseHealthChecker
{
    /** Throw unless the active release is healthy and reports the expected version. */
    public function verify(string $releasePath, string $expectedVersion): void;
}
