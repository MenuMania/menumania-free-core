<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Tests\Updater;

use DateTimeImmutable;
use MenuMania\FreeCore\Contract\Clock;
use MenuMania\FreeCore\Updater\Contract\DataSchemaVersionProvider;
use MenuMania\FreeCore\Updater\Contract\MaintenanceGate;
use MenuMania\FreeCore\Updater\Contract\ManifestSignatureVerifier;
use MenuMania\FreeCore\Updater\Contract\Migration;
use MenuMania\FreeCore\Updater\Contract\MigrationBackupProvider;
use MenuMania\FreeCore\Updater\Contract\PackageArchiveReader;
use MenuMania\FreeCore\Updater\Contract\PackageArchiveSnapshot;
use MenuMania\FreeCore\Updater\Contract\ReleaseHealthChecker;
use MenuMania\FreeCore\Updater\Contract\ReleaseManager;
use MenuMania\FreeCore\Updater\Contract\UpdaterLock;
use MenuMania\FreeCore\Updater\Infrastructure\Filesystem\FileUpdaterJournal;
use MenuMania\FreeCore\Updater\MigrationBackupReference;
use MenuMania\FreeCore\Updater\MigrationStep;
use MenuMania\FreeCore\Updater\PackageArchiveEntry;
use MenuMania\FreeCore\Updater\PackageArchiveValidator;
use MenuMania\FreeCore\Updater\SignedPackageManifestVerifier;
use MenuMania\FreeCore\Updater\UpdaterCoordinator;
use MenuMania\FreeCore\Updater\UpdaterException;
use MenuMania\FreeCore\Updater\UpdaterJournalEntry;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class UpdaterCoordinatorTest extends TestCase
{
    private string $root;
    private FakeReleaseManagerForUpdater $releases;
    private FakeDataSchemaVersionsForUpdater $versions;
    private FakeBackupProviderForUpdater $backups;
    private FakeMaintenanceGateForUpdater $gate;
    private FakeUpdaterLockForUpdater $lock;
    private FakeHealthCheckerForUpdater $health;
    private FileUpdaterJournal $journal;
    private FakeClockForUpdater $clock;
    private FakePackageArchiveReaderForUpdater $reader;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/menumania-updater-coordinator-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
        $this->releases = new FakeReleaseManagerForUpdater();
        $this->releases->addRelease('1.0.0');
        $this->releases->activate('/releases/1.0.0');
        $this->versions = new FakeDataSchemaVersionsForUpdater(['menu' => 1]);
        $this->backups = new FakeBackupProviderForUpdater($this->versions);
        $this->gate = new FakeMaintenanceGateForUpdater();
        $this->lock = new FakeUpdaterLockForUpdater();
        $this->health = new FakeHealthCheckerForUpdater();
        $this->journal = new FileUpdaterJournal($this->root);
        $this->clock = new FakeClockForUpdater();
        $this->reader = new FakePackageArchiveReaderForUpdater();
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

    private function coordinator(): UpdaterCoordinator
    {
        return new UpdaterCoordinator(
            new SignedPackageManifestVerifier(new FakeSignatureVerifierForUpdater()),
            $this->reader,
            new PackageArchiveValidator(),
            $this->releases,
            $this->lock,
            $this->gate,
            $this->journal,
            $this->backups,
            $this->versions,
            $this->health,
            $this->clock,
            ['app/']
        );
    }

    private function manifestJson(bool $withMigration = false): string
    {
        $manifest = [
            'schema_version' => $withMigration ? 2 : 1,
            'package_id' => 'release-2',
            'source_version' => '1.0.0',
            'target_version' => '2.0.0',
            'min_php_version' => '8.0',
            'files' => [
                ['path' => 'app/bootstrap.php', 'size' => 12, 'sha256' => hash('sha256', 'hello world!')],
            ],
        ];
        if ($withMigration) {
            $manifest['data_schema'] = [
                'source_versions' => ['menu' => 1],
                'target_versions' => ['menu' => 2],
                'steps' => [[
                    'id' => 'menu-1-2',
                    'resource' => 'menu',
                    'from_version' => 1,
                    'to_version' => 2,
                    'required_free_bytes' => 1024,
                ]],
            ];
        }

        return json_encode($manifest, JSON_THROW_ON_ERROR);
    }

    public function testCompletesSignedApplicationOnlyUpdate(): void
    {
        $result = $this->coordinator()->update('/local/package.zip', $this->manifestJson(), 'valid', []);

        self::assertSame('/releases/2.0.0', $result);
        self::assertSame('/releases/2.0.0', $this->releases->activeRelease());
        self::assertFalse($this->gate->isActive());
        self::assertFalse($this->lock->isHeld());
        self::assertNull($this->journal->current());
        self::assertSame(0, $this->backups->createCount);
        self::assertTrue($this->reader->snapshot->closed);
    }

    public function testCleansPromotedReleaseWhenPostPromotionVerificationFails(): void
    {
        $this->releases->failFindReleaseAfterPromotion = true;

        try {
            $this->coordinator()->update('/local/package.zip', $this->manifestJson(), 'valid', []);
            self::fail('A failed promoted-release verification must abort the update.');
        } catch (UpdaterException $exception) {
            self::assertSame('Simulated promoted release lookup failure.', $exception->getMessage());
        }

        self::assertNull($this->releases->findRelease('2.0.0'));
        self::assertSame('/releases/1.0.0', $this->releases->activeRelease());
        self::assertFalse($this->gate->isActive());
        self::assertNull($this->journal->current());
    }

    public function testRecoveryDiscardsInactiveReleasePromotedBeforeInterruption(): void
    {
        $this->releases->addRelease('2.0.0');
        $started = $this->clock->now();
        $this->journal->begin(new UpdaterJournalEntry(
            'update-recovery',
            '1.0.0',
            '2.0.0',
            UpdaterJournalEntry::PHASE_CREATED,
            $started,
            $started
        ));

        self::assertTrue($this->coordinator()->recover());
        self::assertNull($this->releases->findRelease('2.0.0'));
        self::assertSame('/releases/1.0.0', $this->releases->activeRelease());
        self::assertNull($this->journal->current());
    }

    public function testRecoveryCleanupFailureKeepsJournalAndMaintenanceActive(): void
    {
        $this->releases->addRelease('2.0.0');
        $this->releases->failDiscardInactiveRelease = true;
        $started = $this->clock->now();
        $this->journal->begin(new UpdaterJournalEntry(
            'update-recovery',
            '1.0.0',
            '2.0.0',
            UpdaterJournalEntry::PHASE_CREATED,
            $started,
            $started
        ));

        try {
            $this->coordinator()->recover();
            self::fail('A failed abandoned-release cleanup must not clear the journal.');
        } catch (UpdaterException $exception) {
            self::assertStringContainsString('cleanup failed', strtolower($exception->getMessage()));
        }

        self::assertTrue($this->gate->isActive());
        self::assertNotNull($this->journal->current());
        self::assertSame('/releases/2.0.0', $this->releases->findRelease('2.0.0'));

        $this->releases->failDiscardInactiveRelease = false;
        self::assertTrue($this->coordinator()->recover());
        self::assertFalse($this->gate->isActive());
        self::assertNull($this->releases->findRelease('2.0.0'));
        self::assertNull($this->journal->current());
    }

    public function testCompletesDataMigrationOnlyAfterBackupAndVerification(): void
    {
        $migration = new FakeMigrationForUpdater(
            new MigrationStep('menu-1-2', 'menu', 1, 2, 1024),
            $this->versions
        );
        $migration->gate = $this->gate;

        $result = $this->coordinator()->update(
            '/local/package.zip',
            $this->manifestJson(true),
            'valid',
            [$migration]
        );

        self::assertSame('/releases/2.0.0', $result);
        self::assertSame(['menu' => 2], $this->versions->versions);
        self::assertSame(1, $this->backups->createCount);
        self::assertSame(2, $migration->preflightCount);
        self::assertSame([false, true], $migration->preflightGateStates);
        self::assertSame(1, $migration->applyCount);
        self::assertSame(1, $migration->verifyCount);
        self::assertFalse($this->gate->isActive());
        self::assertNull($this->journal->current());
    }


    public function testMigrationPreflightIsRepeatedAfterWritesAreQuiesced(): void
    {
        $migration = new FakeMigrationForUpdater(
            new MigrationStep('menu-1-2', 'menu', 1, 2, 1024),
            $this->versions,
            false,
            2
        );
        $migration->gate = $this->gate;

        try {
            $this->coordinator()->update(
                '/local/package.zip',
                $this->manifestJson(true),
                'valid',
                [$migration]
            );
            self::fail('A failed quiescent preflight must stop before backup and mutation.');
        } catch (UpdaterException $exception) {
            self::assertStringContainsString('preflight', strtolower($exception->getMessage()));
        }

        self::assertSame(2, $migration->preflightCount);
        self::assertSame([false, true], $migration->preflightGateStates);
        self::assertSame(0, $this->backups->createCount);
        self::assertSame(0, $migration->applyCount);
        self::assertSame(['menu' => 1], $this->versions->versions);
        self::assertSame('/releases/1.0.0', $this->releases->activeRelease());
        self::assertFalse($this->gate->isActive());
        self::assertNull($this->journal->current());
    }

    public function testMigrationFailureRestoresDataAndPreviousRelease(): void
    {
        $migration = new FakeMigrationForUpdater(
            new MigrationStep('menu-1-2', 'menu', 1, 2, 1024),
            $this->versions,
            true
        );

        try {
            $this->coordinator()->update(
                '/local/package.zip',
                $this->manifestJson(true),
                'valid',
                [$migration]
            );
            self::fail('The migration failure must be propagated after rollback.');
        } catch (RuntimeException $exception) {
            self::assertSame('simulated migration failure', $exception->getMessage());
        }

        self::assertSame(['menu' => 1], $this->versions->versions);
        self::assertSame('/releases/1.0.0', $this->releases->activeRelease());
        self::assertNull($this->releases->findRelease('2.0.0'));
        self::assertFalse($this->gate->isActive());
        self::assertNull($this->journal->current());
    }


    public function testIncompleteBackupStopsBeforeMigrationMutation(): void
    {
        $this->backups->failVerify = true;
        $migration = new FakeMigrationForUpdater(
            new MigrationStep('menu-1-2', 'menu', 1, 2, 1024),
            $this->versions
        );

        try {
            $this->coordinator()->update(
                '/local/package.zip',
                $this->manifestJson(true),
                'valid',
                [$migration]
            );
            self::fail('An unverifiable backup must stop the update.');
        } catch (UpdaterException $exception) {
            self::assertStringContainsString('backup', strtolower($exception->getMessage()));
        }

        self::assertSame(['menu' => 1], $this->versions->versions);
        self::assertSame(0, $migration->applyCount);
        self::assertSame('/releases/1.0.0', $this->releases->activeRelease());
        self::assertNull($this->releases->findRelease('2.0.0'));
        self::assertFalse($this->gate->isActive());
        self::assertNull($this->journal->current());
    }

    public function testPointerSwitchFailureAfterSwitchRestoresPreviousRelease(): void
    {
        $this->releases->failActivationPath = '/releases/2.0.0';

        try {
            $this->coordinator()->update('/local/package.zip', $this->manifestJson(), 'valid', []);
            self::fail('A failed pointer switch must trigger rollback.');
        } catch (UpdaterException $exception) {
            self::assertStringContainsString('pointer switch', strtolower($exception->getMessage()));
        }

        self::assertSame('/releases/1.0.0', $this->releases->activeRelease());
        self::assertNull($this->releases->findRelease('2.0.0'));
        self::assertFalse($this->gate->isActive());
        self::assertNull($this->journal->current());
    }

    public function testPostActivationHealthFailureRestoresPreviousRelease(): void
    {
        $this->health->failVersion = '2.0.0';

        try {
            $this->coordinator()->update('/local/package.zip', $this->manifestJson(), 'valid', []);
            self::fail('A failed post-activation health check must trigger rollback.');
        } catch (UpdaterException $exception) {
            self::assertStringContainsString('health', strtolower($exception->getMessage()));
        }

        self::assertSame('/releases/1.0.0', $this->releases->activeRelease());
        self::assertNull($this->releases->findRelease('2.0.0'));
        self::assertFalse($this->gate->isActive());
        self::assertNull($this->journal->current());
    }

    public function testRecoversInterruptedMigrationFromJournal(): void
    {
        $backup = new MigrationBackupReference('backup-menu', 'menu', 1, hash('sha256', 'menu-backup'));
        $started = $this->clock->now();
        $this->journal->begin(new UpdaterJournalEntry(
            'update-recovery',
            '1.0.0',
            '2.0.0',
            UpdaterJournalEntry::PHASE_CREATED,
            $started,
            $started
        ));
        $this->journal->update(new UpdaterJournalEntry(
            'update-recovery',
            '1.0.0',
            '2.0.0',
            UpdaterJournalEntry::PHASE_PREFLIGHTED,
            $started,
            $started
        ));
        $this->journal->update(new UpdaterJournalEntry(
            'update-recovery',
            '1.0.0',
            '2.0.0',
            UpdaterJournalEntry::PHASE_BACKED_UP,
            $started,
            $started,
            null,
            [$backup]
        ));
        $this->journal->update(new UpdaterJournalEntry(
            'update-recovery',
            '1.0.0',
            '2.0.0',
            UpdaterJournalEntry::PHASE_MIGRATING,
            $started,
            $started,
            'menu-1-2',
            [$backup]
        ));
        $this->gate->enter('update-recovery');
        $this->releases->addRelease('2.0.0');
        $this->releases->activate('/releases/2.0.0');
        $this->versions->versions = ['menu' => 2];

        self::assertTrue($this->coordinator()->recover());
        self::assertSame(['menu' => 1], $this->versions->versions);
        self::assertSame('/releases/1.0.0', $this->releases->activeRelease());
        self::assertNull($this->releases->findRelease('2.0.0'));
        self::assertFalse($this->gate->isActive());
        self::assertNull($this->journal->current());
    }

    public function testRecoveryFailureKeepsMaintenanceAndJournal(): void
    {
        $backup = new MigrationBackupReference('backup-menu', 'menu', 1, hash('sha256', 'menu-backup'));
        $started = $this->clock->now();
        $this->journal->begin(new UpdaterJournalEntry(
            'update-recovery',
            '1.0.0',
            '2.0.0',
            UpdaterJournalEntry::PHASE_CREATED,
            $started,
            $started
        ));
        $this->journal->update(new UpdaterJournalEntry(
            'update-recovery',
            '1.0.0',
            '2.0.0',
            UpdaterJournalEntry::PHASE_PREFLIGHTED,
            $started,
            $started
        ));
        $this->journal->update(new UpdaterJournalEntry(
            'update-recovery',
            '1.0.0',
            '2.0.0',
            UpdaterJournalEntry::PHASE_BACKED_UP,
            $started,
            $started,
            null,
            [$backup]
        ));
        $this->journal->update(new UpdaterJournalEntry(
            'update-recovery',
            '1.0.0',
            '2.0.0',
            UpdaterJournalEntry::PHASE_MIGRATING,
            $started,
            $started,
            'menu-1-2',
            [$backup]
        ));
        $this->gate->enter('update-recovery');
        $this->releases->addRelease('2.0.0');
        $this->releases->activate('/releases/2.0.0');
        $this->versions->versions = ['menu' => 2];
        $this->backups->failRestore = true;

        try {
            $this->coordinator()->recover();
            self::fail('Recovery failure must be surfaced.');
        } catch (UpdaterException $exception) {
            self::assertStringContainsString('recovery failed', strtolower($exception->getMessage()));
        }

        self::assertTrue($this->gate->isActive());
        self::assertSame(UpdaterJournalEntry::PHASE_RECOVERY_FAILED, $this->journal->current()->phase());
        self::assertSame('/releases/2.0.0', $this->releases->activeRelease());

        $this->backups->failRestore = false;
        self::assertTrue($this->coordinator()->recover());
        self::assertFalse($this->gate->isActive());
        self::assertNull($this->releases->findRelease('2.0.0'));
        self::assertNull($this->journal->current());
    }
}

final class FakeClockForUpdater implements Clock
{
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-20T03:00:00+00:00');
    }
}

final class FakeSignatureVerifierForUpdater implements ManifestSignatureVerifier
{
    public function verify(string $message, string $signature): bool
    {
        return $signature === 'valid' && $message !== '';
    }
}

final class FakePackageArchiveReaderForUpdater implements PackageArchiveReader
{
    public FakePackageArchiveSnapshotForUpdater $snapshot;

    public function __construct()
    {
        $this->snapshot = new FakePackageArchiveSnapshotForUpdater();
    }

    public function open(string $localPackagePath): PackageArchiveSnapshot
    {
        if ($localPackagePath !== '/local/package.zip') {
            throw new UpdaterException('Unexpected local package path.');
        }
        $this->snapshot->closed = false;
        return $this->snapshot;
    }
}

final class FakePackageArchiveSnapshotForUpdater implements PackageArchiveSnapshot
{
    public bool $closed = false;

    public function entries(): iterable
    {
        return [new PackageArchiveEntry(
            'app/bootstrap.php',
            'file',
            12,
            hash('sha256', 'hello world!')
        )];
    }

    public function extractValidated(string $stagingDirectory, \MenuMania\FreeCore\Updater\PackageManifest $manifest, array $allowedPathPrefixes): void
    {
        if ($manifest->files() === [] || $allowedPathPrefixes !== ['app/'] || $stagingDirectory === '') {
            throw new UpdaterException('Unexpected extraction parameters.');
        }
    }

    public function close(): void
    {
        $this->closed = true;
    }
}

final class FakeReleaseManagerForUpdater implements ReleaseManager
{
    /** @var array<string, string> */
    public array $releases = [];
    public ?string $active = null;
    public ?string $failActivationPath = null;
    public bool $failFindReleaseAfterPromotion = false;
    public bool $failDiscardInactiveRelease = false;

    public function addRelease(string $version): void
    {
        $this->releases[$version] = '/releases/' . $version;
    }

    public function createStagingDirectory(string $releaseId): string
    {
        return '/staging/' . $releaseId . '-' . bin2hex(random_bytes(4));
    }

    public function discardStagingDirectory(string $stagingDirectory): void
    {
    }

    public function promoteStagingDirectory(string $stagingDirectory, string $releaseId): string
    {
        if (!isset($this->releases[$releaseId])) {
            $this->addRelease($releaseId);
        } else {
            throw new UpdaterException('Release already exists.');
        }
        return $this->releases[$releaseId];
    }

    public function findRelease(string $releaseId): ?string
    {
        if ($this->failFindReleaseAfterPromotion && isset($this->releases[$releaseId])) {
            $this->failFindReleaseAfterPromotion = false;
            throw new UpdaterException('Simulated promoted release lookup failure.');
        }
        return $this->releases[$releaseId] ?? null;
    }

    public function discardInactiveRelease(string $releaseId): void
    {
        if ($this->failDiscardInactiveRelease) {
            throw new UpdaterException('Simulated inactive release cleanup failure.');
        }
        if (($this->releases[$releaseId] ?? null) === $this->active) {
            throw new UpdaterException('The active release cannot be discarded.');
        }
        unset($this->releases[$releaseId]);
    }

    public function activeRelease(): ?string
    {
        return $this->active;
    }

    public function activate(string $releasePath): void
    {
        if (!in_array($releasePath, $this->releases, true)) {
            throw new UpdaterException('Unknown release path.');
        }
        $this->active = $releasePath;
        if ($this->failActivationPath === $releasePath) {
            $this->failActivationPath = null;
            throw new UpdaterException('Simulated pointer switch failure after activation.');
        }
    }
}

final class FakeUpdaterLockForUpdater implements UpdaterLock
{
    private bool $held = false;

    public function acquire(): void
    {
        if ($this->held) {
            throw new UpdaterException('Lock already held.');
        }
        $this->held = true;
    }

    public function release(): void
    {
        $this->held = false;
    }

    public function isHeld(): bool
    {
        return $this->held;
    }
}

final class FakeMaintenanceGateForUpdater implements MaintenanceGate
{
    private ?string $operationId = null;

    public function enter(string $operationId): void
    {
        if ($this->operationId !== null && $this->operationId !== $operationId) {
            throw new UpdaterException('Maintenance owned by another operation.');
        }
        $this->operationId = $operationId;
    }

    public function leave(string $operationId): void
    {
        if ($this->operationId !== $operationId) {
            throw new UpdaterException('Maintenance operation mismatch.');
        }
        $this->operationId = null;
    }

    public function isActive(): bool
    {
        return $this->operationId !== null;
    }
}

final class FakeDataSchemaVersionsForUpdater implements DataSchemaVersionProvider
{
    /** @var array<string, int> */
    public array $versions;

    public function __construct(array $versions)
    {
        $this->versions = $versions;
    }

    public function currentVersions(): array
    {
        return $this->versions;
    }

    public function verifyVersions(array $expectedVersions): void
    {
        $actual = $this->versions;
        ksort($actual, SORT_STRING);
        ksort($expectedVersions, SORT_STRING);
        if ($actual !== $expectedVersions) {
            throw new UpdaterException('Data schema versions do not match.');
        }
    }
}

final class FakeBackupProviderForUpdater implements MigrationBackupProvider
{
    public int $createCount = 0;
    public bool $failRestore = false;
    public bool $failVerify = false;
    private FakeDataSchemaVersionsForUpdater $versions;

    public function __construct(FakeDataSchemaVersionsForUpdater $versions)
    {
        $this->versions = $versions;
    }

    public function create(string $resource, int $schemaVersion): MigrationBackupReference
    {
        $this->createCount++;
        return new MigrationBackupReference(
            'backup-' . $resource,
            $resource,
            $schemaVersion,
            hash('sha256', $resource . '-' . $schemaVersion)
        );
    }

    public function verify(MigrationBackupReference $backup): void
    {
        if ($this->failVerify) {
            throw new UpdaterException('Simulated backup verification failure.');
        }
    }

    public function restore(MigrationBackupReference $backup): void
    {
        if ($this->failRestore) {
            throw new UpdaterException('Simulated backup restore failure.');
        }
        $this->versions->versions[$backup->resource()] = $backup->schemaVersion();
    }

    public function verifyRestored(MigrationBackupReference $backup): void
    {
        if (($this->versions->versions[$backup->resource()] ?? null) !== $backup->schemaVersion()) {
            throw new UpdaterException('Restored resource version mismatch.');
        }
    }
}

final class FakeHealthCheckerForUpdater implements ReleaseHealthChecker
{
    public ?string $failVersion = null;

    public function verify(string $releasePath, string $expectedVersion): void
    {
        if ($this->failVersion === $expectedVersion) {
            throw new UpdaterException('Simulated release health check failure.');
        }
        if (basename($releasePath) !== $expectedVersion) {
            throw new UpdaterException('Release version mismatch.');
        }
    }
}

final class FakeMigrationForUpdater implements Migration
{
    private MigrationStep $migrationStep;
    private FakeDataSchemaVersionsForUpdater $versions;
    private bool $failAfterApply;
    private ?int $failPreflightAt;
    public int $preflightCount = 0;
    /** @var bool[] */
    public array $preflightGateStates = [];
    public ?FakeMaintenanceGateForUpdater $gate = null;
    public int $applyCount = 0;
    public int $verifyCount = 0;

    public function __construct(
        MigrationStep $migrationStep,
        FakeDataSchemaVersionsForUpdater $versions,
        bool $failAfterApply = false,
        ?int $failPreflightAt = null
    ) {
        $this->migrationStep = $migrationStep;
        $this->versions = $versions;
        $this->failAfterApply = $failAfterApply;
        $this->failPreflightAt = $failPreflightAt;
    }

    public function step(): MigrationStep
    {
        return $this->migrationStep;
    }

    public function preflight(): void
    {
        $this->preflightCount++;
        if ($this->gate !== null) {
            $this->preflightGateStates[] = $this->gate->isActive();
        }
        if ($this->failPreflightAt === $this->preflightCount) {
            throw new UpdaterException('Simulated migration preflight failure.');
        }
    }

    public function apply(): void
    {
        $this->applyCount++;
        $this->versions->versions[$this->migrationStep->resource()] = $this->migrationStep->toVersion();
        if ($this->failAfterApply) {
            throw new RuntimeException('simulated migration failure');
        }
    }

    public function verify(): void
    {
        $this->verifyCount++;
        if (($this->versions->versions[$this->migrationStep->resource()] ?? null) !== $this->migrationStep->toVersion()) {
            throw new UpdaterException('Migration target verification failed.');
        }
    }
}
