<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Infrastructure\Filesystem;

use DateTimeImmutable;
use finfo;
use MenuMania\FreeCore\Contract\IdGenerator;
use MenuMania\FreeCore\Contract\MediaStorage;
use MenuMania\FreeCore\Contract\MediaRetentionRepository;
use MenuMania\FreeCore\Contract\Clock;
use Throwable;

/**
 * Private local media storage for a self-hosted installation.
 *
 * The directory must be pre-provisioned, writable, private and outside the
 * public web root. The host remains responsible for authorization and serving.
 */
final class FileMediaStorage implements MediaStorage
{
    private string $directory;
    private IdGenerator $ids;
    private int $maximumBytes;
    private ?MediaRetentionRepository $retentionRepository;
    private ?Clock $clock;
    /** @var array<string, true> */
    private array $allowedMimeTypes;

    /**
     * @param string[] $allowedMimeTypes Exact MIME types permitted by policy.
     */
    public function __construct(
        string $directory,
        IdGenerator $ids,
        int $maximumBytes,
        array $allowedMimeTypes,
        ?MediaRetentionRepository $retentionRepository = null,
        ?Clock $clock = null
    ) {
        if ($directory === '' || is_link($directory)) {
            throw new FileMediaStorageException('The media directory is invalid.');
        }

        $resolved = realpath($directory);
        if ($resolved === false || !is_dir($resolved) || !is_writable($resolved)) {
            throw new FileMediaStorageException('The media directory is unavailable.');
        }
        if ($maximumBytes < 1 || $allowedMimeTypes === []) {
            throw new FileMediaStorageException('The media storage policy is invalid.');
        }

        $allowed = [];
        foreach ($allowedMimeTypes as $mimeType) {
            if (
                !is_string($mimeType)
                || preg_match('/^[a-z0-9][a-z0-9.+-]*\/[a-z0-9][a-z0-9.+-]*$/D', $mimeType) !== 1
            ) {
                throw new FileMediaStorageException('The media MIME allowlist is invalid.');
            }
            $allowed[strtolower($mimeType)] = true;
        }

        $this->directory = $resolved === DIRECTORY_SEPARATOR
            ? DIRECTORY_SEPARATOR
            : rtrim($resolved, DIRECTORY_SEPARATOR);
        $this->ids = $ids;
        $this->maximumBytes = $maximumBytes;
        $this->allowedMimeTypes = $allowed;
        $this->retentionRepository = $retentionRepository;
        $this->clock = $clock;
    }

    public function store(string $contents, string $mediaType): string
    {
        $length = strlen($contents);
        if ($length < 1 || $length > $this->maximumBytes) {
            throw new FileMediaStorageException('The media size is outside the configured limit.');
        }

        $mediaType = strtolower(trim($mediaType));
        if (!isset($this->allowedMimeTypes[$mediaType])) {
            throw new FileMediaStorageException('The requested media type is not allowed.');
        }
        if ($this->detectMimeType($contents) !== $mediaType) {
            throw new FileMediaStorageException('The declared media type does not match the file content.');
        }

        $reference = trim($this->ids->generate());
        if ($reference === '') {
            throw new FileMediaStorageException('The generated media reference is invalid.');
        }

        $lock = $this->openLock($reference);
        $temporary = null;
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new FileMediaStorageException('The media object could not be locked for writing.');
            }

            $target = $this->mediaPath($reference);
            if (is_link($target) || file_exists($target)) {
                throw new FileMediaStorageException('A media object with this reference already exists.');
            }

            $temporary = $this->directoryPath(
                '.' . hash('sha256', $reference) . '.' . bin2hex(random_bytes(16)) . '.tmp'
            );
            $stream = @fopen($temporary, 'xb');
            if ($stream === false) {
                throw new FileMediaStorageException('A temporary media file could not be created.');
            }

            try {
                if (!@chmod($temporary, 0600)) {
                    throw new FileMediaStorageException('The media file permissions could not be secured.');
                }
                $this->writeAll($stream, $contents);
                if (!fflush($stream)) {
                    throw new FileMediaStorageException('The media data could not be flushed.');
                }
            } finally {
                fclose($stream);
            }

            // Recheck immediately before rename. The private directory is also
            // required to be writable only by the trusted host process.
            if (@lstat($target) !== false || !@rename($temporary, $target)) {
                throw new FileMediaStorageException('The media object could not be committed.');
            }
            $temporary = null;
        } catch (Throwable $exception) {
            if ($exception instanceof FileMediaStorageException) {
                throw $exception;
            }
            throw new FileMediaStorageException('The media object could not be stored.', 0, $exception);
        } finally {
            if ($temporary !== null && file_exists($temporary)) {
                @unlink($temporary);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        if ($this->retentionRepository !== null) {
            $storedAt = $this->clock === null ? new DateTimeImmutable('now') : $this->clock->now();
            try {
                $this->retentionRepository->registerMediaReference($reference, $storedAt);
            } catch (Throwable $exception) {
                try {
                    $this->delete($reference);
                } catch (Throwable $cleanupException) {
                    throw new FileMediaStorageException(
                        'The media object could not be registered for retention or safely rolled back.',
                        0,
                        $cleanupException
                    );
                }
                throw new FileMediaStorageException(
                    'The media object could not be registered for retention.',
                    0,
                    $exception
                );
            }
        }

        return $reference;
    }

    public function retrieve(string $reference): ?string
    {
        $reference = trim($reference);
        if ($reference === '') {
            throw new FileMediaStorageException('A media reference is required.');
        }

        $lock = $this->openLock($reference);
        try {
            if (!flock($lock, LOCK_SH)) {
                throw new FileMediaStorageException('The media object could not be locked for reading.');
            }

            $path = $this->mediaPath($reference);
            if (!file_exists($path) && !is_link($path)) {
                return null;
            }
            if (is_link($path) || !is_file($path)) {
                throw new FileMediaStorageException('The media object is unsafe or invalid.');
            }

            $stream = @fopen($path, 'rb');
            if ($stream === false) {
                throw new FileMediaStorageException('The media object could not be opened.');
            }

            try {
                $openedStat = fstat($stream);
                $pathStat = @lstat($path);
                if (
                    $openedStat === false
                    || $pathStat === false
                    || (($openedStat['mode'] & 0170000) !== 0100000)
                    || (($openedStat['mode'] & 0777) !== 0600)
                    || (($pathStat['mode'] & 0777) !== 0600)
                    || $openedStat['nlink'] !== 1
                    || $pathStat['nlink'] !== 1
                    || $openedStat['ino'] !== $pathStat['ino']
                    || $openedStat['dev'] !== $pathStat['dev']
                    || $openedStat['size'] < 1
                    || $openedStat['size'] > $this->maximumBytes
                ) {
                    throw new FileMediaStorageException('The media object is unsafe or outside the configured size limit.');
                }

                $contents = stream_get_contents($stream, $this->maximumBytes + 1);
                if ($contents === false || strlen($contents) !== $openedStat['size']) {
                    throw new FileMediaStorageException('The media object could not be read completely.');
                }
            } finally {
                fclose($stream);
            }

            if (!isset($this->allowedMimeTypes[$this->detectMimeType($contents)])) {
                throw new FileMediaStorageException('The stored media content type is not allowed.');
            }

            return $contents;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function delete(string $reference): void
    {
        $reference = trim($reference);
        if ($reference === '') {
            throw new FileMediaStorageException('A media reference is required.');
        }

        $lock = $this->openLock($reference);
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new FileMediaStorageException('The media object could not be locked for deletion.');
            }

            $path = $this->mediaPath($reference);
            if (!file_exists($path) && !is_link($path)) {
                return;
            }
            $pathStat = @lstat($path);
            if (
                $pathStat === false
                || (($pathStat['mode'] & 0170000) !== 0100000)
                || (($pathStat['mode'] & 0777) !== 0600)
                || $pathStat['nlink'] !== 1
                || is_link($path)
            ) {
                throw new FileMediaStorageException('The media object is unsafe or invalid.');
            }
            if (!@unlink($path)) {
                throw new FileMediaStorageException('The media object could not be deleted.');
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function detectMimeType(string $contents): string
    {
        try {
            $detector = new finfo(FILEINFO_MIME_TYPE);
            $mimeType = $detector->buffer($contents);
        } catch (Throwable $exception) {
            throw new FileMediaStorageException('The media content type could not be detected.', 0, $exception);
        }

        if (!is_string($mimeType) || $mimeType === '') {
            throw new FileMediaStorageException('The media content type could not be detected.');
        }

        return strtolower($mimeType);
    }

    /** @param resource $stream */
    private function writeAll($stream, string $contents): void
    {
        $length = strlen($contents);
        $offset = 0;
        while ($offset < $length) {
            $written = fwrite($stream, substr($contents, $offset));
            if ($written === false || $written === 0) {
                throw new FileMediaStorageException('The media data could not be fully written.');
            }
            $offset += $written;
        }
    }

    /** @return resource */
    private function openLock(string $reference)
    {
        $path = $this->directoryPath(hash('sha256', $reference) . '.lock');
        clearstatcache(true, $path);
        $existingStat = @lstat($path);
        if (
            is_link($path)
            || ($existingStat !== false && (
                (($existingStat['mode'] & 0170000) !== 0100000)
                || $existingStat['nlink'] !== 1
            ))
        ) {
            throw new FileMediaStorageException('The media lock file is unsafe.');
        }

        $stream = @fopen($path, 'c+b');
        if ($stream === false) {
            throw new FileMediaStorageException('The media lock file could not be opened.');
        }
        // Verify link count and opened-path identity before chmod: chmod on
        // a hard link would otherwise change the linked file's permissions.
        $openedStat = fstat($stream);
        $pathStat = @lstat($path);
        if (
            $openedStat === false
            || $pathStat === false
            || (($openedStat['mode'] & 0170000) !== 0100000)
            || (($pathStat['mode'] & 0170000) !== 0100000)
            || $openedStat['ino'] !== $pathStat['ino']
            || $openedStat['dev'] !== $pathStat['dev']
            || $openedStat['nlink'] !== 1
            || $pathStat['nlink'] !== 1
        ) {
            fclose($stream);
            throw new FileMediaStorageException('The media lock file is unsafe.');
        }

        if (!@chmod($path, 0600)) {
            fclose($stream);
            throw new FileMediaStorageException('The media lock file permissions could not be secured.');
        }
        clearstatcache(true, $path);
        $securedStat = fstat($stream);
        $securedPathStat = @lstat($path);
        if (
            $securedStat === false
            || $securedPathStat === false
            || (($securedStat['mode'] & 0170000) !== 0100000)
            || (($securedPathStat['mode'] & 0170000) !== 0100000)
            || $securedStat['ino'] !== $openedStat['ino']
            || $securedStat['dev'] !== $openedStat['dev']
            || $securedPathStat['ino'] !== $openedStat['ino']
            || $securedPathStat['dev'] !== $openedStat['dev']
            || $securedStat['nlink'] !== 1
            || $securedPathStat['nlink'] !== 1
            || (($securedPathStat['mode'] & 0777) !== 0600)
        ) {
            fclose($stream);
            throw new FileMediaStorageException('The media lock file changed while securing its permissions.');
        }

        return $stream;
    }

    private function mediaPath(string $reference): string
    {
        return $this->directoryPath(hash('sha256', $reference) . '.media');
    }

    private function directoryPath(string $filename): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . $filename;
    }
}
