<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Updater\Infrastructure;

use MenuMania\FreeCore\Updater\Contract\PackageArchiveSnapshot;
use MenuMania\FreeCore\Updater\PackageArchiveEntry;
use MenuMania\FreeCore\Updater\PackageArchiveValidator;
use MenuMania\FreeCore\Updater\PackageManifest;
use MenuMania\FreeCore\Updater\UpdaterException;
use Throwable;

/**
 * Immutable private ZIP copy used for both inspection and extraction.
 */
final class ZipPackageArchiveSnapshot implements PackageArchiveSnapshot
{
    private \ZipArchive $archive;
    private string $snapshotPath;
    /** @var PackageArchiveEntry[]|null */
    private ?array $cachedEntries = null;
    /** @var array<string, int> */
    private array $fileIndexes = [];
    private bool $closed = false;

    public function __construct(\ZipArchive $archive, string $snapshotPath)
    {
        $this->archive = $archive;
        $this->snapshotPath = $snapshotPath;
    }

    public function entries(): iterable
    {
        $this->assertOpen();
        if ($this->cachedEntries !== null) {
            return $this->cachedEntries;
        }

        $entries = [];
        $seen = [];
        $count = $this->archive->numFiles;
        if ($count < 1 || $count > 4000) {
            throw new UpdaterException('The ZIP archive entry count is invalid.');
        }

        $totalBytes = 0;
        for ($index = 0; $index < $count; $index++) {
            $stat = $this->archive->statIndex($index);
            if ($stat === false) {
                throw new UpdaterException('The ZIP archive contains unreadable entry metadata.');
            }
            $rawName = $stat['name'];
            if (
                !is_string($rawName)
                || $rawName === ''
                || strlen($rawName) > 241
                || preg_match('/\\/{2,}$/D', $rawName) === 1
            ) {
                throw new UpdaterException('The ZIP archive contains an invalid or ambiguous entry name.');
            }

            $isDirectory = substr($rawName, -1) === '/';
            $path = $isDirectory ? substr($rawName, 0, -1) : $rawName;
            if ($path === '') {
                throw new UpdaterException('The ZIP archive cannot contain a root entry.');
            }
            $collisionKey = strtolower($path);
            if (isset($seen[$collisionKey])) {
                throw new UpdaterException('The ZIP archive contains duplicate or colliding entry names.');
            }
            $seen[$collisionKey] = true;

            if (!in_array($stat['comp_method'], [\ZipArchive::CM_STORE, \ZipArchive::CM_DEFLATE], true)) {
                throw new UpdaterException('The ZIP archive uses an unsupported compression method.');
            }
            if ($stat['encryption_method'] !== 0) {
                throw new UpdaterException('Encrypted or unverifiable ZIP entries are not supported.');
            }
            if ($stat['size'] < 0 || $stat['comp_size'] < 0) {
                throw new UpdaterException('The ZIP archive contains invalid entry sizes.');
            }

            $opsys = 0;
            $attributes = 0;
            if (!$this->archive->getExternalAttributesIndex($index, $opsys, $attributes)) {
                throw new UpdaterException('The ZIP archive entry attributes could not be inspected.');
            }

            $type = $isDirectory ? 'directory' : 'file';
            if ($opsys === \ZipArchive::OPSYS_UNIX) {
                $unixType = ($attributes >> 16) & 0170000;
                if ($unixType === 0120000) {
                    $type = 'symlink';
                } elseif ($unixType === 0040000) {
                    $type = 'directory';
                } elseif ($unixType === 0100000) {
                    $type = 'file';
                } elseif ($unixType !== 0) {
                    $type = 'special';
                }
            }
            if ($type === 'directory') {
                if (!$isDirectory || $stat['size'] !== 0) {
                    throw new UpdaterException('The ZIP archive contains inconsistent directory metadata.');
                }
                $entries[] = new PackageArchiveEntry($path, 'directory', 0, null);
                continue;
            }
            if ($isDirectory) {
                throw new UpdaterException('A ZIP directory entry has a non-directory file type.');
            }
            if ($type !== 'file') {
                $entries[] = new PackageArchiveEntry($path, $type, $stat['size'], null);
                continue;
            }

            $totalBytes += $stat['size'];
            if ($stat['size'] > 20971520 || $totalBytes > 104857600) {
                throw new UpdaterException('The ZIP archive exceeds the uncompressed size limits.');
            }
            if ($stat['size'] > 0 && $stat['comp_size'] === 0) {
                throw new UpdaterException('The ZIP archive contains an invalid compressed-size declaration.');
            }

            $hash = $this->hashEntry($rawName, $index, $stat['size']);
            $entries[] = new PackageArchiveEntry($path, 'file', $stat['size'], $hash);
            $this->fileIndexes[$path] = $index;
        }

        $this->cachedEntries = $entries;
        return $entries;
    }

    public function extractValidated(
        string $stagingDirectory,
        PackageManifest $manifest,
        array $allowedPathPrefixes
    ): void {
        $this->assertOpen();
        $entries = $this->entries();
        (new PackageArchiveValidator())->validate($manifest, $entries, $allowedPathPrefixes);

        clearstatcache(true, $stagingDirectory);
        $rootStat = @lstat($stagingDirectory);
        $root = realpath($stagingDirectory);
        if (
            $rootStat === false
            || (($rootStat['mode'] & 0170000) !== 0040000)
            || is_link($stagingDirectory)
            || $root === false
            || $root !== $stagingDirectory
            || (($rootStat['mode'] & 0077) !== 0)
            || (($rootStat['mode'] & 0700) !== 0700)
            || (($rootStat['mode'] & 07000) !== 0)
        ) {
            throw new UpdaterException('The extraction staging directory must be private and pre-existing.');
        }

        foreach ($manifest->files() as $file) {
            $segments = explode('/', $file['path']);
            $filename = array_pop($segments);
            $parent = $root;
            foreach ($segments as $segment) {
                $parent .= DIRECTORY_SEPARATOR . $segment;
                clearstatcache(true, $parent);
                $stat = @lstat($parent);
                if ($stat === false) {
                    if (!@mkdir($parent, 0700)) {
                        throw new UpdaterException('A private extraction directory could not be created.');
                    }
                    clearstatcache(true, $parent);
                    $stat = @lstat($parent);
                }
                $parentReal = realpath($parent);
                if (
                    $stat === false
                    || (($stat['mode'] & 0170000) !== 0040000)
                    || is_link($parent)
                    || $parentReal !== $parent
                    || (($stat['mode'] & 0077) !== 0)
                    || (($stat['mode'] & 0700) !== 0700)
                    || (($stat['mode'] & 07000) !== 0)
                ) {
                    throw new UpdaterException('The extraction path contains an unsafe directory.');
                }
            }

            $target = $parent . DIRECTORY_SEPARATOR . $filename;
            if (file_exists($target) || is_link($target)) {
                throw new UpdaterException('The extraction target already exists.');
            }
            $index = $this->fileIndexes[$file['path']] ?? null;
            if ($index === null) {
                throw new UpdaterException('A validated ZIP file entry is unavailable.');
            }
            $this->extractOne($index, $file['path'], $target, $file['size'], $file['sha256']);
        }
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        if (!$this->archive->close()) {
            throw new UpdaterException('The immutable ZIP package snapshot could not be closed safely.');
        }
        $this->closed = true;

        clearstatcache(true, $this->snapshotPath);
        $stat = @lstat($this->snapshotPath);
        if ($stat === false) {
            $entries = @scandir(dirname($this->snapshotPath));
            if ($entries === false || in_array(basename($this->snapshotPath), $entries, true)) {
                throw new UpdaterException('The private ZIP snapshot file cannot be inspected after close.');
            }
            return;
        }
        if (
            (($stat['mode'] & 0170000) !== 0100000)
            || is_link($this->snapshotPath)
            || (($stat['mode'] & 0077) !== 0)
            || (($stat['mode'] & 07000) !== 0)
            || $stat['nlink'] !== 1
        ) {
            throw new UpdaterException('The private ZIP snapshot file is unsafe during cleanup.');
        }
        if (!@unlink($this->snapshotPath)) {
            throw new UpdaterException('The private ZIP snapshot file could not be removed.');
        }

        clearstatcache(true, $this->snapshotPath);
        $stat = @lstat($this->snapshotPath);
        if ($stat === false) {
            $entries = @scandir(dirname($this->snapshotPath));
            if ($entries === false || in_array(basename($this->snapshotPath), $entries, true)) {
                throw new UpdaterException('The private ZIP snapshot file cannot be inspected after close.');
            }
            return;
        }
        if (
            (($stat['mode'] & 0170000) !== 0100000)
            || is_link($this->snapshotPath)
            || (($stat['mode'] & 0077) !== 0)
            || $stat['nlink'] !== 1
        ) {
            throw new UpdaterException('The private ZIP snapshot file is unsafe during cleanup.');
        }
        if (!@unlink($this->snapshotPath)) {
            throw new UpdaterException('The private ZIP snapshot file could not be removed.');
        }
    }

    private function hashEntry(string $name, int $index, int $expectedSize): string
    {
        $stream = $this->archive->getStream($name);
        if ($stream === false) {
            throw new UpdaterException('A ZIP file entry could not be read.');
        }
        $context = hash_init('sha256');
        $bytes = 0;
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false) {
                    throw new UpdaterException('A ZIP file entry could not be read completely.');
                }
                if ($chunk === '') {
                    if (!feof($stream)) {
                        throw new UpdaterException('A ZIP file entry read stalled.');
                    }
                    break;
                }
                $bytes += strlen($chunk);
                if ($bytes > $expectedSize || $bytes > 20971520) {
                    throw new UpdaterException('A ZIP file entry exceeds its declared size.');
                }
                hash_update($context, $chunk);
            }
        } finally {
            fclose($stream);
        }
        if ($bytes !== $expectedSize) {
            throw new UpdaterException('A ZIP file entry size does not match its declaration.');
        }
        return hash_final($context);
    }

    private function extractOne(
        int $index,
        string $relativePath,
        string $target,
        int $expectedSize,
        string $expectedHash
    ): void {
        $stat = $this->archive->statIndex($index, \ZipArchive::FL_UNCHANGED);
        if ($stat === false || $stat['name'] !== $relativePath || $stat['size'] !== $expectedSize) {
            throw new UpdaterException('A ZIP entry changed between validation and extraction.');
        }

        $input = $this->archive->getStream($stat['name']);
        if ($input === false) {
            throw new UpdaterException('A validated ZIP entry could not be opened for extraction.');
        }
        $output = @fopen($target, 'x+b');
        if ($output === false) {
            fclose($input);
            throw new UpdaterException('A new release file could not be created safely.');
        }

        $failure = null;
        $cleanupFailed = false;
        try {
            if (!@chmod($target, 0600)) {
                throw new UpdaterException('A release file could not be assigned private permissions.');
            }

            $openedOutputStat = fstat($output);
            clearstatcache(true, $target);
            $openedPathStat = @lstat($target);
            if (
                $openedOutputStat === false
                || $openedPathStat === false
                || (($openedOutputStat['mode'] & 0170000) !== 0100000)
                || (($openedPathStat['mode'] & 0170000) !== 0100000)
                || is_link($target)
                || $openedOutputStat['dev'] !== $openedPathStat['dev']
                || $openedOutputStat['ino'] !== $openedPathStat['ino']
                || $openedPathStat['nlink'] !== 1
                || (($openedPathStat['mode'] & 0077) !== 0)
                || (($openedPathStat['mode'] & 07000) !== 0)
            ) {
                throw new UpdaterException('A staged package file failed private inode verification.');
            }

            $context = hash_init('sha256');
            $bytes = 0;
            while (!feof($input)) {
                $chunk = fread($input, 65536);
                if ($chunk === false) {
                    throw new UpdaterException('A ZIP entry failed during extraction.');
                }
                if ($chunk === '') {
                    if (!feof($input)) {
                        throw new UpdaterException('A ZIP entry extraction read stalled.');
                    }
                    break;
                }
                $bytes += strlen($chunk);
                if ($bytes > $expectedSize || $bytes > 20971520) {
                    throw new UpdaterException('A ZIP entry expanded beyond its signed size.');
                }
                hash_update($context, $chunk);
                self::writeAll($output, $chunk);
            }

            $digest = hash_final($context);
            if (
                !fflush($output)
                || $bytes !== $expectedSize
                || !hash_equals($expectedHash, $digest)
            ) {
                throw new UpdaterException('An extracted release file failed size or hash verification.');
            }

            $finalOutputStat = fstat($output);
            if ($finalOutputStat === false || $finalOutputStat['size'] !== $expectedSize) {
                throw new UpdaterException('A staged release file has an unexpected final size.');
            }

            $inputClosed = fclose($input);
            $input = null;
            $outputClosed = fclose($output);
            $output = null;
            if (!$inputClosed || !$outputClosed) {
                throw new UpdaterException('A ZIP entry or staged file stream could not be closed safely.');
            }

            clearstatcache(true, $target);
            $closedPathStat = @lstat($target);
            if (
                $closedPathStat === false
                || (($closedPathStat['mode'] & 0170000) !== 0100000)
                || is_link($target)
                || $closedPathStat['dev'] !== $openedOutputStat['dev']
                || $closedPathStat['ino'] !== $openedOutputStat['ino']
                || $closedPathStat['size'] !== $expectedSize
                || $closedPathStat['nlink'] !== 1
                || (($closedPathStat['mode'] & 0077) !== 0)
                || (($closedPathStat['mode'] & 07000) !== 0)
            ) {
                throw new UpdaterException('A staged package file changed after it was written.');
            }
        } catch (Throwable $exception) {
            $failure = $exception;
        } finally {
            if (is_resource($input)) {
                fclose($input);
            }
            if (is_resource($output)) {
                fclose($output);
            }
            if (
                $failure !== null
                && (file_exists($target) || is_link($target))
                && !@unlink($target)
            ) {
                $cleanupFailed = true;
            }
        }

        if ($cleanupFailed) {
            throw new UpdaterException(
                'A failed staged package file could not be safely removed.',
                0,
                $failure
            );
        }
        if ($failure !== null) {
            throw $failure;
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
                throw new UpdaterException('A release file could not be written completely.');
            }
            $offset += $written;
        }
    }

    private function assertOpen(): void
    {
        if ($this->closed) {
            throw new UpdaterException('The ZIP package snapshot is already closed.');
        }
    }

    public function __destruct()
    {
        try {
            $this->close();
        } catch (Throwable $ignored) {
            // Destructors must not throw; explicit close() reports cleanup failures.
        }
    }
}
