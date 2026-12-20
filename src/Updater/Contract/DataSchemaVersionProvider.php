<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Updater\Contract;

/**
 * Host adapter for reading and verifying persistent data-schema versions.
 */
interface DataSchemaVersionProvider
{
    /** @return array<string, int> Resource name => current schema version. */
    public function currentVersions(): array;

    /**
     * Throw unless every resource is at the exact expected schema version.
     *
     * @param array<string, int> $expectedVersions
     */
    public function verifyVersions(array $expectedVersions): void;
}
