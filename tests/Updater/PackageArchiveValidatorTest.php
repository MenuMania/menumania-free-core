<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Tests\Updater;

use MenuMania\FreeCore\Updater\PackageArchiveEntry;
use MenuMania\FreeCore\Updater\PackageArchiveValidator;
use MenuMania\FreeCore\Updater\PackageManifest;
use MenuMania\FreeCore\Updater\UpdaterException;
use PHPUnit\Framework\TestCase;

final class PackageArchiveValidatorTest extends TestCase
{
    private function manifest(): PackageManifest
    {
        return PackageManifest::fromJson(json_encode([
            'schema_version' => 1,
            'package_id' => 'release-2',
            'source_version' => '1.0.0',
            'target_version' => '2.0.0',
            'min_php_version' => '8.0',
            'files' => [
                ['path' => 'src/Updater.php', 'size' => 12, 'sha256' => hash('sha256', 'hello world!')],
                ['path' => 'public/app.js', 'size' => 5, 'sha256' => hash('sha256', 'hello')],
            ],
        ], JSON_THROW_ON_ERROR));
    }

    /** @return PackageArchiveEntry[] */
    private function validEntries(): array
    {
        return [
            new PackageArchiveEntry('src', 'directory', 0, null),
            new PackageArchiveEntry('public', 'directory', 0, null),
            new PackageArchiveEntry('src/Updater.php', 'file', 12, hash('sha256', 'hello world!')),
            new PackageArchiveEntry('public/app.js', 'file', 5, hash('sha256', 'hello')),
        ];
    }


    public function testArchiveEntryRejectsWindowsReservedSegments(): void
    {
        $this->expectException(UpdaterException::class);
        new PackageArchiveEntry('src/CON.txt', 'file', 1, str_repeat('a', 64));
    }

    public function testArchiveEntryRejectsExcessiveDirectoryDepth(): void
    {
        $path = implode('/', array_merge(['src'], array_fill(0, 32, 'nested'), ['file.php']));
        $this->expectException(UpdaterException::class);
        new PackageArchiveEntry($path, 'file', 1, str_repeat('a', 64));
    }

    public function testAcceptsExactManifestFilesAndImpliedDirectories(): void
    {
        (new PackageArchiveValidator())->validate(
            $this->manifest(),
            $this->validEntries(),
            ['src/', 'public/']
        );

        self::assertTrue(true);
    }


    public function testAcceptsNestedDirectoriesWithinHostAllowlist(): void
    {
        $manifest = PackageManifest::fromJson(json_encode([
            'schema_version' => 1,
            'package_id' => 'release-nested',
            'source_version' => '1.0.0',
            'target_version' => '2.0.0',
            'min_php_version' => '8.0',
            'files' => [
                ['path' => 'src/sub/Updater.php', 'size' => 1, 'sha256' => hash('sha256', 'x')],
            ],
        ], JSON_THROW_ON_ERROR));

        $entries = [
            new PackageArchiveEntry('src', 'directory', 0, null),
            new PackageArchiveEntry('src/sub', 'directory', 0, null),
            new PackageArchiveEntry('src/sub/Updater.php', 'file', 1, hash('sha256', 'x')),
        ];

        (new PackageArchiveValidator())->validate($manifest, $entries, ['src/']);
        self::assertTrue(true);
    }

    public function testRejectsExtraArchiveFile(): void
    {
        $entries = $this->validEntries();
        $entries[] = new PackageArchiveEntry('src/extra.php', 'file', 1, hash('sha256', 'x'));

        $this->expectException(UpdaterException::class);
        (new PackageArchiveValidator())->validate($this->manifest(), $entries, ['src/', 'public/']);
    }

    public function testRejectsMissingManifestFile(): void
    {
        $entries = $this->validEntries();
        array_pop($entries);

        $this->expectException(UpdaterException::class);
        (new PackageArchiveValidator())->validate($this->manifest(), $entries, ['src/', 'public/']);
    }

    public function testRejectsSizeMismatch(): void
    {
        $entries = $this->validEntries();
        $entries[2] = new PackageArchiveEntry('src/Updater.php', 'file', 11, hash('sha256', 'hello world!'));

        $this->expectException(UpdaterException::class);
        (new PackageArchiveValidator())->validate($this->manifest(), $entries, ['src/', 'public/']);
    }

    public function testRejectsHashMismatch(): void
    {
        $entries = $this->validEntries();
        $entries[2] = new PackageArchiveEntry('src/Updater.php', 'file', 12, str_repeat('0', 64));

        $this->expectException(UpdaterException::class);
        (new PackageArchiveValidator())->validate($this->manifest(), $entries, ['src/', 'public/']);
    }

    public function testRejectsSymlinkEntry(): void
    {
        $entries = $this->validEntries();
        $entries[] = new PackageArchiveEntry('src/link.php', 'symlink', 0, null);

        $this->expectException(UpdaterException::class);
        (new PackageArchiveValidator())->validate($this->manifest(), $entries, ['src/', 'public/']);
    }

    public function testRejectsCaseInsensitivePathCollision(): void
    {
        $entries = $this->validEntries();
        $entries[] = new PackageArchiveEntry('SRC/updater.php', 'file', 12, hash('sha256', 'hello world!'));

        $this->expectException(UpdaterException::class);
        (new PackageArchiveValidator())->validate($this->manifest(), $entries, ['src/', 'public/']);
    }

    public function testRejectsPathOutsideHostAllowlist(): void
    {
        $this->expectException(UpdaterException::class);
        (new PackageArchiveValidator())->validate($this->manifest(), $this->validEntries(), ['src/']);
    }

    public function testRejectsArchiveEntryOutsideHostAllowlist(): void
    {
        $entries = $this->validEntries();
        $entries[] = new PackageArchiveEntry('config/secrets.php', 'file', 1, hash('sha256', 'x'));

        $this->expectException(UpdaterException::class);
        (new PackageArchiveValidator())->validate($this->manifest(), $entries, ['src/', 'public/']);
    }

    public function testRejectsInvalidHostAllowlist(): void
    {
        $this->expectException(UpdaterException::class);
        (new PackageArchiveValidator())->validate($this->manifest(), $this->validEntries(), ['../']);
    }

    public function testRejectsUnlistedDirectory(): void
    {
        $entries = $this->validEntries();
        $entries[] = new PackageArchiveEntry('src/unused', 'directory', 0, null);

        $this->expectException(UpdaterException::class);
        (new PackageArchiveValidator())->validate($this->manifest(), $entries, ['src/', 'public/']);
    }
}
