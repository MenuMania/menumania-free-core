<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Updater\Infrastructure\Filesystem;

use DateTimeImmutable;
use DateTimeInterface;
use JsonException;
use MenuMania\FreeCore\Contract\Clock;
use MenuMania\FreeCore\Updater\Contract\MaintenanceGate;
use MenuMania\FreeCore\Updater\Contract\WriteQuiescenceController;
use MenuMania\FreeCore\Updater\UpdaterException;

/**
 * Durable, fail-closed maintenance marker stored in a private control directory.
 *
 * This records maintenance state; the host HTTP/application layer must enforce
 * the state by blocking writes while isActive() returns true.
 */
final class FileMaintenanceGate implements MaintenanceGate
{
    private string $markerPath;
    private Clock $clock;
    private WriteQuiescenceController $quiescence;

    public function __construct(
        string $privateControlDirectory,
        Clock $clock,
        WriteQuiescenceController $quiescence,
        string $markerName = 'maintenance.json'
    )
    {
        self::assertPrivateDirectory($privateControlDirectory);
        if (preg_match('/^[A-Za-z0-9._-]{1,128}$/D', $markerName) !== 1) {
            throw new UpdaterException('The maintenance marker filename is invalid.');
        }

        $directory = realpath($privateControlDirectory);
        if ($directory === false) {
            throw new UpdaterException('The maintenance control directory is unavailable.');
        }
        $this->markerPath = $directory . DIRECTORY_SEPARATOR . $markerName;
        $this->clock = $clock;
        $this->quiescence = $quiescence;
    }

    public function enter(string $operationId): void
    {
        self::assertOperationId($operationId);
        $existingState = $this->readState();
        if ($existingState !== null) {
            if (hash_equals($existingState['operation_id'], $operationId)) {
                $this->quiescence->blockAndDrain();
                $this->verifyEnteredMarker($operationId);
                return;
            }
            throw new UpdaterException('Maintenance is already active for another updater operation.');
        }

        $handle = @fopen($this->markerPath, 'x+b');
        if ($handle === false) {
            // A concurrent creator or an unsafe existing entry must never be overwritten.
            $this->readState();
            throw new UpdaterException('The maintenance marker could not be created exclusively.');
        }

        $keepMarker = false;
        try {
            $openedStat = fstat($handle);
            clearstatcache(true, $this->markerPath);
            $pathStat = @lstat($this->markerPath);
            if (
                $openedStat === false
                || $pathStat === false
                || (($openedStat['mode'] & 0170000) !== 0100000)
                || (($pathStat['mode'] & 0170000) !== 0100000)
                || $openedStat['dev'] !== $pathStat['dev']
                || $openedStat['ino'] !== $pathStat['ino']
                || $openedStat['nlink'] !== 1
                || $pathStat['nlink'] !== 1
                || is_link($this->markerPath)
            ) {
                throw new UpdaterException('The maintenance marker changed during creation.');
            }
            if (!@chmod($this->markerPath, 0600)) {
                throw new UpdaterException('The maintenance marker permissions could not be secured.');
            }

            $enteredAt = $this->clock->now()->format(DateTimeInterface::ATOM);
            try {
                $contents = json_encode([
                    'schema_version' => 1,
                    'operation_id' => $operationId,
                    'entered_at' => $enteredAt,
                ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            } catch (JsonException $exception) {
                throw new UpdaterException('The maintenance marker could not be encoded.', 0, $exception);
            }

            self::writeAll($handle, $contents);
            if (!fflush($handle)) {
                throw new UpdaterException('The maintenance marker could not be flushed.');
            }
            $keepMarker = true;
        } finally {
            fclose($handle);
            if (!$keepMarker) {
                @unlink($this->markerPath);
            }
        }

        $this->quiescence->blockAndDrain();
        $this->verifyEnteredMarker($operationId);
    }

    private function verifyEnteredMarker(string $operationId): void
    {
        $state = $this->readState();
        if ($state === null) {
            throw new UpdaterException('The maintenance marker failed post-write verification.');
        }
        if (!hash_equals($state['operation_id'], $operationId)) {
            throw new UpdaterException('The maintenance marker failed post-write verification.');
        }
    }

    public function leave(string $operationId): void
    {
        self::assertOperationId($operationId);
        $state = $this->readState();
        if ($state === null || !hash_equals($state['operation_id'], $operationId)) {
            throw new UpdaterException('The maintenance marker does not belong to this updater operation.');
        }

        // Keep the persistent marker in place while the host barrier resumes;
        // request middleware must still reject writes until the marker is removed.
        $this->quiescence->resume();
        $latestState = $this->readState();
        if ($latestState === null || !hash_equals($latestState['operation_id'], $operationId)) {
            throw new UpdaterException('The maintenance marker changed while leaving maintenance.');
        }
        if (!@unlink($this->markerPath)) {
            throw new UpdaterException('The maintenance marker could not be removed.');
        }
        clearstatcache(true, $this->markerPath);
        if (@lstat($this->markerPath) !== false) {
            throw new UpdaterException('The maintenance marker remains after removal.');
        }
    }

    public function isActive(): bool
    {
        return $this->readState() !== null;
    }

    /**
     * @return array{operation_id: string, entered_at: string}|null
     */
    private function readState(): ?array
    {
        $directory = dirname($this->markerPath);
        self::assertPrivateDirectory($directory);
        clearstatcache(true, $this->markerPath);
        $pathStat = @lstat($this->markerPath);
        if ($pathStat === false) {
            $entries = @scandir($directory);
            if ($entries === false || in_array(basename($this->markerPath), $entries, true)) {
                throw new UpdaterException('The maintenance marker cannot be inspected safely.');
            }
            return null;
        }
        if (
            (($pathStat['mode'] & 0170000) !== 0100000)
            || is_link($this->markerPath)
            || (($pathStat['mode'] & 0077) !== 0)
            || (($pathStat['mode'] & 07000) !== 0)
            || $pathStat['nlink'] !== 1
            || $pathStat['size'] < 1
            || $pathStat['size'] > 4096
        ) {
            throw new UpdaterException('The maintenance marker has unsafe type, permissions or size.');
        }

        $handle = @fopen($this->markerPath, 'rb');
        if ($handle === false) {
            throw new UpdaterException('The maintenance marker could not be read.');
        }
        try {
            $openedStat = fstat($handle);
            clearstatcache(true, $this->markerPath);
            $currentStat = @lstat($this->markerPath);
            if (
                $openedStat === false
                || $currentStat === false
                || $openedStat['dev'] !== $currentStat['dev']
                || $openedStat['ino'] !== $currentStat['ino']
                || $openedStat['nlink'] !== 1
                || $currentStat['nlink'] !== 1
                || (($openedStat['mode'] & 0170000) !== 0100000)
            ) {
                throw new UpdaterException('The maintenance marker changed while being read.');
            }
            $contents = stream_get_contents($handle, 4097);
            if ($contents === false || strlen($contents) > 4096) {
                throw new UpdaterException('The maintenance marker exceeds its read limit.');
            }
        } finally {
            fclose($handle);
        }

        try {
            $data = json_decode($contents, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new UpdaterException('The maintenance marker is corrupt.', 0, $exception);
        }
        if (
            !is_array($data)
            || array_keys($data) !== ['schema_version', 'operation_id', 'entered_at']
            || !isset($data['schema_version'], $data['operation_id'], $data['entered_at'])
            || $data['schema_version'] !== 1
            || !is_string($data['operation_id'])
            || !is_string($data['entered_at'])
        ) {
            throw new UpdaterException('The maintenance marker schema is invalid.');
        }
        self::assertOperationId($data['operation_id']);
        $date = DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $data['entered_at']);
        $errors = DateTimeImmutable::getLastErrors();
        if (
            $date === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format(DateTimeInterface::ATOM) !== $data['entered_at']
        ) {
            throw new UpdaterException('The maintenance marker timestamp is invalid.');
        }

        return ['operation_id' => $data['operation_id'], 'entered_at' => $data['entered_at']];
    }

    private static function assertPrivateDirectory(string $path): void
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        $real = realpath($path);
        if (
            $stat === false
            || (($stat['mode'] & 0170000) !== 0040000)
            || is_link($path)
            || $real === false
            || (($stat['mode'] & 0700) !== 0700)
            || (($stat['mode'] & 0077) !== 0)
            || (($stat['mode'] & 07000) !== 0)
        ) {
            throw new UpdaterException('The maintenance control directory must be private and pre-provisioned.');
        }
    }

    private static function assertOperationId(string $operationId): void
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D', $operationId) !== 1) {
            throw new UpdaterException('The updater operation identifier is invalid.');
        }
    }

    /** @param resource $stream */
    private static function writeAll($stream, string $contents): void
    {
        $offset = 0;
        $length = strlen($contents);
        while ($offset < $length) {
            $written = fwrite($stream, substr($contents, $offset));
            if ($written === false || $written === 0) {
                throw new UpdaterException('The maintenance marker could not be written completely.');
            }
            $offset += $written;
        }
    }
}
