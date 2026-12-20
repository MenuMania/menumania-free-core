<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Updater\Infrastructure\Filesystem;

use MenuMania\FreeCore\Updater\Contract\ReleaseManager;
use MenuMania\FreeCore\Updater\UpdaterException;
use Throwable;

/**
 * Filesystem release layout using same-filesystem directory promotion and
 * atomic symlink replacement. The host must serialize mutations with its
 * deployment-wide updater lock.
 */
final class FileReleaseManager implements ReleaseManager
{
    private string $releaseRoot;
    private string $stagingRoot;
    private string $activePointer;

    public function __construct(string $releaseRoot, string $stagingRoot, string $activePointerPath)
    {
        $releaseStat = self::directoryStat($releaseRoot, false);
        $stagingStat = self::directoryStat($stagingRoot, true);
        if ($releaseStat['dev'] !== $stagingStat['dev']) {
            throw new UpdaterException('Release and staging directories must be on the same filesystem.');
        }

        $release = realpath($releaseRoot);
        $staging = realpath($stagingRoot);
        if ($release === false || $staging === false || self::isWithin($staging, $release) || self::isWithin($release, $staging)) {
            throw new UpdaterException('Release and staging directories must be separate canonical directories.');
        }

        $pointerParentInput = dirname($activePointerPath);
        $pointerName = basename($activePointerPath);
        if (
            $pointerName === ''
            || $pointerName === '.'
            || $pointerName === '..'
            || preg_match('/^[A-Za-z0-9._-]{1,128}$/D', $pointerName) !== 1
        ) {
            throw new UpdaterException('The active release pointer path is invalid.');
        }
        self::directoryStat($pointerParentInput, false);
        $pointerParent = realpath($pointerParentInput);
        if (
            $pointerParent === false
            || self::isWithin($pointerParent, $release)
            || self::isWithin($pointerParent, $staging)
        ) {
            throw new UpdaterException('The active release pointer must be outside release and staging directories.');
        }

        $this->releaseRoot = $release;
        $this->stagingRoot = $staging;
        $this->activePointer = $pointerParent . DIRECTORY_SEPARATOR . $pointerName;
    }

    public function createStagingDirectory(string $releaseId): string
    {
        self::assertReleaseId($releaseId);
        self::directoryStat($this->stagingRoot, true);
        $path = $this->stagingRoot . DIRECTORY_SEPARATOR . $releaseId . '-' . bin2hex(random_bytes(12));
        if (!@mkdir($path, 0700)) {
            throw new UpdaterException('A private release staging directory could not be created.');
        }
        clearstatcache(true, $path);
        $stat = @lstat($path);
        $real = realpath($path);
        if (
            $stat === false
            || (($stat['mode'] & 0170000) !== 0040000)
            || is_link($path)
            || $real === false
            || dirname($real) !== $this->stagingRoot
            || (($stat['mode'] & 0077) !== 0)
            || (($stat['mode'] & 07000) !== 0)
            || (($stat['mode'] & 0700) !== 0700)
        ) {
            throw new UpdaterException('The created release staging directory is unsafe.');
        }

        return $real;
    }

    public function discardStagingDirectory(string $stagingDirectory): void
    {
        self::directoryStat($this->stagingRoot, true);
        if (dirname($stagingDirectory) !== $this->stagingRoot) {
            throw new UpdaterException('The staging cleanup path must be a canonical direct child of the staging root.');
        }
        clearstatcache(true, $stagingDirectory);
        $stat = @lstat($stagingDirectory);
        if ($stat === false) {
            $entries = @scandir($this->stagingRoot);
            if ($entries === false || in_array(basename($stagingDirectory), $entries, true)) {
                throw new UpdaterException('The staging directory cannot be inspected safely for cleanup.');
            }
            return;
        }

        $real = realpath($stagingDirectory);
        if (
            $real === false
            || $real !== $stagingDirectory
            || dirname($real) !== $this->stagingRoot
            || (($stat['mode'] & 0170000) !== 0040000)
            || is_link($stagingDirectory)
            || (($stat['mode'] & 0022) !== 0)
            || (($stat['mode'] & 07000) !== 0)
        ) {
            throw new UpdaterException('The staging cleanup path is not a private direct child of the staging root.');
        }

        self::removePrivateTree($real);
        if (!@rmdir($real)) {
            throw new UpdaterException('The private staging directory could not be removed.');
        }
    }

    public function discardInactiveRelease(string $releaseId): void
    {
        self::assertReleaseId($releaseId);
        self::directoryStat($this->releaseRoot, false);
        $releasePath = $this->releaseRoot . DIRECTORY_SEPARATOR . $releaseId;
        clearstatcache(true, $releasePath);
        $stat = @lstat($releasePath);
        if ($stat === false) {
            $entries = @scandir($this->releaseRoot);
            if ($entries === false || in_array($releaseId, $entries, true)) {
                throw new UpdaterException('The inactive release cannot be inspected safely for cleanup.');
            }
            return;
        }

        $real = realpath($releasePath);
        if (
            $real === false
            || $real !== $releasePath
            || dirname($real) !== $this->releaseRoot
            || (($stat['mode'] & 0170000) !== 0040000)
            || is_link($releasePath)
        ) {
            throw new UpdaterException('The inactive release cleanup path is not a canonical direct child.');
        }
        if ($this->activeRelease() === $real) {
            throw new UpdaterException('The active release cannot be discarded.');
        }

        // removePrivateTree accepts only private directories and regular,
        // single-link files, and is retry-safe after an interrupted cleanup.
        self::removePrivateTree($real);
        if (!@rmdir($real)) {
            throw new UpdaterException('The inactive versioned release could not be removed.');
        }
        clearstatcache(true, $real);
        if (@lstat($real) !== false) {
            throw new UpdaterException('The inactive versioned release remains after cleanup.');
        }
    }

    private static function removePrivateTree(string $directory): void
    {
        clearstatcache(true, $directory);
        $directoryStat = @lstat($directory);
        if (
            $directoryStat === false
            || (($directoryStat['mode'] & 0170000) !== 0040000)
            || is_link($directory)
            || (($directoryStat['mode'] & 0022) !== 0)
            || (($directoryStat['mode'] & 07000) !== 0)
        ) {
            throw new UpdaterException('A staging subdirectory is unsafe during cleanup.');
        }
        if (($directoryStat['mode'] & 0777) !== 0700 && !@chmod($directory, 0700)) {
            throw new UpdaterException('A read-only staging directory could not be made removable.');
        }

        $entries = @scandir($directory);
        if ($entries === false) {
            throw new UpdaterException('A staging directory could not be inspected during cleanup.');
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            clearstatcache(true, $path);
            $stat = @lstat($path);
            if ($stat === false || is_link($path)) {
                throw new UpdaterException('A staging entry changed or is a link during cleanup.');
            }

            $type = $stat['mode'] & 0170000;
            if ($type === 0040000) {
                self::removePrivateTree($path);
                if (!@rmdir($path)) {
                    throw new UpdaterException('A staging subdirectory could not be removed.');
                }
                continue;
            }

            if ($type !== 0100000 || (($stat['mode'] & 0022) !== 0) || (($stat['mode'] & 07000) !== 0) || $stat['nlink'] !== 1) {
                throw new UpdaterException('A staging file is not a private regular file.');
            }
            if (($stat['mode'] & 0777) !== 0600 && !@chmod($path, 0600)) {
                throw new UpdaterException('A read-only staging file could not be made removable.');
            }
            if (!@unlink($path)) {
                throw new UpdaterException('A staging file could not be removed.');
            }
        }
    }

    private static function validatePrivateTree(string $directory): void
    {
        clearstatcache(true, $directory);
        $directoryStat = @lstat($directory);
        if (
            $directoryStat === false
            || (($directoryStat['mode'] & 0170000) !== 0040000)
            || is_link($directory)
            || (($directoryStat['mode'] & 0777) !== 0700)
            || (($directoryStat['mode'] & 07000) !== 0)
        ) {
            throw new UpdaterException('A staging directory is not a private writable directory.');
        }

        $entries = @scandir($directory);
        if ($entries === false) {
            throw new UpdaterException('A staging directory could not be inspected before promotion.');
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            clearstatcache(true, $path);
            $stat = @lstat($path);
            if (
                $stat === false
                || is_link($path)
                || (($stat['mode'] & 0077) !== 0)
                || (($stat['mode'] & 07000) !== 0)
            ) {
                throw new UpdaterException('A staging entry is linked or not private.');
            }

            $type = $stat['mode'] & 0170000;
            if ($type === 0040000) {
                self::validatePrivateTree($path);
                continue;
            }
            if ($type !== 0100000 || $stat['nlink'] !== 1 || (($stat['mode'] & 0777) !== 0600)) {
                throw new UpdaterException('A staging file is not a private regular file.');
            }
        }
    }

    private static function freezePrivateTree(string $directory): void
    {
        clearstatcache(true, $directory);
        $directoryStat = @lstat($directory);
        if (
            $directoryStat === false
            || (($directoryStat['mode'] & 0170000) !== 0040000)
            || is_link($directory)
            || (($directoryStat['mode'] & 0077) !== 0)
            || (($directoryStat['mode'] & 07000) !== 0)
        ) {
            throw new UpdaterException('A release directory is unsafe before it can be frozen.');
        }

        $entries = @scandir($directory);
        if ($entries === false) {
            throw new UpdaterException('A release directory could not be inspected before promotion.');
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            clearstatcache(true, $path);
            $stat = @lstat($path);
            if ($stat === false || is_link($path) || (($stat['mode'] & 0077) !== 0) || (($stat['mode'] & 07000) !== 0)) {
                throw new UpdaterException('A release entry is linked or not private.');
            }

            $type = $stat['mode'] & 0170000;
            if ($type === 0040000) {
                self::freezePrivateTree($path);
                continue;
            }
            if ($type !== 0100000 || $stat['nlink'] !== 1) {
                throw new UpdaterException('A release contains a special or hard-linked filesystem entry.');
            }
            if (!@chmod($path, 0444)) {
                throw new UpdaterException('A release file could not be made read-only.');
            }
        }

        if (!@chmod($directory, 0555)) {
            throw new UpdaterException('A release directory could not be made read-only.');
        }
    }

    private static function assertReadOnlyTree(string $directory): void
    {
        clearstatcache(true, $directory);
        $stat = @lstat($directory);
        if (
            $stat === false
            || (($stat['mode'] & 0170000) !== 0040000)
            || is_link($directory)
            || self::hasModeBits($stat['mode'], 0222)
            || self::hasModeBits($stat['mode'], 07000)
            || (($stat['mode'] & 0777) !== 0555)
        ) {
            throw new UpdaterException('A versioned release directory is not private and read-only.');
        }

        $entries = @scandir($directory);
        if ($entries === false) {
            throw new UpdaterException('A versioned release directory cannot be inspected.');
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $directory . DIRECTORY_SEPARATOR . $entry;
            clearstatcache(true, $path);
            $child = @lstat($path);
            if ($child === false || is_link($path) || self::hasModeBits($child['mode'], 0222) || self::hasModeBits($child['mode'], 07000)) {
                throw new UpdaterException('A versioned release contains a linked or non-private entry.');
            }

            $type = $child['mode'] & 0170000;
            if ($type === 0040000) {
                self::assertReadOnlyTree($path);
                continue;
            }
            if (
                $type !== 0100000
                || self::hasUnsafeReadOnlyFileMetadata($child)
            ) {
                throw new UpdaterException('A versioned release file is not a private read-only regular file.');
            }
        }
    }

    public function promoteStagingDirectory(string $stagingDirectory, string $releaseId): string
    {
        self::assertReleaseId($releaseId);
        self::directoryStat($this->releaseRoot, false);
        self::directoryStat($this->stagingRoot, true);
        clearstatcache(true, $stagingDirectory);
        $sourceStat = @lstat($stagingDirectory);
        $source = realpath($stagingDirectory);
        if (
            $sourceStat === false
            || (($sourceStat['mode'] & 0170000) !== 0040000)
            || is_link($stagingDirectory)
            || $source === false
            || $source !== $stagingDirectory
            || dirname($source) !== $this->stagingRoot
            || (($sourceStat['mode'] & 0077) !== 0)
        ) {
            throw new UpdaterException('The release staging path is not a private direct child of the staging root.');
        }

        $destination = $this->releaseRoot . DIRECTORY_SEPARATOR . $releaseId;
        clearstatcache(true, $destination);
        if (@lstat($destination) !== false) {
            throw new UpdaterException('The target release directory already exists.');
        }
        self::validatePrivateTree($source);
        if (!@rename($source, $destination)) {
            throw new UpdaterException('The staged release could not be promoted atomically.');
        }
        // Freeze only after rename: moving a read-only directory across parents
        // can fail because the filesystem must update its '..' entry.
        try {
            self::freezePrivateTree($destination);
            return $this->verifyPromotedDirectory($destination);
        } catch (Throwable $failure) {
            try {
                if ($this->activeRelease() === $destination) {
                    throw new UpdaterException('A failed promotion unexpectedly became the active release.');
                }
                self::removePrivateTree($destination);
                if (!@rmdir($destination)) {
                    throw new UpdaterException('A failed inactive release could not be removed.');
                }
            } catch (Throwable $cleanupFailure) {
                throw new UpdaterException(
                    'A failed release promotion could not be cleaned safely; the inactive release was retained.',
                    0,
                    $cleanupFailure
                );
            }
            throw $failure;
        }
    }

    private function verifyPromotedDirectory(string $destination): string
    {
        self::directoryStat($this->releaseRoot, false);
        clearstatcache(true, $destination);
        $promoted = realpath($destination);
        $promotedStat = @lstat($destination);
        if (
            $promoted === false
            || $promotedStat === false
            || (($promotedStat['mode'] & 0170000) !== 0040000)
            || is_link($destination)
            || dirname($promoted) !== $this->releaseRoot
        ) {
            throw new UpdaterException('The promoted release directory failed verification.');
        }

        self::assertReadOnlyTree($promoted);
        return $promoted;
    }

    public function findRelease(string $releaseId): ?string
    {
        self::assertReleaseId($releaseId);
        self::directoryStat($this->releaseRoot, false);
        $path = $this->releaseRoot . DIRECTORY_SEPARATOR . $releaseId;
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false) {
            $entries = @scandir($this->releaseRoot);
            if ($entries === false || in_array($releaseId, $entries, true)) {
                throw new UpdaterException('The requested versioned release cannot be inspected safely.');
            }
            return null;
        }
        if (
            (($stat['mode'] & 0170000) !== 0040000)
            || is_link($path)
        ) {
            throw new UpdaterException('The requested versioned release is not a regular directory.');
        }

        $real = realpath($path);
        if ($real === false || $real !== $path || dirname($real) !== $this->releaseRoot) {
            throw new UpdaterException('The requested versioned release path is unsafe.');
        }

        self::assertReadOnlyTree($real);
        return $real;
    }

    public function activeRelease(): ?string
    {
        self::directoryStat($this->releaseRoot, false);
        $pointerParent = dirname($this->activePointer);
        self::directoryStat($pointerParent, false);
        clearstatcache(true, $this->activePointer);
        $pointerStat = @lstat($this->activePointer);
        if ($pointerStat === false) {
            $entries = @scandir($pointerParent);
            if ($entries === false || in_array(basename($this->activePointer), $entries, true)) {
                throw new UpdaterException('The active release pointer cannot be inspected safely.');
            }
            return null;
        }
        if (($pointerStat['mode'] & 0170000) !== 0120000 || !is_link($this->activePointer)) {
            throw new UpdaterException('The active release pointer exists but is not a symlink.');
        }

        $linkTarget = @readlink($this->activePointer);
        if ($linkTarget === false || $linkTarget === '') {
            throw new UpdaterException('The active release pointer target cannot be read.');
        }
        $rawTarget = self::isAbsolutePath($linkTarget)
            ? $linkTarget
            : dirname($this->activePointer) . DIRECTORY_SEPARATOR . $linkTarget;
        clearstatcache(true, $rawTarget);
        $targetStat = @lstat($rawTarget);
        $target = realpath($rawTarget);
        if (
            $targetStat === false
            || (($targetStat['mode'] & 0170000) !== 0040000)
            || is_link($rawTarget)
            || $target === false
            || dirname($target) !== $this->releaseRoot
        ) {
            throw new UpdaterException('The active release pointer does not reference a valid versioned release.');
        }

        self::assertReleaseId(basename($target));
        self::assertReadOnlyTree($target);
        return $target;
    }

    public function activate(string $releasePath): void
    {
        self::directoryStat($this->releaseRoot, false);
        self::directoryStat(dirname($this->activePointer), false);
        clearstatcache(true, $releasePath);
        $releaseStat = @lstat($releasePath);
        $release = realpath($releasePath);
        if (
            $releaseStat === false
            || (($releaseStat['mode'] & 0170000) !== 0040000)
            || is_link($releasePath)
            || $release === false
            || $release !== $releasePath
            || dirname($release) !== $this->releaseRoot
        ) {
            throw new UpdaterException('The requested active release is not a valid direct child of the release root.');
        }

        self::assertReleaseId(basename($release));
        self::assertReadOnlyTree($release);

        // Refuse to replace an unexpected regular file or a pointer escaping the release root.
        $this->activeRelease();

        $temporaryPointer = dirname($this->activePointer)
            . DIRECTORY_SEPARATOR
            . '.' . basename($this->activePointer)
            . '.next-' . bin2hex(random_bytes(12));
        if (!@symlink($release, $temporaryPointer)) {
            throw new UpdaterException('A temporary active release pointer could not be created.');
        }

        $temporaryTarget = @readlink($temporaryPointer);
        if ($temporaryTarget !== $release || realpath($temporaryTarget) !== $release) {
            @unlink($temporaryPointer);
            throw new UpdaterException('The temporary active release pointer failed verification.');
        }

        if (!@rename($temporaryPointer, $this->activePointer)) {
            @unlink($temporaryPointer);
            throw new UpdaterException('The active release pointer could not be switched atomically.');
        }

        if ($this->activeRelease() !== $release) {
            throw new UpdaterException('The active release pointer failed post-switch verification.');
        }
    }

    /** @return array{dev: int, mode: int} */
    private static function directoryStat(string $path, bool $private): array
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
            || (($stat['mode'] & 07000) !== 0)
            || ($private && (($stat['mode'] & 0077) !== 0))
            || (!$private && (($stat['mode'] & 0022) !== 0))
        ) {
            throw new UpdaterException('A configured release directory has unsafe type or permissions.');
        }

        return ['dev' => $stat['dev'], 'mode' => $stat['mode']];
    }


    /**
     * @param array<string, int> $stat
     */
    private static function hasUnsafeReadOnlyFileMetadata(array $stat): bool
    {
        return $stat['nlink'] !== 1
            || self::hasModeBits($stat['mode'], 0222)
            || self::hasModeBits($stat['mode'], 07000)
            || (($stat['mode'] & 0777) !== 0444);
    }

    private static function hasModeBits(int $mode, int $mask): bool
    {
        return ($mode & $mask) > 0;
    }

    private static function assertReleaseId(string $releaseId): void
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D', $releaseId) !== 1) {
            throw new UpdaterException('The release identifier is invalid.');
        }
    }

    private static function isWithin(string $path, string $root): bool
    {
        return strpos($path . DIRECTORY_SEPARATOR, rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR) === 0;
    }

    private static function isAbsolutePath(string $path): bool
    {
        return isset($path[0]) && ($path[0] === DIRECTORY_SEPARATOR || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1);
    }
}
