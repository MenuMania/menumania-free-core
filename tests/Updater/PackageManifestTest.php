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
        self::assertNull($first->migrationPlan());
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



    public function testRejectsFilePathThatConflictsWithAnotherFilesParentDirectory(): void
    {
        $manifest = json_decode($this->manifestJson(false), true, 512, JSON_THROW_ON_ERROR);
        $manifest['files'][] = [
            'path' => 'app/bootstrap.php/child.php',
            'size' => 1,
            'sha256' => hash('sha256', 'x'),
        ];

        $this->expectException(UpdaterException::class);
        PackageManifest::fromJson(json_encode($manifest, JSON_THROW_ON_ERROR));
    }

    public function testRejectsWindowsReservedPathSegments(): void
    {
        $this->expectException(UpdaterException::class);
        PackageManifest::fromJson($this->manifestJsonWithPath('app/CON.txt'));
    }

    public function testRejectsTrailingDotPathSegments(): void
    {
        $this->expectException(UpdaterException::class);
        PackageManifest::fromJson($this->manifestJsonWithPath('app/bootstrap.'));
    }

    public function testRejectsExcessivePathDepth(): void
    {
        $path = implode('/', array_merge(['app'], array_fill(0, 32, 'nested'), ['file.php']));
        $this->expectException(UpdaterException::class);
        PackageManifest::fromJson($this->manifestJsonWithPath($path));
    }

    public function testRejectsUnsupportedSchemaVersion(): void
    {
        $manifest = json_decode($this->manifestJson(false), true, 512, JSON_THROW_ON_ERROR);
        $manifest['schema_version'] = 3;

        $this->expectException(UpdaterException::class);
        PackageManifest::fromJson(json_encode($manifest, JSON_THROW_ON_ERROR));
    }


    public function testParsesSchemaTwoWithSignedMigrationPlan(): void
    {
        $manifest = PackageManifest::fromJson($this->manifestJsonWithDataSchema(
            ['menu' => 1],
            ['menu' => 2],
            [[
                'id' => 'menu-1-2',
                'resource' => 'menu',
                'from_version' => 1,
                'to_version' => 2,
                'required_free_bytes' => 4096,
            ]]
        ));

        self::assertSame(2, $manifest->schemaVersion());
        self::assertNotNull($manifest->migrationPlan());
        self::assertSame(['menu' => 1], $manifest->migrationPlan()->sourceVersions());
        self::assertSame(['menu' => 2], $manifest->migrationPlan()->targetVersions());
        self::assertSame('menu-1-2', $manifest->migrationPlan()->steps()[0]->id());
        self::assertSame(4096, $manifest->migrationPlan()->totalRequiredFreeBytes());
    }

    public function testSchemaTwoSupportsNoDataMigrationWhenVersionsAreUnchanged(): void
    {
        $manifest = PackageManifest::fromJson($this->manifestJsonWithDataSchema(
            ['menu' => 2],
            ['menu' => 2],
            []
        ));

        self::assertNotNull($manifest->migrationPlan());
        self::assertSame([], $manifest->migrationPlan()->steps());
    }

    public function testRejectsSignedMigrationPlanWithVersionGap(): void
    {
        $this->expectException(UpdaterException::class);
        PackageManifest::fromJson($this->manifestJsonWithDataSchema(
            ['menu' => 1],
            ['menu' => 3],
            [[
                'id' => 'menu-1-2',
                'resource' => 'menu',
                'from_version' => 1,
                'to_version' => 2,
                'required_free_bytes' => 0,
            ]]
        ));
    }

    public function testRejectsUnknownDataSchemaFields(): void
    {
        $manifest = json_decode($this->manifestJsonWithDataSchema(['menu' => 1], ['menu' => 1], []), true, 512, JSON_THROW_ON_ERROR);
        $manifest['data_schema']['unexpected'] = true;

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


    /**
     * @param array<string, int> $sourceVersions
     * @param array<string, int> $targetVersions
     * @param array<int, array{id: string, resource: string, from_version: int, to_version: int, required_free_bytes: int}> $steps
     */
    private function manifestJsonWithDataSchema(array $sourceVersions, array $targetVersions, array $steps): string
    {
        return json_encode([
            'schema_version' => 2,
            'package_id' => 'release-2',
            'source_version' => '1.0.0',
            'target_version' => '1.1.0',
            'min_php_version' => '8.0',
            'files' => [
                ['path' => 'app/bootstrap.php', 'size' => 12, 'sha256' => str_repeat('a', 64)],
            ],
            'data_schema' => [
                'source_versions' => $sourceVersions,
                'target_versions' => $targetVersions,
                'steps' => $steps,
            ],
        ], JSON_THROW_ON_ERROR);
    }

    private function manifestJsonWithPath(string $path): string
    {
        $manifest = json_decode($this->manifestJson(false), true, 512, JSON_THROW_ON_ERROR);
        $manifest['files'][0]['path'] = $path;

        return json_encode($manifest, JSON_THROW_ON_ERROR);
    }
}
