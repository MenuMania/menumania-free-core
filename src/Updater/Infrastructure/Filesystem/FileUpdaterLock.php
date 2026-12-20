<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Updater\Infrastructure\Filesystem;

use MenuMania\FreeCore\Updater\Contract\UpdaterLock;
use MenuMania\FreeCore\Updater\UpdaterException;

/**
 * Advisory process lock backed by flock() on a persistent private lock file.
 *
 * The lock file is deliberately never unlinked: unlinking a flock file can
 * split concurrent processes across different inodes.
 */
final class FileUpdaterLock implements UpdaterLock
{
    private string $lockPath;
    /** @var resource|null */
    private $handle = null;

    public function __construct(string $privateLockDirectory, string $lockFileName = 'updater.lock')
    {
        $stat = @lstat($privateLockDirectory);
        $real = realpath($privateLockDirectory);
        if (
            $stat === false
            || (($stat['mode'] & 0170000) !== 0040000)
            || is_link($privateLockDirectory)
            || $real === false
            || (($stat['mode'] & 0700) !== 0700)
            || (($stat['mode'] & 0077) !== 0)
            || (($stat['mode'] & 07000) !== 0)
        ) {
            throw new UpdaterException('The updater lock directory must be an existing private directory.');
        }
        if (preg_match('/^[A-Za-z0-9._-]{1,128}$/D', $lockFileName) !== 1) {
            throw new UpdaterException('The updater lock filename is invalid.');
        }

        $this->lockPath = $real . DIRECTORY_SEPARATOR . $lockFileName;
    }

    public function acquire(): void
    {
        if ($this->handle !== null) {
            throw new UpdaterException('This updater lock instance already holds the lock.');
        }

        clearstatcache(true, $this->lockPath);
        $existing = @lstat($this->lockPath);
        if ($existing !== false && (
            (($existing['mode'] & 0170000) !== 0100000)
            || is_link($this->lockPath)
        )) {
            throw new UpdaterException('The updater lock path is not a regular file.');
        }

        $handle = @fopen($this->lockPath, $existing === false ? 'x+b' : 'c+b');
        if ($handle === false) {
            throw new UpdaterException('The updater lock file could not be opened safely.');
        }

        try {
            $openedStat = fstat($handle);
            clearstatcache(true, $this->lockPath);
            $pathStat = @lstat($this->lockPath);
            if (
                $openedStat === false
                || $pathStat === false
                || (($openedStat['mode'] & 0170000) !== 0100000)
                || (($pathStat['mode'] & 0170000) !== 0100000)
                || $openedStat['dev'] !== $pathStat['dev']
                || $openedStat['ino'] !== $pathStat['ino']
                || $openedStat['nlink'] !== 1
                || $pathStat['nlink'] !== 1
                || is_link($this->lockPath)
            ) {
                throw new UpdaterException('The updater lock file changed or has unsafe metadata.');
            }
            if (!@chmod($this->lockPath, 0600)) {
                throw new UpdaterException('The updater lock file permissions could not be secured.');
            }
            clearstatcache(true, $this->lockPath);
            $securedStat = @lstat($this->lockPath);
            if (
                $securedStat === false
                || (($securedStat['mode'] & 0170000) !== 0100000)
                || $securedStat['dev'] !== $openedStat['dev']
                || $securedStat['ino'] !== $openedStat['ino']
                || $securedStat['nlink'] !== 1
                || is_link($this->lockPath)
                || (($securedStat['mode'] & 0077) !== 0)
            ) {
                throw new UpdaterException('The updater lock file changed while securing its permissions.');
            }

            if (!@flock($handle, LOCK_EX | LOCK_NB)) {
                throw new UpdaterException('Another updater process currently holds the deployment lock.');
            }

            $this->handle = $handle;
            $handle = null;
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
    }

    public function release(): void
    {
        if (!is_resource($this->handle)) {
            $this->handle = null;
            return;
        }

        $handle = $this->handle;
        self::assertLockFileIdentity($handle, $this->lockPath);
        $unlocked = @flock($handle, LOCK_UN);
        $closed = @fclose($handle);
        if (!is_resource($handle)) {
            $this->handle = null;
        }
        if (!$unlocked || !$closed) {
            throw new UpdaterException('The updater lock could not be released cleanly.');
        }
    }

    /**
     * @param resource $handle
     */
    private static function assertLockFileIdentity($handle, string $path): void
    {
        $openedStat = fstat($handle);
        clearstatcache(true, $path);
        $pathStat = @lstat($path);
        if (
            $openedStat === false
            || $pathStat === false
            || (($openedStat['mode'] & 0170000) !== 0100000)
            || (($pathStat['mode'] & 0170000) !== 0100000)
            || $openedStat['dev'] !== $pathStat['dev']
            || $openedStat['ino'] !== $pathStat['ino']
            || $openedStat['nlink'] !== 1
            || $pathStat['nlink'] !== 1
            || is_link($path)
            || (($pathStat['mode'] & 0077) !== 0)
            || (($pathStat['mode'] & 07000) !== 0)
        ) {
            throw new UpdaterException('The updater lock path changed while the lock was held.');
        }
    }

    public function isHeld(): bool
    {
        return is_resource($this->handle);
    }

    public function __destruct()
    {
        if (is_resource($this->handle)) {
            @flock($this->handle, LOCK_UN);
            @fclose($this->handle);
            $this->handle = null;
        }
    }
}
