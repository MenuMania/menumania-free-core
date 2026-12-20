<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Updater\Infrastructure;

use MenuMania\FreeCore\Updater\Contract\PackageArchiveReader;
use MenuMania\FreeCore\Updater\Contract\PackageArchiveSnapshot;
use MenuMania\FreeCore\Updater\UpdaterException;

/**
 * Opens ZIP packages through a private, bounded snapshot.
 *
 * The snapshot directory must be pre-provisioned, private (mode 0700 or
 * stricter), and outside the active release and persistent host state.
 */
final class ZipPackageArchiveReader implements PackageArchiveReader
{
    private string $snapshotDirectory;
    private int $maximumArchiveBytes;

    public function __construct(string $snapshotDirectory, int $maximumArchiveBytes = 125829120)
    {
        if ($maximumArchiveBytes < 1 || $maximumArchiveBytes > 268435456) {
            throw new UpdaterException('The ZIP snapshot size limit is invalid.');
        }
        $this->snapshotDirectory = $snapshotDirectory;
        $this->maximumArchiveBytes = $maximumArchiveBytes;
    }

    public function open(string $localPackagePath): PackageArchiveSnapshot
    {
        if (!class_exists('ZipArchive')) {
            throw new UpdaterException('The PHP ZIP extension is required to read update packages.');
        }

        if (strpos($localPackagePath, '://') !== false) {
            throw new UpdaterException('The update package must use a local filesystem path.');
        }
        clearstatcache(true, $localPackagePath);
        $sourceStat = @lstat($localPackagePath);
        $sourceReal = realpath($localPackagePath);
        if (
            $sourceStat === false
            || (($sourceStat['mode'] & 0170000) !== 0100000)
            || is_link($localPackagePath)
            || $sourceReal === false
            || $sourceStat['size'] < 1
            || $sourceStat['size'] > $this->maximumArchiveBytes
        ) {
            throw new UpdaterException('The local update package is not a permitted regular file.');
        }

        clearstatcache(true, $this->snapshotDirectory);
        $directoryStat = @lstat($this->snapshotDirectory);
        $directory = realpath($this->snapshotDirectory);
        if (
            $directoryStat === false
            || (($directoryStat['mode'] & 0170000) !== 0040000)
            || is_link($this->snapshotDirectory)
            || $directory === false
            || (($directoryStat['mode'] & 0077) !== 0)
            || (($directoryStat['mode'] & 07000) !== 0)
            || (($directoryStat['mode'] & 0700) !== 0700)
            || (($directoryStat['mode'] & 07000) !== 0)
        ) {
            throw new UpdaterException('The ZIP snapshot directory must be an existing private directory.');
        }

        $input = @fopen($localPackagePath, 'rb');
        if ($input === false) {
            throw new UpdaterException('The local update package could not be opened.');
        }
        $openedStat = fstat($input);
        if (
            $openedStat === false
            || (($openedStat['mode'] & 0170000) !== 0100000)
            || $openedStat['dev'] !== $sourceStat['dev']
            || $openedStat['ino'] !== $sourceStat['ino']
            || $openedStat['size'] !== $sourceStat['size']
        ) {
            fclose($input);
            throw new UpdaterException('The local update package changed while it was being opened.');
        }

        $snapshotPath = $directory . DIRECTORY_SEPARATOR . 'package-' . bin2hex(random_bytes(16)) . '.zip';
        $output = @fopen($snapshotPath, 'x+b');
        if ($output === false) {
            fclose($input);
            throw new UpdaterException('A private ZIP snapshot could not be created.');
        }

        $ok = false;
        try {
            if (!@chmod($snapshotPath, 0600)) {
                throw new UpdaterException('The private ZIP snapshot permissions could not be set.');
            }
            $copied = 0;
            while (!feof($input)) {
                $chunk = fread($input, 65536);
                if ($chunk === false) {
                    throw new UpdaterException('The local update package could not be read completely.');
                }
                if ($chunk === '') {
                    if (!feof($input)) {
                        throw new UpdaterException('The local update package read stalled.');
                    }
                    break;
                }
                $copied += strlen($chunk);
                if ($copied > $this->maximumArchiveBytes) {
                    throw new UpdaterException('The local update package exceeds the archive size limit.');
                }
                self::writeAll($output, $chunk);
            }
            $finalSourceStat = fstat($input);
            if (
                !fflush($output)
                || $copied !== $sourceStat['size']
                || $finalSourceStat === false
                || $finalSourceStat['size'] !== $openedStat['size']
                || $finalSourceStat['mtime'] !== $openedStat['mtime']
                || $finalSourceStat['ctime'] !== $openedStat['ctime']
            ) {
                throw new UpdaterException('The local update package changed or could not be snapshotted.');
            }

            $inputClosed = fclose($input);
            $input = null;
            $outputClosed = fclose($output);
            $output = null;
            if (!$inputClosed || !$outputClosed) {
                throw new UpdaterException('The local package or private snapshot stream could not be closed safely.');
            }
            $ok = true;
        } finally {
            if (is_resource($input)) {
                fclose($input);
            }
            if (is_resource($output)) {
                fclose($output);
            }
            if (!$ok) {
                self::removeSnapshotFile($snapshotPath);
            }
        }

        clearstatcache(true, $snapshotPath);
        $snapshotStat = @lstat($snapshotPath);
        $snapshotReal = realpath($snapshotPath);
        if (
            $snapshotStat === false
            || (($snapshotStat['mode'] & 0170000) !== 0100000)
            || is_link($snapshotPath)
            || $snapshotReal !== $snapshotPath
            || dirname($snapshotReal) !== $directory
            || (($snapshotStat['mode'] & 0077) !== 0)
            || (($snapshotStat['mode'] & 07000) !== 0)
            || $snapshotStat['nlink'] !== 1
            || $snapshotStat['size'] !== $copied
        ) {
            self::removeSnapshotFile($snapshotPath);
            throw new UpdaterException('The private ZIP snapshot failed post-copy verification.');
        }

        $archive = new \ZipArchive();
        $opened = $archive->open($snapshotPath, \ZipArchive::RDONLY | \ZipArchive::CHECKCONS);
        if ($opened !== true) {
            self::removeSnapshotFile($snapshotPath);
            throw new UpdaterException('The local update package is not a consistent readable ZIP archive.');
        }

        return new ZipPackageArchiveSnapshot($archive, $snapshotPath);
    }


    private static function removeSnapshotFile(string $path): void
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if ($stat === false) {
            $entries = @scandir(dirname($path));
            if ($entries === false || in_array(basename($path), $entries, true)) {
                throw new UpdaterException('A failed ZIP snapshot file cannot be inspected for cleanup.');
            }
            return;
        }
        if (
            (($stat['mode'] & 0170000) !== 0100000)
            || is_link($path)
            || (($stat['mode'] & 0077) !== 0)
            || (($stat['mode'] & 07000) !== 0)
            || $stat['nlink'] !== 1
        ) {
            throw new UpdaterException('A failed ZIP snapshot file is unsafe to remove.');
        }
        if (!@unlink($path)) {
            throw new UpdaterException('A failed ZIP snapshot file could not be removed.');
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
                throw new UpdaterException('The private ZIP snapshot could not be written completely.');
            }
            $offset += $written;
        }
    }
}
