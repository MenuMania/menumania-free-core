<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Updater;

use JsonException;

/**
 * Strict, bounded representation of the signed application package manifest.
 *
 * Signature verification is deliberately separate: callers must verify
 * canonicalBytes() with a trusted host key before trusting package contents.
 */
final class PackageManifest
{
    private const MAX_MANIFEST_BYTES = 1048576;
    private const MAX_FILES = 2000;
    private const MAX_FILE_BYTES = 20971520;
    private const MAX_TOTAL_BYTES = 104857600;
    private const MAX_DATA_RESOURCES = 64;
    private const MAX_MIGRATION_STEPS = 256;

    private int $schemaVersion;
    private ?MigrationPlan $migrationPlan;

    /** @var array<string, mixed> */
    private array $data;

    /** @var array<int, array{path: string, size: int, sha256: string}> */
    private array $files;

    /**
     * @param array<string, mixed> $data
     * @param array<int, array{path: string, size: int, sha256: string}> $files
     */
    private function __construct(array $data, array $files, int $schemaVersion, ?MigrationPlan $migrationPlan)
    {
        $this->data = $data;
        $this->files = $files;
        $this->schemaVersion = $schemaVersion;
        $this->migrationPlan = $migrationPlan;
    }

    public static function fromJson(string $json): self
    {
        if ($json === '' || strlen($json) > self::MAX_MANIFEST_BYTES) {
            throw new UpdaterException('The update manifest is empty or exceeds the size limit.');
        }

        try {
            $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new UpdaterException('The update manifest is not valid JSON.', 0, $exception);
        }

        if (!is_array($data) || !isset($data['schema_version']) || !is_int($data['schema_version'])) {
            throw new UpdaterException('The update manifest structure is invalid.');
        }
        /** @var array<string, mixed> $data */
        $schemaVersion = $data['schema_version'];
        if (!in_array($schemaVersion, [1, 2], true)) {
            throw new UpdaterException('The update manifest schema is unsupported.');
        }

        $expectedKeys = ['schema_version', 'package_id', 'source_version', 'target_version', 'min_php_version', 'files'];
        if ($schemaVersion === 2) {
            $expectedKeys[] = 'data_schema';
        }
        self::assertExactKeys($data, $expectedKeys);

        foreach (['package_id', 'source_version', 'target_version', 'min_php_version'] as $field) {
            if (!is_string($data[$field]) || $data[$field] === '') {
                throw new UpdaterException('The update manifest contains an invalid ' . $field . '.');
            }
        }

        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D', $data['package_id']) !== 1) {
            throw new UpdaterException('The update package identifier is invalid.');
        }

        foreach (['source_version', 'target_version'] as $field) {
            if (preg_match('/^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(?:-[0-9A-Za-z.-]+)?$/D', $data[$field]) !== 1) {
                throw new UpdaterException('The update manifest contains an invalid application version.');
            }
        }

        if (version_compare($data['target_version'], $data['source_version'], '<=')) {
            throw new UpdaterException('The target application version must be newer than the source version.');
        }

        if (preg_match('/^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)$/D', $data['min_php_version']) !== 1) {
            throw new UpdaterException('The minimum PHP version is invalid.');
        }

        if (
            !is_array($data['files'])
            || $data['files'] === []
            || array_keys($data['files']) !== range(0, count($data['files']) - 1)
            || count($data['files']) > self::MAX_FILES
        ) {
            throw new UpdaterException('The update manifest file list is empty or exceeds the file limit.');
        }

        $files = [];
        $seen = [];
        $totalBytes = 0;
        foreach ($data['files'] as $file) {
            self::assertExactKeys($file, ['path', 'size', 'sha256']);
            if (!is_array($file)) {
                throw new UpdaterException('An update manifest file entry is invalid.');
            }
            /** @var array<string, mixed> $file */

            if (!is_string($file['path']) || !is_int($file['size']) || !is_string($file['sha256'])) {
                throw new UpdaterException('An update manifest file entry has invalid fields.');
            }

            $path = self::validatePath($file['path']);
            $collisionKey = strtolower($path);
            if (isset($seen[$collisionKey])) {
                throw new UpdaterException('The update manifest contains a duplicate or colliding path.');
            }
            $seen[$collisionKey] = true;

            if ($file['size'] < 0 || $file['size'] > self::MAX_FILE_BYTES) {
                throw new UpdaterException('An update manifest file exceeds the per-file size limit.');
            }
            if (preg_match('/^[a-f0-9]{64}$/D', $file['sha256']) !== 1) {
                throw new UpdaterException('An update manifest file hash is invalid.');
            }

            $totalBytes += $file['size'];
            if ($totalBytes > self::MAX_TOTAL_BYTES) {
                throw new UpdaterException('The update manifest exceeds the total uncompressed size limit.');
            }

            $files[] = ['path' => $path, 'size' => $file['size'], 'sha256' => $file['sha256']];
        }

        $data['files'] = $files;
        $migrationPlan = $schemaVersion === 2 ? self::parseMigrationPlan($data['data_schema']) : null;
        return new self($data, $files, $schemaVersion, $migrationPlan);
    }

    public function schemaVersion(): int
    {
        return $this->schemaVersion;
    }

    public function migrationPlan(): ?MigrationPlan
    {
        return $this->migrationPlan;
    }

    public function packageId(): string
    {
        return $this->data['package_id'];
    }

    public function sourceVersion(): string
    {
        return $this->data['source_version'];
    }

    public function targetVersion(): string
    {
        return $this->data['target_version'];
    }

    public function minimumPhpVersion(): string
    {
        return $this->data['min_php_version'];
    }

    /**
     * @return array<int, array{path: string, size: int, sha256: string}>
     */
    public function files(): array
    {
        return $this->files;
    }

    /**
     * Return deterministic JSON bytes for detached signature verification.
     */
    public function canonicalBytes(): string
    {
        try {
            return json_encode(
                self::sortKeysRecursively($this->data),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            );
        } catch (JsonException $exception) {
            throw new UpdaterException('The update manifest could not be canonicalized.', 0, $exception);
        }
    }

    /**
     * @param mixed $value
     * @param string[] $keys
     */
    private static function assertExactKeys($value, array $keys): void
    {
        if (!is_array($value)) {
            throw new UpdaterException('The update manifest structure is invalid.');
        }

        $actual = array_keys($value);
        sort($actual);
        sort($keys);
        if ($actual !== $keys) {
            throw new UpdaterException('The update manifest has missing or unsupported fields.');
        }
    }

    private static function validatePath(string $path): string
    {
        if (
            $path === ''
            || strlen($path) > 240
            || $path[0] === '/'
            || strpos($path, '\\') !== false
            || strpos($path, ':') !== false
            || preg_match('/^[A-Za-z0-9._\\/-]+$/D', $path) !== 1
            || preg_match('/[\x00-\x1F\x7F]/', $path) === 1
        ) {
            throw new UpdaterException('An update manifest path is unsafe.');
        }

        $segments = explode('/', $path);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new UpdaterException('An update manifest path is unsafe.');
            }
        }

        return $path;
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function sortKeysRecursively($value)
    {
        if (!is_array($value)) {
            return $value;
        }

        if (array_keys($value) === range(0, count($value) - 1)) {
            return array_map([self::class, 'sortKeysRecursively'], $value);
        }

        ksort($value, SORT_STRING);
        foreach ($value as $key => $child) {
            $value[$key] = self::sortKeysRecursively($child);
        }

        return $value;
    }
}
