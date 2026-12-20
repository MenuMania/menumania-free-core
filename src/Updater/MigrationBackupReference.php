<?php

declare(strict_types=1);

namespace MenuMania\\FreeCore\\Updater;

/**
 * Opaque, validated reference to a verified-resource backup.
 *
 * The identifier is not a filesystem path or URL. Storage location and access
 * control remain private to the host adapter.
 */
final class MigrationBackupReference
{
    private string $id;
    private string $resource;
    private int $schemaVersion;
    private string $sha256;

    public function __construct(string $id, string $resource, int $schemaVersion, string $sha256)
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D', $id) !== 1) {
            throw new UpdaterException('The migration backup identifier is invalid.');
        }
        if (preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D', $resource) !== 1) {
            throw new UpdaterException('The migration backup resource is invalid.');
        }
        if ($schemaVersion < 0 || preg_match('/^[a-f0-9]{64}$/D', $sha256) !== 1) {
            throw new UpdaterException('The migration backup metadata is invalid.');
        }

        $this->id = $id;
        $this->resource = $resource;
        $this->schemaVersion = $schemaVersion;
        $this->sha256 = $sha256;
    }

    public function id(): string
    {
        return $this->id;
    }

    public function resource(): string
    {
        return $this->resource;
    }

    public function schemaVersion(): int
    {
        return $this->schemaVersion;
    }

    public function sha256(): string
    {
        return $this->sha256;
    }
}
