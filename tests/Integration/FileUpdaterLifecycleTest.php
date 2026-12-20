<?php

declare(strict_types=1);

namespace MenuMania\\FreeCore\\Tests\\Integration;

use DateTimeImmutable;
use MenuMania\\FreeCore\\Contract\\Clock;
use MenuMania\\FreeCore\\Updater\\Contract\\DataSchemaVersionProvider;
use MenuMania\\FreeCore\\Updater\\Contract\\ManifestSignatureVerifier;
use MenuMania\\FreeCore\\Updater\\Contract\\MigrationBackupProvider;
use MenuMania\\FreeCore\\Updater\\Contract\\PackageArchiveReader;
use MenuMania\\FreeCore\\Updater\\Contract\\PackageArchiveSnapshot;
use MenuMania\\FreeCore\\Updater\\Contract\\ReleaseHealthChecker;
use MenuMania\\FreeCore\\Updater\\Contract\\WriteQuiescenceController;
use MenuMania\\FreeCore\\Updater\\Infrastructure\\Filesystem\\FileMaintenanceGate;
use MenuMania\\FreeCore\\Updater\\Infrastructure\\Filesystem\\FileReleaseManager;
use MenuMania\\FreeCore\\Updater\\Infrastructure\\Filesystem\\FileUpdaterJournal;
use MenuMania\\FreeCore\\Updater\\Infrastructure\\Filesystem\\FileUpdaterLock;
use MenuMania\\FreeCore\\Updater\\PackageArchiveEntry;
use MenuMania\\FreeCore\\Updater\\PackageArchiveValidator;
use MenuMania\\FreeCore\\Updater\\SignedPackageManifestVerifier;
use MenuMania\\FreeCore\\Updater\\UpdaterCoordinator;
use PHPUnit\\Framework\\TestCase;

final class FileUpdaterLifecycleTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/menumania-updater-integration-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
        mkdir($this->root . '/releases', 0755);
        mkdir($this->root . '/staging', 0700);
        mkdir($this->root . '/public', 0755);
        mkdir($this->root . '/control', 0700);
    }

    protected function tearDown(): void
    {
        if (!isset($this->root) || !is_dir($this->root)) {
            return;
        }
        $iterator = new \\RecursiveIteratorIterator(
            new \\RecursiveDirectoryIterator($this->root, \\FilesystemIterator::SKIP_DOTS),
            \\RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if ($item->isDir() && !$item->isLink()) {
                @chmod($item->getPathname(), 0700);
            } elseif (!$item->isLink()) {
                @chmod($item->getPathname(), 0600);
            }
        }
        $iterator = new \\RecursiveIteratorIterator(
            new \\RecursiveDirectoryIterator($this->root, \\FilesystemIterator::SKIP_DOTS),
            \\RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() && !$item->isLink()
                ? @rmdir($item->getPathname())
                : @unlink($item->getPathname());
        }
        @rmdir($this->root);
    }

    public function testCoordinatesConcreteFileAdaptersThroughSuccessfulUpdate(): void
    {
        $clock = new class implements Clock {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-12-20T07:00:00+00:00');
            }
        };
        $quiescence = new class implements WriteQuiescenceController {
            public int $blocked = 0;
            public int $resumed = 0;

            public function blockAndDrain(): void
            {
                $this->blocked++;
            }

            public function resume(): void
            {
                $this->resumed++;
            }
        };

        $releases = new FileReleaseManager(
            $this->root . '/releases',
            $this->root . '/staging',
            $this->root . '/public/current'
        );
        $initialStage = $releases->createStagingDirectory('1.0.0');
        mkdir($initialStage . '/app', 0700);
        file_put_contents($initialStage . '/app/bootstrap.php', 'old release');
        chmod($initialStage . '/app/bootstrap.php', 0600);
        $initialRelease = $releases->promoteStagingDirectory($initialStage, '1.0.0');
        $releases->activate($initialRelease);

        $contents = 'hello world!';
        $digest = hash('sha256', $contents);
        $reader = new class($contents, $digest) implements PackageArchiveReader {
            private string $contents;
            private string $digest;

            public function __construct(string $contents, string $digest)
            {
                $this->contents = $contents;
                $this->digest = $digest;
            }

            public function open(string $localPackagePath): PackageArchiveSnapshot
            {
                if ($localPackagePath !== '/local/package.zip') {
                    throw new \\RuntimeException('Unexpected package path.');
                }
                return new class($this->contents, $this->digest) implements PackageArchiveSnapshot {
                    private string $contents;
                    private string $digest;

                    public function __construct(string $contents, string $digest)
                    {
                        $this->contents = $contents;
                        $this->digest = $digest;
                    }

                    public function entries(): iterable
                    {
                        return [new PackageArchiveEntry('app/bootstrap.php', 'file', strlen($this->contents), $this->digest)];
                    }

                    public function extractValidated(
                        string $stagingDirectory,
                        \\MenuMania\\FreeCore\\Updater\\PackageManifest $manifest,
                        array $allowedPathPrefixes
                    ): void {
                        if ($manifest->files()[0]['sha256'] !== $this->digest || $allowedPathPrefixes !== ['app/']) {
                            throw new \\RuntimeException('Unexpected signed extraction contract.');
                        }
                        mkdir($stagingDirectory . '/app', 0700);
                        file_put_contents($stagingDirectory . '/app/bootstrap.php', $this->contents);
                        chmod($stagingDirectory . '/app/bootstrap.php', 0600);
                    }

                    public function close(): void
                    {
                    }
                };
            }
        };

        $signatureVerifier = new class implements ManifestSignatureVerifier {
            public function verify(string $message, string $signature): bool
            {
                return $message !== '' && $signature === 'valid';
            }
        };
        $versions = new class implements DataSchemaVersionProvider {
            public function currentVersions(): array
            {
                return [];
            }

            public function verifyVersions(array $expectedVersions): void
            {
                if ($expectedVersions !== []) {
                    throw new \\RuntimeException('No data resources are configured.');
                }
            }
        };
        $backups = new class implements MigrationBackupProvider {
            public function create(string $resource, int $schemaVersion): \\MenuMania\\FreeCore\\Updater\\MigrationBackupReference
            {
                throw new \\RuntimeException('No migration backup should be requested.');
            }

            public function verify(\\MenuMania\\FreeCore\\Updater\\MigrationBackupReference $backup): void
            {
                throw new \\RuntimeException('No migration backup should be verified.');
            }

            public function restore(\\MenuMania\\FreeCore\\Updater\\MigrationBackupReference $backup): void
            {
                throw new \\RuntimeException('No migration backup should be restored.');
            }

            public function verifyRestored(\\MenuMania\\FreeCore\\Updater\\MigrationBackupReference $backup): void
            {
                throw new \\RuntimeException('No migration backup should be checked.');
            }
        };
        $health = new class($releases) implements ReleaseHealthChecker {
            private FileReleaseManager $releases;

            public function __construct(FileReleaseManager $releases)
            {
                $this->releases = $releases;
            }

            public function verify(string $releasePath, string $expectedVersion): void
            {
                if (
                    $this->releases->activeRelease() !== $releasePath
                    || basename($releasePath) !== $expectedVersion
                    || !is_file($releasePath . '/app/bootstrap.php')
                ) {
                    throw new \\RuntimeException('The activated release failed its health check.');
                }
            }
        };

        $coordinator = new UpdaterCoordinator(
            new SignedPackageManifestVerifier($signatureVerifier),
            $reader,
            new PackageArchiveValidator(),
            $releases,
            new FileUpdaterLock($this->root . '/control'),
            new FileMaintenanceGate($this->root . '/control', $clock, $quiescence),
            new FileUpdaterJournal($this->root . '/control'),
            $backups,
            $versions,
            $health,
            $clock,
            ['app/']
        );

        $manifest = json_encode([
            'schema_version' => 1,
            'package_id' => 'release-2',
            'source_version' => '1.0.0',
            'target_version' => '2.0.0',
            'min_php_version' => '8.0',
            'files' => [[
                'path' => 'app/bootstrap.php',
                'size' => strlen($contents),
                'sha256' => $digest,
            ]],
        ], JSON_THROW_ON_ERROR);

        $active = $coordinator->update('/local/package.zip', $manifest, 'valid', []);

        self::assertSame($this->root . '/releases/2.0.0', $active);
        self::assertSame($active, $releases->activeRelease());
        self::assertSame($contents, file_get_contents($active . '/app/bootstrap.php'));
        self::assertFalse($coordinator->recover());
        self::assertFalse((new FileMaintenanceGate($this->root . '/control', $clock, $quiescence))->isActive());
        self::assertNull((new FileUpdaterJournal($this->root . '/control'))->current());
        self::assertSame(1, $quiescence->blocked);
        self::assertSame(1, $quiescence->resumed);
    }
}
