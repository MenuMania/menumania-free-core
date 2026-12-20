<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Tests\Updater\Infrastructure\Filesystem;

use DateTimeImmutable;
use MenuMania\FreeCore\Updater\Contract\UpdaterJournal;
use MenuMania\FreeCore\Updater\Infrastructure\Filesystem\FileUpdaterJournal;
use MenuMania\FreeCore\Updater\MigrationBackupReference;
use MenuMania\FreeCore\Updater\UpdaterException;
use MenuMania\FreeCore\Updater\UpdaterJournalEntry;
use PHPUnit\Framework\TestCase;

final class FileUpdaterJournalTest extends TestCase
{
    private string $root;
    private UpdaterJournal $journal;
    private DateTimeImmutable $startedAt;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/menumania-journal-test-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700);
        $this->journal = new FileUpdaterJournal($this->root);
        $this->startedAt = new DateTimeImmutable('2026-12-20T02:10:00+00:00');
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

    private function backupReference(string $id, string $resource = 'menu', int $schemaVersion = 1): MigrationBackupReference
    {
        return new MigrationBackupReference($id, $resource, $schemaVersion, hash('sha256', $id));
    }

    private function entry(
        string $phase,
        string $updatedAt,
        ?string $stepId = null,
        array $backupReferences = []
    ): UpdaterJournalEntry {
        return new UpdaterJournalEntry(
            'update-2026-12-20',
            '1.0.0',
            '2.0.0',
            $phase,
            $this->startedAt,
            new DateTimeImmutable($updatedAt),
            $stepId,
            $backupReferences
        );
    }

    public function testBeginsReadsUpdatesAndClearsCompletedJournal(): void
    {
        self::assertNull($this->journal->current());
        $created = $this->entry(UpdaterJournalEntry::PHASE_CREATED, '2026-12-20T02:10:00+00:00');
        $this->journal->begin($created);

        self::assertSame($created->toJson(), $this->journal->current()->toJson());
        self::assertSame(0600, fileperms($this->root . '/updater-journal.json') & 0777);

        $preflighted = $this->entry(UpdaterJournalEntry::PHASE_PREFLIGHTED, '2026-12-20T02:10:01+00:00');
        $this->journal->update($preflighted);
        $backedUp = $this->entry(UpdaterJournalEntry::PHASE_BACKED_UP, '2026-12-20T02:10:02+00:00', null, [$this->backupReference('backup-menu-1')]);
        $this->journal->update($backedUp);
        $migrating = $this->entry(UpdaterJournalEntry::PHASE_MIGRATING, '2026-12-20T02:10:03+00:00', 'menu-1-2', [$this->backupReference('backup-menu-1')]);
        $this->journal->update($migrating);
        $migrated = $this->entry(UpdaterJournalEntry::PHASE_MIGRATED, '2026-12-20T02:10:04+00:00', null, [$this->backupReference('backup-menu-1')]);
        $this->journal->update($migrated);
        $activated = $this->entry(UpdaterJournalEntry::PHASE_ACTIVATED, '2026-12-20T02:10:05+00:00', null, [$this->backupReference('backup-menu-1')]);
        $this->journal->update($activated);
        $verified = $this->entry(UpdaterJournalEntry::PHASE_VERIFIED, '2026-12-20T02:10:06+00:00', null, [$this->backupReference('backup-menu-1')]);
        $this->journal->update($verified);
        $completed = $this->entry(UpdaterJournalEntry::PHASE_COMPLETED, '2026-12-20T02:10:07+00:00', null, [$this->backupReference('backup-menu-1')]);
        $this->journal->update($completed);

        self::assertSame(UpdaterJournalEntry::PHASE_COMPLETED, $this->journal->current()->phase());
        $this->journal->clear('update-2026-12-20');
        self::assertNull($this->journal->current());
    }

    public function testRejectsSecondBeginUntilExistingOperationIsCleared(): void
    {
        $this->journal->begin($this->entry(UpdaterJournalEntry::PHASE_CREATED, '2026-12-20T02:10:00+00:00'));
        $this->expectException(UpdaterException::class);
        $this->journal->begin($this->entry(UpdaterJournalEntry::PHASE_CREATED, '2026-12-20T02:10:00+00:00'));
    }

    public function testRejectsIllegalPhaseTransition(): void
    {
        $this->journal->begin($this->entry(UpdaterJournalEntry::PHASE_CREATED, '2026-12-20T02:10:00+00:00'));
        $this->expectException(UpdaterException::class);
        $this->journal->update($this->entry(UpdaterJournalEntry::PHASE_ACTIVATED, '2026-12-20T02:10:01+00:00'));
    }

    public function testRejectsChangingOperationIdentity(): void
    {
        $this->journal->begin($this->entry(UpdaterJournalEntry::PHASE_CREATED, '2026-12-20T02:10:00+00:00'));
        $other = new UpdaterJournalEntry(
            'different-operation',
            '1.0.0',
            '2.0.0',
            UpdaterJournalEntry::PHASE_PREFLIGHTED,
            $this->startedAt,
            new DateTimeImmutable('2026-12-20T02:10:01+00:00')
        );

        $this->expectException(UpdaterException::class);
        $this->journal->update($other);
    }

    public function testRejectsRemovingOrReorderingBackupReferences(): void
    {
        $this->journal->begin($this->entry(UpdaterJournalEntry::PHASE_CREATED, '2026-12-20T02:10:00+00:00'));
        $backedUp = $this->entry(UpdaterJournalEntry::PHASE_PREFLIGHTED, '2026-12-20T02:10:01+00:00');
        $this->journal->update($backedUp);
        $backedUp = $this->entry(UpdaterJournalEntry::PHASE_BACKED_UP, '2026-12-20T02:10:02+00:00', null, [$this->backupReference('backup-a'), $this->backupReference('backup-b', 'ticket')]);
        $this->journal->update($backedUp);
        $invalid = $this->entry(UpdaterJournalEntry::PHASE_MIGRATING, '2026-12-20T02:10:03+00:00', 'menu-step', [$this->backupReference('backup-b')]);

        $this->expectException(UpdaterException::class);
        $this->journal->update($invalid);
    }

    public function testCannotClearNonTerminalJournal(): void
    {
        $this->journal->begin($this->entry(UpdaterJournalEntry::PHASE_CREATED, '2026-12-20T02:10:00+00:00'));
        $this->expectException(UpdaterException::class);
        $this->journal->clear('update-2026-12-20');
    }

    public function testRecoveryFailedJournalCannotBeCleared(): void
    {
        $this->journal->begin($this->entry(UpdaterJournalEntry::PHASE_CREATED, '2026-12-20T02:10:00+00:00'));
        $this->journal->update($this->entry(UpdaterJournalEntry::PHASE_PREFLIGHTED, '2026-12-20T02:10:01+00:00'));
        $this->journal->update($this->entry(UpdaterJournalEntry::PHASE_BACKED_UP, '2026-12-20T02:10:02+00:00'));
        $this->journal->update($this->entry(UpdaterJournalEntry::PHASE_RECOVERY_FAILED, '2026-12-20T02:10:03+00:00'));
        $this->expectException(UpdaterException::class);
        $this->journal->clear('update-2026-12-20');
    }

    public function testCorruptJournalFailsClosed(): void
    {
        file_put_contents($this->root . '/updater-journal.json', '{broken');
        chmod($this->root . '/updater-journal.json', 0600);

        $this->expectException(UpdaterException::class);
        $this->journal->current();
    }

    public function testRejectsSymlinkJournal(): void
    {
        $target = $this->root . '/target';
        file_put_contents($target, '{}');
        if (!@symlink($target, $this->root . '/updater-journal.json')) {
            self::markTestSkipped('Symlinks are not available in this test environment.');
        }

        $this->expectException(UpdaterException::class);
        $this->journal->current();
    }
}
