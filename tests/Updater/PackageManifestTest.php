<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Tests\Updater;

use MenuMania\FreeCore\Updater\PackageManifest;
use MenuMania\FreeCore\Updater\UpdaterException;
use PHPUnit\Framework\TestCase;

final class PackageManifestTest extends TestCase
{
    public function testParsesManifestAndProducesDeterministicCanonicalBytes(): void
    {
        $first = PackageManifest::fromJson($this->manifestJson(false));
        $second = PackageManifest::fromJson($this->manifestJson(true));

        self::assertSame($first->canonicalBytes(), $second->canonicalBytes());
        self::assertSame('release-1', $first->packageId());
        self::assertSame('1.0.0', $first->sourceVersion());
        self::assertSame('1.1.0', $first->targetVersion());
        self::assertSame('8.0', $first->minimumPhpVersion());
        self::assertSame(
            [['path' => 'app/bootstrap.php', 'size' => 12, 'sha256' => str_repeat('a', 64)]],
            $first->files()
        );
    }

    public function testRejectsPathTraversalAndAbsolutePaths(): void
    {
        foreach (['../outside.php', '/absolute.php', 'app/../../outside.php', 'app\\\\outside.php'] as $path) {
            try {
                PackageManifest::fromJson($this->manifestJsonWithPath($path));
                self::fail('Unsafe paths must be rejected.');
            } catch (UpdaterException $exception) {
                self::assertStringContainsString('path', strtolower($exception->getMessage()));
            }
        }
    }

    public function testRejectsCaseInsensitivePathCollisions(): void
    {
        $manifest = [
            'schema_version' => 1,
            'package_id' => 'release-1',
            'source_version' => '1.0.0',
            'target_version' => '1.1.0',
            'min_php_version' => '8.0',
            'files' => [
                ['path' => 'App/Bootstrap.php', 'size' => 1, 'sha256' => str_repeat('a', 64)],
                ['path' => 'app/bootstrap.php', 'size' => 1, 'sha256' => str_repeat('b', 64)],
            ],
        ];

        $this->expectException(UpdaterException::class);
        PackageManifest::fromJson(json_encode($manifest, JSON_THROW_ON_ERROR));
    }

    public function testRejectsUnknownManifestFields(): void
    {
        $manifest = json_decode($this->manifestJson(false), true, 512, JSON_THROW_ON_ERROR);
        $manifest['unexpected'] = true;

        $this->expectException(UpdaterException::class);
        PackageManifest::fromJson(json_encode($manifest, JSON_THROW_ON_ERROR));
    }

    public function testRejectsDowngradeManifest(): void
    {
        $manifest = json_decode($this->manifestJson(false), true, 512, JSON_THROW_ON_ERROR);
        $manifest['source_version'] = '2.0.0';

        $this->expectException(UpdaterException::class);
        PackageManifest::fromJson(json_encode($manifest, JSON_THROW_ON_ERROR));
    }

    public function testRejectsUnsupportedPathCharacters(): void
    {
        $this->expectException(UpdaterException::class);
        PackageManifest::fromJson($this->manifestJsonWithPath('app/unsafe name.php'));
    }

    public function testRejectsUnsupportedSchemaVersion(): void
    {
        $manifest = json_decode($this->manifestJson(false), true, 512, JSON_THROW_ON_ERROR);
        $manifest['schema_version'] = 2;

        $this->expectException(UpdaterException::class);
        PackageManifest::fromJson(json_encode($manifest, JSON_THROW_ON_ERROR));
    }

    private function manifestJson(bool $reverseKeys): string
    {
        $manifest = [
            'schema_version' => 1,
            'package_id' => 'release-1',
            'source_version' => '1.0.0',
            'target_version' => '1.1.0',
            'min_php_version' => '8.0',
            'files' => [
                ['path' => 'app/bootstrap.php', 'size' => 12, 'sha256' => str_repeat('a', 64)],
            ],
        ];

        if ($reverseKeys) {
            $manifest = array_reverse($manifest, true);
            $manifest['files'][0] = array_reverse($manifest['files'][0], true);
        }

        return json_encode($manifest, JSON_THROW_ON_ERROR);
    }

    private function manifestJsonWithPath(string $path): string
    {
        $manifest = json_decode($this->manifestJson(false), true, 512, JSON_THROW_ON_ERROR);
        $manifest['files'][0]['path'] = $path;

        return json_encode($manifest, JSON_THROW_ON_ERROR);
    }
}
