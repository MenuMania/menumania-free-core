<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Updater;

/**
 * Compares inspected archive metadata with the signed manifest and host policy.
 *
 * This class does not read or extract an archive. An archive-reader adapter
 * must produce entries from the same immutable package snapshot later used
 * for extraction; otherwise a time-of-check/time-of-use gap would remain.
 */
final class PackageArchiveValidator
{
    /**
     * @param iterable<PackageArchiveEntry> $entries
     * @param string[] $allowedPathPrefixes Host-controlled relative directory prefixes, e.g. ["src/", "public/"].
     */
    public function validate(
        PackageManifest $manifest,
        iterable $entries,
        array $allowedPathPrefixes
    ): void {
        $prefixes = $this->validatePrefixes($allowedPathPrefixes);
        $expectedFiles = [];
        $expectedDirectories = [];

        foreach ($manifest->files() as $file) {
            $path = $file['path'];
            if (!$this->isAllowed($path, $prefixes)) {
                throw new UpdaterException('The signed manifest contains a path outside the host allowlist.');
            }

            $expectedFiles[$path] = $file;
            $segments = explode('/', $path);
            array_pop($segments);
            $parent = '';
            foreach ($segments as $segment) {
                $parent = $parent === '' ? $segment : $parent . '/' . $segment;
                $expectedDirectories[$parent] = true;
            }
        }

        $seen = [];
        $seenFiles = [];
        $entryCount = 0;

        foreach ($entries as $entry) {
            if (!$entry instanceof PackageArchiveEntry) {
                throw new UpdaterException('The archive reader returned an unsupported entry.'); 
            }
            $entryCount++;
            if ($entryCount > 4000) {
                throw new UpdaterException('The archive contains too many entries.');
            }

            $path = $entry->path();
            $collisionKey = strtolower($path);
            if (isset($seen[$collisionKey])) {
                throw new UpdaterException('The archive contains duplicate or colliding paths.');
            }
            $seen[$collisionKey] = true;

            if ($entry->type() === 'symlink' || $entry->type() === 'hardlink' || $entry->type() === 'special') {
                throw new UpdaterException('The archive contains a link or special filesystem entry.');
            }

            if ($entry->type() === 'directory') {
                if (!isset($expectedDirectories[$path]) || !$this->isAllowedDirectory($path, $prefixes)) {
                    throw new UpdaterException('The archive contains an unlisted directory.');
                }
                continue;
            }

            if (!$this->isAllowed($path, $prefixes) || !isset($expectedFiles[$path])) {
                throw new UpdaterException('The archive contains an unlisted file.');
            }

            $expected = $expectedFiles[$path];
            if (
                $entry->size() !== $expected['size']
                || $entry->sha256() === null
                || !hash_equals($expected['sha256'], $entry->sha256())
            ) {
                throw new UpdaterException('An archive file does not match its signed manifest metadata.');
            }
            $seenFiles[$path] = true;
        }

        if (count($seenFiles) !== count($expectedFiles)) {
            throw new UpdaterException('The archive is missing one or more signed manifest files.');
        }
    }

    /**
     * @param string[] $prefixes
     * @return string[]
     */
    private function validatePrefixes(array $prefixes): array
    {
        if ($prefixes === [] || array_keys($prefixes) !== range(0, count($prefixes) - 1)) {
            throw new UpdaterException('The host archive path allowlist is empty or invalid.');
        }

        $normalized = [];
        foreach ($prefixes as $prefix) {
            if (
                !is_string($prefix)
                || $prefix === ''
                || strlen($prefix) > 240
                || $prefix[0] === '/'
                || strpos($prefix, '\\') !== false
                || strpos($prefix, ':') !== false
                || preg_match('/^[A-Za-z0-9._\/-]+$/D', $prefix) !== 1
            ) {
                throw new UpdaterException('The host archive path allowlist contains an invalid prefix.');
            }

            $prefix = rtrim($prefix, '/');
            if ($prefix === '') {
                throw new UpdaterException('The host archive path allowlist cannot include the root.');
            }
            $segments = explode('/', $prefix);
            if (count($segments) > 32) {
                throw new UpdaterException('The host archive path allowlist exceeds the maximum directory depth.');
            }
            foreach ($segments as $segment) {
                if (
                    $segment === ''
                    || $segment === '.'
                    || $segment === '..'
                    || substr($segment, -1) === '.'
                    || preg_match('/^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\\..*)?$/iD', $segment) === 1
                ) {
                    throw new UpdaterException('The host archive path allowlist contains an unsafe prefix.');
                }
            }
            $normalized[] = $prefix . '/';
        }

        if (count(array_unique(array_map('strtolower', $normalized))) !== count($normalized)) {
            throw new UpdaterException('The host archive path allowlist contains duplicate prefixes.');
        }

        return $normalized;
    }

    /**
     * @param string[] $prefixes
     */
    private function isAllowed(string $path, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (strpos($path, $prefix) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string[] $prefixes
     */
    private function isAllowedDirectory(string $path, array $prefixes): bool
    {
        foreach ($prefixes as $prefix) {
            if (rtrim($prefix, '/') === $path || strpos($path . '/', $prefix) === 0) {
                return true;
            }
        }

        return false;
    }
}
