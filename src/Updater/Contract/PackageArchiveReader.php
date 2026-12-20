<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Updater\Contract;

/**
 * Opens a local package as an immutable snapshot for inspection/extraction.
 *
 * Implementations must reject non-regular input files and must not download
 * remote content. The returned snapshot must not silently reopen a mutable
 * pathname between entry inspection and extraction.
 */
interface PackageArchiveReader
{
    public function open(string $localPackagePath): PackageArchiveSnapshot;
}
