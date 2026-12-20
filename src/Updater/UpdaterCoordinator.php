<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Updater;

use MenuMania\FreeCore\Contract\Clock;
use MenuMania\FreeCore\Updater\Contract\DataSchemaVersionProvider;
use MenuMania\FreeCore\Updater\Contract\MaintenanceGate;
use MenuMania\FreeCore\Updater\Contract\Migration;
use MenuMania\FreeCore\Updater\Contract\MigrationBackupProvider;
use MenuMania\FreeCore\Updater\Contract\PackageArchiveReader;
use MenuMania\FreeCore\Updater\Contract\ReleaseHealthChecker;
use MenuMania\FreeCore\Updater\Contract\ReleaseManager;
use MenuMania\FreeCore\Updater\Contract\UpdaterJournal;
use MenuMania\FreeCore\Updater\Contract\UpdaterLock;
use Throwable;

/**
 * Coordinates a signed local-package update and fail-closed recovery.
 *
 * All persistent host behavior remains behind injected adapters. The host
 * request layer must enforce MaintenanceGate::isActive() for all writes.
 */
final class UpdaterCoordinator
{
    private SignedPackageManifestVerifier $manifestVerifier;
    private PackageArchiveReader $archiveReader;
    private PackageArchiveValidator $archiveValidator;
    private ReleaseManager $releaseManager;
    private UpdaterLock $lock;
    private MaintenanceGate $maintenanceGate;
    private UpdaterJournal $journal;
    private MigrationBackupProvider $backupProvider;
    private DataSchemaVersionProvider $dataSchemaVersions;
    private ReleaseHealthChecker $healthChecker;
    private Clock $clock;
    /** @var string[] */
    private array $allowedPathPrefixes;

    /**
     * @param string[] $allowedPathPrefixes Fixed host-controlled release paths.
     */
    public function __construct(
        SignedPackageManifestVerifier $manifestVerifier,
        PackageArchiveReader $archiveReader,
        PackageArchiveValidator $archiveValidator,
        ReleaseManager $releaseManager,
        UpdaterLock $lock,
        MaintenanceGate $maintenanceGate,
        UpdaterJournal $journal,
        MigrationBackupProvider $backupProvider,
        DataSchemaVersionProvider $dataSchemaVersions,
        ReleaseHealthChecker $healthChecker,
        Clock $clock,
        array $allowedPathPrefixes
    ) {
        $this->manifestVerifier = $manifestVerifier;
        $this->archiveReader = $archiveReader;
        $this->archiveValidator = $archiveValidator;
        $this->releaseManager = $releaseManager;
        $this->lock = $lock;
        $this->maintenanceGate = $maintenanceGate;
        $this->journal = $journal;
        $this->backupProvider = $backupProvider;
        $this->dataSchemaVersions = $dataSchemaVersions;
        $this->healthChecker = $healthChecker;
        $this->clock = $clock;
        $this->allowedPathPrefixes = $allowedPathPrefixes;
    }

    /**
     * @param Migration[] $migrations Implementations selected for this signed manifest.
     * @return string Canonical path of the newly active release.
     */
    public function update(
        string $localPackagePath,
        string $manifestJson,
        string $signature,
        array $migrations
    ): string {
        $this->lock->acquire();
        $stagingDirectory = null;
        $operationId = null;

        try {
            if ($this->journal->current() !== null) {
                throw new UpdaterException('An earlier updater journal requires recovery before a new update.');
            }
            if ($this->maintenanceGate->isActive()) {
                throw new UpdaterException('Maintenance is already active without a new updater operation; recover first.');
            }

            $manifest = $this->manifestVerifier->verify($manifestJson, $signature);
            if (version_compare(PHP_VERSION, $manifest->minimumPhpVersion(), '<')) {
                throw new UpdaterException('The current PHP runtime does not satisfy the signed package requirement.');
            }

            $previousRelease = $this->releaseManager->activeRelease();
            if ($previousRelease === null || basename($previousRelease) !== $manifest->sourceVersion()) {
                throw new UpdaterException('The active release does not match the signed package source version.');
            }
            $this->healthChecker->verify($previousRelease, $manifest->sourceVersion());
            if ($this->releaseManager->findRelease($manifest->targetVersion()) !== null) {
                throw new UpdaterException('The target versioned release already exists and will not be overwritten.');
            }

            $plan = $manifest->migrationPlan();
            $migrationMap = $this->validateMigrations($plan, $migrations);
            if ($plan !== null) {
                $this->assertVersionsMatch(
                    $this->dataSchemaVersions->currentVersions(),
                    $plan->sourceVersions(),
                    'The current data schema does not match the signed migration source versions.'
                );
            }

            $snapshot = $this->archiveReader->open($localPackagePath);
            try {
                $this->archiveValidator->validate(
                    $manifest,
                    $snapshot->entries(),
                    $this->allowedPathPrefixes
                );
                $stagingDirectory = $this->releaseManager->createStagingDirectory($manifest->targetVersion());
                $snapshot->extractValidated(
                    $stagingDirectory,
                    $manifest,
                    $this->allowedPathPrefixes
                );
            } finally {
                $snapshot->close();
            }

            // Persist recovery intent before promotion. A process may stop at
            // any instruction boundary, including immediately after rename.
            $operationId = 'update-' . bin2hex(random_bytes(16));
            $now = $this->clock->now();
            $this->journal->begin(new UpdaterJournalEntry(
                $operationId,
                $manifest->sourceVersion(),
                $manifest->targetVersion(),
                UpdaterJournalEntry::PHASE_CREATED,
                $now,
                $now
            ));

            $releasePath = $this->releaseManager->promoteStagingDirectory(
                $stagingDirectory,
                $manifest->targetVersion()
            );
            $stagingDirectory = null;
            if ($this->releaseManager->findRelease($manifest->targetVersion()) !== $releasePath) {
                throw new UpdaterException('The promoted release cannot be found at its signed target version.');
            }
            $this->writePhase(UpdaterJournalEntry::PHASE_PREFLIGHTED);

            $this->maintenanceGate->enter($operationId);
            if ($plan !== null) {
                // Initial preflight ran before staging; repeat under the write
                // barrier so no intervening merchant write can stale its result.
                $this->assertVersionsMatch(
                    $this->dataSchemaVersions->currentVersions(),
                    $plan->sourceVersions(),
                    'The current data schema changed before maintenance became quiescent.'
                );
                foreach ($plan->steps() as $step) {
                    $migrationMap[$step->id()]->preflight();
                }
            }
            $backupReferences = $this->createAndVerifyBackups($plan);
            $this->writePhase(UpdaterJournalEntry::PHASE_BACKED_UP, null, $backupReferences);

            if ($plan !== null) {
                foreach ($plan->steps() as $step) {
                    $this->writePhase(
                        UpdaterJournalEntry::PHASE_MIGRATING,
                        $step->id(),
                        $backupReferences
                    );
                    $migration = $migrationMap[$step->id()] ?? null;
                    if (!$migration instanceof Migration) {
                        throw new UpdaterException('A signed migration step has no resolved implementation.');
                    }
                    $migration->apply();
                    $migration->verify();
                }
                $this->dataSchemaVersions->verifyVersions($plan->targetVersions());
            }
            $this->writePhase(UpdaterJournalEntry::PHASE_MIGRATED, null, $backupReferences);

            $this->releaseManager->activate($releasePath);
            if ($this->releaseManager->activeRelease() !== $releasePath) {
                throw new UpdaterException('The active release pointer does not reference the promoted release.');
            }
            $this->writePhase(UpdaterJournalEntry::PHASE_ACTIVATED, null, $backupReferences);

            $this->healthChecker->verify($releasePath, $manifest->targetVersion());
            $this->writePhase(UpdaterJournalEntry::PHASE_VERIFIED, null, $backupReferences);
            $this->writePhase(UpdaterJournalEntry::PHASE_COMPLETED, null, $backupReferences);

            $this->maintenanceGate->leave($operationId);
            $this->journal->clear($operationId);

            return $releasePath;
        } catch (Throwable $failure) {
            if ($stagingDirectory !== null) {
                try {
                    $this->releaseManager->discardStagingDirectory($stagingDirectory);
                } catch (Throwable $cleanupFailure) {
                    throw new UpdaterException(
                        'The update failed and its private staging directory could not be safely discarded.',
                        0,
                        $cleanupFailure
                    );
                }
            }

            if ($operationId !== null) {
                try {
                    $current = $this->journal->current();
                    if ($current !== null && !$current->isTerminal()) {
                        if (in_array($current->phase(), [
                            UpdaterJournalEntry::PHASE_CREATED,
                            UpdaterJournalEntry::PHASE_PREFLIGHTED,
                            UpdaterJournalEntry::PHASE_BACKED_UP,
                        ], true)) {
                            $this->discardInactiveTargetRelease($current);
                            $this->writePhase(UpdaterJournalEntry::PHASE_ABORTED);
                            $this->leaveGateIfOwned($operationId);
                            $this->journal->clear($operationId);
                        } else {
                            $this->rollback($current);
                        }
                    }
                } catch (Throwable $recoveryFailure) {
                    $this->markRecoveryFailed($operationId);
                    throw new UpdaterException(
                        'The update failed and automatic recovery could not be verified; maintenance remains active.',
                        0,
                        $recoveryFailure
                    );
                }
            }

            throw $failure;
        } finally {
            $this->lock->release();
        }
    }

    /**
     * Recover an interrupted operation from its durable journal.
     *
     * @return bool True when an interrupted operation was recovered or finalized.
     */
    public function recover(): bool
    {
        $this->lock->acquire();
        try {
            $entry = $this->journal->current();
            if ($entry === null) {
                if ($this->maintenanceGate->isActive()) {
                    throw new UpdaterException('A maintenance marker exists without a journal; manual recovery is required.');
                }
                return false;
            }

            if ($entry->isTerminal()) {
                $this->leaveGateIfOwned($entry->operationId());
                $this->journal->clear($entry->operationId());
                return true;
            }

            if (in_array($entry->phase(), [
                UpdaterJournalEntry::PHASE_CREATED,
                UpdaterJournalEntry::PHASE_PREFLIGHTED,
                UpdaterJournalEntry::PHASE_BACKED_UP,
            ], true)) {
                try {
                    $this->discardInactiveTargetRelease($entry);
                    $this->writePhase(UpdaterJournalEntry::PHASE_ABORTED);
                    $this->leaveGateIfOwned($entry->operationId());
                    $this->journal->clear($entry->operationId());
                    return true;
                } catch (Throwable $recoveryFailure) {
                    $this->markRecoveryFailed($entry->operationId());
                    throw new UpdaterException(
                        'Interrupted update cleanup failed; maintenance remains active.',
                        0,
                        $recoveryFailure
                    );
                }
            }

            try {
                $this->rollback($entry);
                return true;
            } catch (Throwable $recoveryFailure) {
                $this->markRecoveryFailed($entry->operationId());
                throw new UpdaterException(
                    'Interrupted update recovery failed; maintenance remains active.',
                    0,
                    $recoveryFailure
                );
            }
        } finally {
            $this->lock->release();
        }
    }

    /**
     * @param Migration[] $migrations
     * @return array<string, Migration>
     */
    private function validateMigrations(?MigrationPlan $plan, array $migrations): array
    {
        if ($plan === null) {
            if ($migrations !== []) {
                throw new UpdaterException('A schema v1 package cannot execute data migrations.');
            }
            return [];
        }

        $expected = [];
        foreach ($plan->steps() as $step) {
            $expected[$step->id()] = $step;
        }

        $resolved = [];
        foreach ($migrations as $migration) {
            if (!$migration instanceof Migration) {
                throw new UpdaterException('The host migration registry contains an invalid implementation.');
            }
            $step = $migration->step();
            $id = $step->id();
            if (!isset($expected[$id]) || isset($resolved[$id])) {
                throw new UpdaterException('The host migration registry contains an undeclared or duplicate step.');
            }
            $declared = $expected[$id];
            if (
                $step->resource() !== $declared->resource()
                || $step->fromVersion() !== $declared->fromVersion()
                || $step->toVersion() !== $declared->toVersion()
                || $step->requiredFreeBytes() !== $declared->requiredFreeBytes()
            ) {
                throw new UpdaterException('A host migration implementation does not match its signed declaration.');
            }
            $resolved[$id] = $migration;
        }

        if (count($resolved) !== count($expected)) {
            throw new UpdaterException('A signed migration step has no host implementation.');
        }

        foreach ($plan->steps() as $step) {
            $resolved[$step->id()]->preflight();
        }

        return $resolved;
    }

    /**
     * @return MigrationBackupReference[]
     */
    private function createAndVerifyBackups(?MigrationPlan $plan): array
    {
        if ($plan === null || $plan->steps() === []) {
            return [];
        }

        $sourceVersions = $plan->sourceVersions();
        /** @var array<string, true> $resources */
        $resources = [];
        foreach ($plan->steps() as $step) {
            $resources[$step->resource()] = true;
        }
        $references = [];
        foreach ($resources as $resource => $_) {
            if (!isset($sourceVersions[$resource])) {
                throw new UpdaterException('A migration resource has no declared source schema version.');
            }
            $backup = $this->backupProvider->create($resource, $sourceVersions[$resource]);
            if ($backup->resource() !== $resource || $backup->schemaVersion() !== $sourceVersions[$resource]) {
                throw new UpdaterException('The backup provider returned a reference for the wrong resource or schema version.');
            }
            $this->backupProvider->verify($backup);
            $references[] = $backup;
        }

        return $references;
    }

    /**
     * Remove a target release promoted before any migration or activation.
     * The journal's early phases prove that the target must not be active.
     */
    private function discardInactiveTargetRelease(UpdaterJournalEntry $entry): void
    {
        $targetRelease = $this->releaseManager->findRelease($entry->targetVersion());
        if ($targetRelease === null) {
            return;
        }
        if ($this->releaseManager->activeRelease() === $targetRelease) {
            throw new UpdaterException('An early updater journal unexpectedly references the active target release.');
        }

        $this->releaseManager->discardInactiveRelease($targetRelease);
        if ($this->releaseManager->findRelease($entry->targetVersion()) !== null) {
            throw new UpdaterException('The abandoned target release remains after cleanup.');
        }
    }

    private function rollback(UpdaterJournalEntry $entry): void
    {
        $operationId = $entry->operationId();
        $this->maintenanceGate->enter($operationId);
        if ($entry->phase() !== UpdaterJournalEntry::PHASE_RECOVERING) {
            $this->writePhase(UpdaterJournalEntry::PHASE_RECOVERING, $entry->stepId());
        }

        $current = $this->journal->current();
        if ($current === null) {
            throw new UpdaterException('The updater journal disappeared during recovery.');
        }
        $references = $current->backupReferences();
        foreach (array_reverse($references) as $backup) {
            $this->backupProvider->verify($backup);
            $this->backupProvider->restore($backup);
            $this->backupProvider->verifyRestored($backup);
        }

        if ($references !== []) {
            $sourceVersions = [];
            foreach ($references as $backup) {
                $sourceVersions[$backup->resource()] = $backup->schemaVersion();
            }
            $this->dataSchemaVersions->verifyVersions($sourceVersions);
        }

        $previousRelease = $this->releaseManager->findRelease($current->sourceVersion());
        if ($previousRelease === null) {
            throw new UpdaterException('The previous release required for rollback is missing.');
        }
        $this->releaseManager->activate($previousRelease);
        if ($this->releaseManager->activeRelease() !== $previousRelease) {
            throw new UpdaterException('The active release pointer could not be restored to the previous release.');
        }
        $this->healthChecker->verify($previousRelease, $current->sourceVersion());

        $this->writePhase(UpdaterJournalEntry::PHASE_ROLLED_BACK);
        $this->maintenanceGate->leave($operationId);
        $this->journal->clear($operationId);
    }

    private function leaveGateIfOwned(string $operationId): void
    {
        if ($this->maintenanceGate->isActive()) {
            // Idempotent enter proves that the existing marker belongs to this operation.
            $this->maintenanceGate->enter($operationId);
            $this->maintenanceGate->leave($operationId);
        }
    }

    private function markRecoveryFailed(string $operationId): void
    {
        try {
            $current = $this->journal->current();
            if ($current !== null && $current->canTransitionTo(UpdaterJournalEntry::PHASE_RECOVERY_FAILED)) {
                $this->writePhase(UpdaterJournalEntry::PHASE_RECOVERY_FAILED, $current->stepId());
            }
        } catch (Throwable $ignored) {
            // Preserve the original recovery failure; a corrupt journal remains fail-closed.
        }

        try {
            $this->maintenanceGate->enter($operationId);
        } catch (Throwable $ignored) {
            // If another operation owns the marker, it remains active and cannot be cleared here.
        }
    }

    /**
     * @param MigrationBackupReference[]|null $backupReferences
     */
    private function writePhase(
        string $phase,
        ?string $stepId = null,
        ?array $backupReferences = null
    ): void {
        $current = $this->journal->current();
        if ($current === null) {
            throw new UpdaterException('The updater journal is missing during a state transition.');
        }

        $updatedAt = $this->clock->now();
        if ($updatedAt < $current->updatedAt()) {
            $updatedAt = $current->updatedAt();
        }

        $this->journal->update(new UpdaterJournalEntry(
            $current->operationId(),
            $current->sourceVersion(),
            $current->targetVersion(),
            $phase,
            $current->startedAt(),
            $updatedAt,
            $stepId,
            $backupReferences ?? $current->backupReferences()
        ));
    }

    /**
     * @param array<string, int> $actual
     * @param array<string, int> $expected
     */
    private function assertVersionsMatch(array $actual, array $expected, string $message): void
    {
        ksort($actual, SORT_STRING);
        ksort($expected, SORT_STRING);
        if ($actual !== $expected) {
            throw new UpdaterException($message);
        }
    }
}
