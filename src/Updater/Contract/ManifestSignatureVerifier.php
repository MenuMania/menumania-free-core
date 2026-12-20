<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Updater\Contract;

interface ManifestSignatureVerifier
{
    /**
     * Verify a detached signature over the exact canonical manifest bytes.
     *
     * Implementations must fail closed when the configured trust key or
     * cryptographic capability is unavailable.
     */
    public function verify(string $message, string $signature): bool;
}
