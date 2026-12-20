<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Updater;

use DateTimeImmutable;
use DateTimeInterface;
use JsonException;

/**
 * Bounded, secret-free updater progress record suitable for crash recovery.
 */
final class UpdaterJournalEntry
{
    public const PHASE_CREATED = 'created';
    public const PHASE_PREFLIGHTED = 'preflighted';
    public const PHASE_BACKED_UP = 'backed_up';
    public const PHASE_MIGRATING = 'migrating';
    public const PHASE_MIGRATED = 'migrated';
    public const PHASE_ACTIVATED = 'activated';
    public const PHASE_VERIFIED = 'verified';
    public const PHASE_COMPLETED = 'completed';
    public const PHASE_ABORTED = 'aborted';
    public const PHASE_RECOVERING = 'recovering';
    public const PHASE_ROLLED_BACK = 'rolled_back';
    public const PHASE_RECOVERY_FAILED = 'recovery_failed';

    private string $operationId;
    private string $sourceVersion;
    private string $targetVersion;
    private string $phase;
    private DateTimeImmutable $startedAt;
    private DateTimeImmutable $updatedAt;
    private ?string $stepId;
    /** @var MigrationBackupReference[] */
    private array $backupReferences;

    /**
     * @param MigrationBackupReference[] $backupReferences Opaque host backup references only; never paths or URLs.
     */
    public function __construct(
        string $operationId,
        string $sourceVersion,
        string $targetVersion,
        string $phase,
        DateTimeImmutable $startedAt,
        DateTimeImmutable $updatedAt,
        ?string $stepId = null,
        array $backupReferences = []
    ) {
        self::assertIdentifier($operationId, 'operation');
        self::assertVersion($sourceVersion);
        self::assertVersion($targetVersion);
        if (version_compare($targetVersion, $sourceVersion, '<=')) {
            throw new UpdaterException('The journal target version must be newer than its source version.');
        }
        if (!in_array($phase, self::phases(), true)) {
            throw new UpdaterException('The updater journal phase is invalid.');
        }
        if ($updatedAt < $startedAt) {
            throw new UpdaterException('The updater journal timestamp order is invalid.');
        }
        if ($stepId !== null) {
            self::assertIdentifier($stepId, 'migration step');
        }
        if ($phase === self::PHASE_MIGRATING && ($stepId === null || $backupReferences === [])) {
            throw new UpdaterException('A migrating journal entry must identify its current step and verified backups.');
        }
        if (
            count($backupReferences) > 64
            || ($backupReferences !== [] && array_keys($backupReferences) !== range(0, count($backupReferences) - 1))
        ) {
            throw new UpdaterException('The updater journal backup reference list is invalid.');
        }
        $seen = [];
        $seenResources = [];
        foreach ($backupReferences as $reference) {
            if (!($reference instanceof MigrationBackupReference)) {
                throw new UpdaterException('An updater journal backup reference is invalid.');
            }
            if (isset($seen[$reference->id()])) {
                throw new UpdaterException('The updater journal contains a duplicate backup reference.');
            }
            if (isset($seenResources[$reference->resource()])) {
                throw new UpdaterException('The updater journal contains more than one backup for a resource.');
            }
            $seen[$reference->id()] = true;
            $seenResources[$reference->resource()] = true;
        }

        $this->operationId = $operationId;
        $this->sourceVersion = $sourceVersion;
        $this->targetVersion = $targetVersion;
        $this->phase = $phase;
        $this->startedAt = $startedAt;
        $this->updatedAt = $updatedAt;
        $this->stepId = $stepId;
        $this->backupReferences = $backupReferences;
    }

    public function operationId(): string
    {
        return $this->operationId;
    }

    public function sourceVersion(): string
    {
        return $this->sourceVersion;
    }

    public function targetVersion(): string
    {
        return $this->targetVersion;
    }

    public function phase(): string
    {
        return $this->phase;
    }

    public function startedAt(): DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function updatedAt(): DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function stepId(): ?string
    {
        return $this->stepId;
    }

    /** @return MigrationBackupReference[] */
    public function backupReferences(): array
    {
        return $this->backupReferences;
    }

    public function isTerminal(): bool
    {
        return in_array($this->phase, [
            self::PHASE_COMPLETED,
            self::PHASE_ABORTED,
            self::PHASE_ROLLED_BACK,
        ], true);
    }

    public function canTransitionTo(string $nextPhase): bool
    {
        $transitions = [
            self::PHASE_CREATED => [self::PHASE_PREFLIGHTED, self::PHASE_ABORTED],
            self::PHASE_PREFLIGHTED => [self::PHASE_BACKED_UP, self::PHASE_ABORTED],
            self::PHASE_BACKED_UP => [
                self::PHASE_MIGRATING,
                self::PHASE_MIGRATED,
                self::PHASE_RECOVERING,
                self::PHASE_RECOVERY_FAILED,
                self::PHASE_ABORTED,
            ],
            self::PHASE_MIGRATING => [
                self::PHASE_MIGRATING,
                self::PHASE_MIGRATED,
                self::PHASE_RECOVERING,
                self::PHASE_RECOVERY_FAILED,
            ],
            self::PHASE_MIGRATED => [
                self::PHASE_ACTIVATED,
                self::PHASE_RECOVERING,
                self::PHASE_RECOVERY_FAILED,
            ],
            self::PHASE_ACTIVATED => [
                self::PHASE_VERIFIED,
                self::PHASE_RECOVERING,
                self::PHASE_RECOVERY_FAILED,
            ],
            self::PHASE_VERIFIED => [
                self::PHASE_COMPLETED,
                self::PHASE_RECOVERING,
                self::PHASE_RECOVERY_FAILED,
            ],
            self::PHASE_RECOVERING => [self::PHASE_RECOVERING, self::PHASE_ROLLED_BACK, self::PHASE_RECOVERY_FAILED],
            self::PHASE_RECOVERY_FAILED => [self::PHASE_RECOVERING],
            self::PHASE_COMPLETED => [],
            self::PHASE_ABORTED => [],
            self::PHASE_ROLLED_BACK => [],
        ];

        return in_array($nextPhase, $transitions[$this->phase], true);
    }

    public function toJson(): string
    {
        try {
            return json_encode([
                'schema_version' => 1,
                'operation_id' => $this->operationId,
                'source_version' => $this->sourceVersion,
                'target_version' => $this->targetVersion,
                'phase' => $this->phase,
                'started_at' => $this->startedAt->format(DateTimeInterface::ATOM),
                'updated_at' => $this->updatedAt->format(DateTimeInterface::ATOM),
                'step_id' => $this->stepId,
                'backup_references' => array_map(static function (MigrationBackupReference $reference): array {
                    return [
                        'id' => $reference->id(),
                        'resource' => $reference->resource(),
                        'schema_version' => $reference->schemaVersion(),
                        'sha256' => $reference->sha256(),
                    ];
                }, $this->backupReferences),
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new UpdaterException('The updater journal entry could not be encoded.', 0, $exception);
        }
    }

    public static function fromJson(string $json): self
    {
        if ($json === '' || strlen($json) > 32768) {
            throw new UpdaterException('The updater journal entry is empty or exceeds its size limit.');
        }

        try {
            $data = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new UpdaterException('The updater journal entry is corrupt.', 0, $exception);
        }

        $keys = [
            'schema_version',
            'operation_id',
            'source_version',
            'target_version',
            'phase',
            'started_at',
            'updated_at',
            'step_id',
            'backup_references',
        ];
        if (!is_array($data) || array_keys($data) !== $keys) {
            throw new UpdaterException('The updater journal entry schema is invalid.');
        }
        if (
            $data['schema_version'] !== 1
            || !is_string($data['operation_id'])
            || !is_string($data['source_version'])
            || !is_string($data['target_version'])
            || !is_string($data['phase'])
            || !is_string($data['started_at'])
            || !is_string($data['updated_at'])
            || ($data['step_id'] !== null && !is_string($data['step_id']))
            || !is_array($data['backup_references'])
            || ($data['backup_references'] !== [] && array_keys($data['backup_references']) !== range(0, count($data['backup_references']) - 1))
        ) {
            throw new UpdaterException('The updater journal entry fields are invalid.');
        }

        $backupReferences = [];
        foreach ($data['backup_references'] as $reference) {
            if (
                !is_array($reference)
                || array_keys($reference) !== ['id', 'resource', 'schema_version', 'sha256']
                || !is_string($reference['id'] ?? null)
                || !is_string($reference['resource'] ?? null)
                || !is_int($reference['schema_version'] ?? null)
                || !is_string($reference['sha256'] ?? null)
            ) {
                throw new UpdaterException('An updater journal backup reference schema is invalid.');
            }
            $backupReferences[] = new MigrationBackupReference(
                $reference['id'],
                $reference['resource'],
                $reference['schema_version'],
                $reference['sha256']
            );
        }

        return new self(
            $data['operation_id'],
            $data['source_version'],
            $data['target_version'],
            $data['phase'],
            self::parseTimestamp($data['started_at']),
            self::parseTimestamp($data['updated_at']),
            $data['step_id'],
            $backupReferences
        );
    }

    /** @return string[] */
    private static function phases(): array
    {
        return [
            self::PHASE_CREATED,
            self::PHASE_PREFLIGHTED,
            self::PHASE_BACKED_UP,
            self::PHASE_MIGRATING,
            self::PHASE_MIGRATED,
            self::PHASE_ACTIVATED,
            self::PHASE_VERIFIED,
            self::PHASE_COMPLETED,
            self::PHASE_ABORTED,
            self::PHASE_RECOVERING,
            self::PHASE_ROLLED_BACK,
            self::PHASE_RECOVERY_FAILED,
        ];
    }

    private static function assertIdentifier(string $value, string $kind): void
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D', $value) !== 1) {
            throw new UpdaterException('The updater journal ' . $kind . ' identifier is invalid.');
        }
    }

    private static function assertVersion(string $version): void
    {
        if (preg_match('/^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(?:-[0-9A-Za-z.-]+)?$/D', $version) !== 1) {
            throw new UpdaterException('The updater journal version is invalid.');
        }
    }

    private static function parseTimestamp(string $value): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $value);
        $errors = DateTimeImmutable::getLastErrors();
        if (
            $date === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format(DateTimeInterface::ATOM) !== $value
        ) {
            throw new UpdaterException('The updater journal timestamp is invalid.');
        }

        return $date;
    }
}
