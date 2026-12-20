<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Tests\Updater\Infrastructure;

use MenuMania\FreeCore\Updater\Infrastructure\ZipPackageArchiveReader;
use MenuMania\FreeCore\Updater\PackageManifest;
use MenuMania\FreeCore\Updater\UpdaterException;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class ZipPackageArchiveReaderTest extends TestCase
{
    private string $root;
    private string $source;
    private string $snapshots;
    private string $staging;

    protected function setUp(): void
    {
        if (!class_exists(ZipArchive::class)) {
            self::markTestSkipped('The ZIP extension is required for ZIP reader tests.');
        }
        $this->root = sys_get_temp_dir() . '/menumania-zip-test-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
        $this->snapshots = $this->root . '/snapshots';
        $this->staging = $this->root . '/staging';
        mkdir($this->snapshots, 0700);
        mkdir($this->staging, 0700);
        $this->source = $this->root . '/package.zip';
    }

    protected function tearDown(): void
    {
        if (!isset($this->root) || !is_dir($this->root)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($this->root);
    }

    private function writeZip(array $files): void
    {
        $zip = new ZipArchive();
        self::assertTrue($zip->open($this->source, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        foreach ($files as $path => $contents) {
            self::assertTrue($zip->addFromString($path, $contents));
        }
        self::assertTrue($zip->close());
    }

    private function manifest(string $contents): PackageManifest
    {
        return PackageManifest::fromJson(json_encode([
            'schema_version' => 1,
            'package_id' => 'zip-reader-test',
            'source_version' => '1.0.0',
            'target_version' => '2.0.0',
            'min_php_version' => '8.0',
            'files' => [[
                'path' => 'src/Updater.php',
                'size' => strlen($contents),
                'sha256' => hash('sha256', $contents),
            ]],
        ], JSON_THROW_ON_ERROR));
    }

    public function testReadsSnapshotAndExtractsOnlyManifestFilesWithVerifiedBytes(): void
    {
        $contents = "<?php return 'safe';";
        $this->writeZip(['src/Updater.php' => $contents]);
        $reader = new ZipPackageArchiveReader($this->snapshots);
        $snapshot = $reader->open($this->source);
        try {
            $entries = iterator_to_array((function () use ($snapshot) {
                yield from $snapshot->entries();
            })());
            self::assertCount(1, $entries);
            self::assertSame('src/Updater.php', $entries[0]->path());
            self::assertSame(hash('sha256', $contents), $entries[0]->sha256());

            $snapshot->extractValidated($this->staging, $this->manifest($contents), ['src/']);
            self::assertSame($contents, file_get_contents($this->staging . '/src/Updater.php'));
            self::assertSame(0600, fileperms($this->staging . '/src/Updater.php') & 0777);
        } finally {
            $snapshot->close();
        }
        self::assertSame([], glob($this->snapshots . '/*'));
    }

    public function testRejectsExtraArchiveEntry(): void
    {
        $this->writeZip(['src/Updater.php' => 'ok', 'src/extra.php' => 'extra']);
        $snapshot = (new ZipPackageArchiveReader($this->snapshots))->open($this->source);
        try {
            $this->expectException(UpdaterException::class);
            $snapshot->extractValidated($this->staging, $this->manifest('ok'), ['src/']);
        } finally {
            $snapshot->close();
        }
    }


    public function testRejectsRepeatedTrailingDirectorySeparators(): void
    {
        $this->writeZip(['src//' => '']);
        $snapshot = (new ZipPackageArchiveReader($this->snapshots))->open($this->source);
        try {
            $this->expectException(UpdaterException::class);
            iterator_to_array((function () use ($snapshot) {
                yield from $snapshot->entries();
            })());
        } finally {
            $snapshot->close();
        }
    }


    public function testSnapshotCloseIsIdempotentAndDisablesFurtherReads(): void
    {
        $this->writeZip(['src/Updater.php' => 'ok']);
        $snapshot = (new ZipPackageArchiveReader($this->snapshots))->open($this->source);
        $snapshot->close();
        $snapshot->close();

        self::assertSame([], glob($this->snapshots . '/*'));
        $this->expectException(UpdaterException::class);
        $snapshot->entries();
    }

    public function testRejectsStreamWrapperPackageInput(): void
    {
        $this->expectException(UpdaterException::class);
        (new ZipPackageArchiveReader($this->snapshots))->open('data://text/plain,not-a-local-file');
    }

    public function testRejectsNonRegularPackageInput(): void
    {
        $this->expectException(UpdaterException::class);
        (new ZipPackageArchiveReader($this->snapshots))->open($this->root);
    }


    public function testRejectsSymlinkPackageInput(): void
    {
        $this->writeZip(['src/Updater.php' => 'ok']);
        $link = $this->root . '/package-link.zip';
        if (!@symlink($this->source, $link)) {
            self::markTestSkipped('Symlinks are not available in this test environment.');
        }
        $this->expectException(UpdaterException::class);
        (new ZipPackageArchiveReader($this->snapshots))->open($link);
    }


    public function testRejectsSpecialPermissionBitsOnSnapshotDirectory(): void
    {
        $this->writeZip(['src/Updater.php' => 'ok']);
        if (!@chmod($this->snapshots, 02700) || (fileperms($this->snapshots) & 07000) === 0) {
            self::markTestSkipped('Special directory permission bits cannot be set in this environment.');
        }

        $this->expectException(UpdaterException::class);
        (new ZipPackageArchiveReader($this->snapshots))->open($this->source);
    }

    public function testRejectsNonPrivateSnapshotDirectory(): void
    {
        chmod($this->snapshots, 0755);
        $this->writeZip(['src/Updater.php' => 'ok']);
        $this->expectException(UpdaterException::class);
        (new ZipPackageArchiveReader($this->snapshots))->open($this->source);
    }
}
