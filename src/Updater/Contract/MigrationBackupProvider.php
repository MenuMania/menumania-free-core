<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Updater\Contract;

use MenuMania\FreeCore\Updater\MigrationBackupReference;

/**
 * Host adapter for a complete, independently verifiable resource backup.
 *
 * create() must return only after a complete backup has been written.
 * verify() must fail closed on missing, corrupt, incompatible or inaccessible
 * backup data. restore() must be retry-safe/idempotent because crash recovery may
 * repeat it after a partial multi-resource restore. It must restore the referenced
 * resource and source schema version; the caller verifies exact restored contents
 * and schema before leaving maintenance. Non-idempotent adapters must provide an
 * atomic or resumable restore mechanism with equivalent retry safety.
 */
interface MigrationBackupProvider
{
    public function create(string $resource, int $schemaVersion): MigrationBackupReference;

    public function verify(MigrationBackupReference $backup): void;

    public function restore(MigrationBackupReference $backup): void;

    /** Throw unless the resource has been restored to the backup's exact source schema and contents. */
    public function verifyRestored(MigrationBackupReference $backup): void;
}
