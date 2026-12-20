<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Updater\Contract;

/**
 * Host boundary for versioned release directories and atomic active-pointer changes.
 *
 * The caller must hold the deployment-wide updater lock around every mutation.
 * Implementations must fail closed when the filesystem cannot provide the
 * required same-filesystem rename and symlink semantics.
 */
interface ReleaseManager
{
    /** Create a new private staging directory and return its canonical path. */
    public function createStagingDirectory(string $releaseId): string;

    /** Remove an unused private staging directory without following links. */
    public function discardStagingDirectory(string $stagingDirectory): void;

    /**
     * Remove an inactive versioned release left behind before activation.
     * Implementations must reject the active release and validate the complete
     * release tree before removal; a missing release is an idempotent no-op.
     */
    public function discardInactiveRelease(string $releasePath): void;

    /**
     * Move a completed staging directory into its immutable versioned location.
     * The destination must not already exist.
     */
    public function promoteStagingDirectory(string $stagingDirectory, string $releaseId): string;

    /** Return a canonical versioned release path, or null when that release does not exist. */
    public function findRelease(string $releaseId): ?string;

    /** Return the canonical active release path, or null when no pointer exists. */
    public function activeRelease(): ?string;

    /**
     * Atomically point the active pointer at an existing release. Repeating
     * activation of the same release must be safe for crash recovery.
     * Calling this with the previous release is the pointer part of rollback;
     * data recovery remains a separate coordinated operation.
     */
    public function activate(string $releasePath): void;
}
