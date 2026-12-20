<?php

declare(strict_types=1);

namespace MenuMania\\FreeCore\\Updater;

/**
 * Immutable, declarative description of one data-schema migration.
 *
 * This value object contains no executable migration code and performs no
 * persistence. Host-specific execution and recovery remain separate adapters.
 */
final class MigrationStep
{
    private string $id;
    private string $resource;
    private int $fromVersion;
    private int $toVersion;
    private int $requiredFreeBytes;

    public function __construct(
        string $id,
        string $resource,
        int $fromVersion,
        int $toVersion,
        int $requiredFreeBytes
    ) {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D', $id) !== 1) {
            throw new UpdaterException('The migration identifier is invalid.');
        }
        if (preg_match('/^[a-z][a-z0-9_.-]{0,63}$/D', $resource) !== 1) {
            throw new UpdaterException('The migration resource identifier is invalid.');
        }
        if ($fromVersion < 0 || $toVersion <= $fromVersion) {
            throw new UpdaterException('The migration schema version range is invalid.');
        }
        if ($requiredFreeBytes < 0) {
            throw new UpdaterException('The migration free-space requirement is invalid.');
        }

        $this->id = $id;
        $this->resource = $resource;
        $this->fromVersion = $fromVersion;
        $this->toVersion = $toVersion;
        $this->requiredFreeBytes = $requiredFreeBytes;
    }

    public function id(): string
    {
        return $this->id;
    }

    public function resource(): string
    {
        return $this->resource;
    }

    public function fromVersion(): int
    {
        return $this->fromVersion;
    }

    public function toVersion(): int
    {
        return $this->toVersion;
    }

    public function requiredFreeBytes(): int
    {
        return $this->requiredFreeBytes;
    }
}
