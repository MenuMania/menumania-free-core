<?php

declare(strict_types=1);

namespace MenuMania\\FreeCore\\Tests\\Updater;

use MenuMania\\FreeCore\\Updater\\MigrationBackupReference;
use MenuMania\\FreeCore\\Updater\\UpdaterException;
use PHPUnit\\Framework\\TestCase;

final class MigrationBackupReferenceTest extends TestCase
{
    public function testStoresOpaqueBackupMetadataWithoutExposingStoragePath(): void
    {
        $backup = new MigrationBackupReference(
            'backup-20261220-001',
            'menu',
            4,
            str_repeat('a', 64)
        );

        self::assertSame('backup-20261220-001', $backup->id());
        self::assertSame('menu', $backup->resource());
        self::assertSame(4, $backup->schemaVersion());
        self::assertSame(str_repeat('a', 64), $backup->sha256());
    }

    public function testRejectsPathLikeBackupIdentifier(): void
    {
        $this->expectException(UpdaterException::class);
        new MigrationBackupReference('../backup', 'menu', 1, str_repeat('a', 64));
    }

    public function testRejectsInvalidResourceName(): void
    {
        $this->expectException(UpdaterException::class);
        new MigrationBackupReference('backup-1', '../menu', 1, str_repeat('a', 64));
    }

    public function testRejectsInvalidSchemaVersionOrChecksum(): void
    {
        $this->expectException(UpdaterException::class);
        new MigrationBackupReference('backup-1', 'menu', -1, 'not-a-checksum');
    }
}
