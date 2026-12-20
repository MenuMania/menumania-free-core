<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Updater;

/**
 * Metadata for one archive entry, produced by a trusted archive-reader adapter.
 *
 * The adapter must calculate size and SHA-256 from the exact bytes that will
 * later be extracted, and must reject malformed archive encodings.
 */
final class PackageArchiveEntry
{
    private string $path;
    private string $type;
    private int $size;
    private ?string $sha256;

    public function __construct(string $path, string $type, int $size, ?string $sha256)
    {
        if (
            $path === ''
            || strlen($path) > 240
            || $path[0] === '/'
            || strpos($path, '\\') !== false
            || strpos($path, ':') !== false
            || preg_match('/^[A-Za-z0-9._\/-]+$/D', $path) !== 1
        ) {
            throw new UpdaterException('An archive entry path is unsafe.');
        }

        $segments = explode('/', $path);
        if (count($segments) > 32) {
            throw new UpdaterException('An archive entry path exceeds the maximum directory depth.');
        }
        foreach ($segments as $segment) {
            if (
                $segment === ''
                || $segment === '.'
                || $segment === '..'
                || substr($segment, -1) === '.'
                || preg_match('/^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\\..*)?$/iD', $segment) === 1
            ) {
                throw new UpdaterException('An archive entry path is unsafe.');
            }
        }

        if (!in_array($type, ['file', 'directory', 'symlink', 'hardlink', 'special'], true)) {
            throw new UpdaterException('An archive entry type is unsupported.');
        }
        if ($size < 0) {
            throw new UpdaterException('An archive entry size is invalid.');
        }
        if ($type === 'file' && ($sha256 === null || preg_match('/^[a-f0-9]{64}$/D', $sha256) !== 1)) {
            throw new UpdaterException('An archive file hash is invalid.');
        }
        if ($type === 'directory' && ($size !== 0 || $sha256 !== null)) {
            throw new UpdaterException('An archive directory entry has file metadata.');
        }

        $this->path = $path;
        $this->type = $type;
        $this->size = $size;
        $this->sha256 = $sha256;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function type(): string
    {
        return $this->type;
    }

    public function size(): int
    {
        return $this->size;
    }

    public function sha256(): ?string
    {
        return $this->sha256;
    }
}
