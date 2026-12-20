<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Updater\Contract;

use MenuMania\FreeCore\Updater\PackageArchiveEntry;
use MenuMania\FreeCore\Updater\PackageManifest;

/**
 * An opened, immutable view of one local update package.
 *
 * Implementations must keep inspection and extraction bound to the same
 * underlying package snapshot. extractValidated() must re-check each file's
 * size and SHA-256 while streaming it into the private staging directory,
 * reject links/special entries and never write outside that directory.
 */
interface PackageArchiveSnapshot
{
    /** @return iterable<PackageArchiveEntry> */
    public function entries(): iterable;

    /**
     * Extract only files declared in the signed manifest and accepted by the
     * host-controlled path allowlist. The staging directory must already
     * exist, be private, and be on the target release filesystem.
     *
     * @param string[] $allowedPathPrefixes
     */
    public function extractValidated(
        string $stagingDirectory,
        PackageManifest $manifest,
        array $allowedPathPrefixes
    ): void;

    /** Release the underlying package handle and associated resources. */
    public function close(): void;
}
