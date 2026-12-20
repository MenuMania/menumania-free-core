<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Updater\Infrastructure\Filesystem;

use MenuMania\FreeCore\Updater\Contract\UpdaterJournal;
use MenuMania\FreeCore\Updater\MigrationBackupReference;
use MenuMania\FreeCore\Updater\UpdaterException;
use MenuMania\FreeCore\Updater\UpdaterJournalEntry;

/**
 * Atomic JSON journal stored in a private updater control directory.
 *
 * Callers must hold the global updater lock. No secrets, config values or
 * user data belong in the journal record.
 */
final class FileUpdaterJournal implements UpdaterJournal
{
    private string $journalPath;

    public function __construct(string $privateControlDirectory, string $journalName = 'updater-journal.json')
    {
        self::assertPrivateDirectory($privateControlDirectory);
        if (preg_match('/^[A-Za-z0-9._-]{1,128}$/D', $journalName) !== 1) {
            throw new UpdaterException('The updater journal filename is invalid.');
        }
        $directory = realpath($privateControlDirectory);
        if ($directory === false) {
            throw new UpdaterException('The updater journal directory is unavailable.');
        }
        $this->journalPath = $directory . DIRECTORY_SEPARATOR . $journalName;
    }

    public function begin(UpdaterJournalEntry $entry): void
    {
        if ($entry->phase() !== UpdaterJournalEntry::PHASE_CREATED) {
            throw new UpdaterException('A new updater journal must begin in the created phase.');
        }
        if ($this->current() !== null) {
            throw new UpdaterException('An updater journal already exists and must be recovered first.');
        }

        $this->writeAtomically($entry, null);
    }

    public function update(UpdaterJournalEntry $entry): void
    {
        $current = $this->current();
        if ($current === null) {
            throw new UpdaterException('There is no updater journal to update.');
        }
        if (
            $entry->operationId() !== $current->operationId()
            || $entry->sourceVersion() !== $current->sourceVersion()
            || $entry->targetVersion() !== $current->targetVersion()
            || $entry->startedAt()->format(DATE_ATOM) !== $current->startedAt()->format(DATE_ATOM)
        ) {
            throw new UpdaterException('The updater journal operation identity cannot be changed.');
        }
        if (!$current->canTransitionTo($entry->phase())) {
            throw new UpdaterException('The updater journal phase transition is not permitted.');
        }
        if ($entry->updatedAt() < $current->updatedAt()) {
            throw new UpdaterException('The updater journal update timestamp cannot move backwards.');
        }

        $previousBackups = $current->backupReferences();
        $nextBackups = $entry->backupReferences();
        foreach ($previousBackups as $index => $previousReference) {
            $nextReference = $nextBackups[$index] ?? null;
            if (
                !($nextReference instanceof MigrationBackupReference)
                || $nextReference->id() !== $previousReference->id()
                || $nextReference->resource() !== $previousReference->resource()
                || $nextReference->schemaVersion() !== $previousReference->schemaVersion()
                || !hash_equals($previousReference->sha256(), $nextReference->sha256())
            ) {
                throw new UpdaterException('Previously recorded backup references cannot be removed or changed.');
            }
        }

        $this->writeAtomically($entry, $current->toJson());
    }

    public function current(): ?UpdaterJournalEntry
    {
        self::assertPrivateDirectory(dirname($this->journalPath));
        clearstatcache(true, $this->journalPath);
        $pathStat = @lstat($this->journalPath);
        if ($pathStat === false) {
            $entries = @scandir(dirname($this->journalPath));
            if ($entries === false || in_array(basename($this->journalPath), $entries, true)) {
                throw new UpdaterException('The updater journal cannot be inspected safely.');
            }
            return null;
        }
        if (
            (($pathStat['mode'] & 0170000) !== 0100000)
            || is_link($this->journalPath)
            || (($pathStat['mode'] & 0077) !== 0)
            || (($pathStat['mode'] & 07000) !== 0)
            || $pathStat['nlink'] !== 1
            || $pathStat['size'] < 1
            || $pathStat['size'] > 32768
        ) {
            throw new UpdaterException('The updater journal has unsafe type, permissions or size.');
        }

        $handle = @fopen($this->journalPath, 'rb');
        if ($handle === false) {
            throw new UpdaterException('The updater journal could not be read.');
        }
        try {
            $openedStat = fstat($handle);
            clearstatcache(true, $this->journalPath);
            $currentStat = @lstat($this->journalPath);
            if (
                $openedStat === false
                || $currentStat === false
                || $openedStat['dev'] !== $currentStat['dev']
                || $openedStat['ino'] !== $currentStat['ino']
                || $openedStat['nlink'] !== 1
                || $currentStat['nlink'] !== 1
                || $openedStat['size'] !== $currentStat['size']
                || (($openedStat['mode'] & 0170000) !== 0100000)
            ) {
                throw new UpdaterException('The updater journal changed while being read.');
            }
            $contents = stream_get_contents($handle, 32769);
            if ($contents === false || strlen($contents) !== $openedStat['size'] || strlen($contents) > 32768) {
                throw new UpdaterException('The updater journal could not be read completely.');
            }
        } finally {
            fclose($handle);
        }

        return UpdaterJournalEntry::fromJson($contents);
    }

    public function clear(string $operationId): void
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/D', $operationId) !== 1) {
            throw new UpdaterException('The updater journal operation identifier is invalid.');
        }
        $current = $this->current();
        if (
            $current === null
            || $current->operationId() !== $operationId
            || !$current->isTerminal()
        ) {
            throw new UpdaterException('Only the matching terminal updater journal can be cleared.');
        }
        if (!@unlink($this->journalPath)) {
            throw new UpdaterException('The updater journal could not be cleared.');
        }
        if ($this->current() !== null) {
            throw new UpdaterException('The updater journal remains after clearing.');
        }
    }

    private function writeAtomically(UpdaterJournalEntry $entry, ?string $expectedCurrentJson): void
    {
        self::assertPrivateDirectory(dirname($this->journalPath));
        $temporaryPath = dirname($this->journalPath)
            . DIRECTORY_SEPARATOR
            . '.' . basename($this->journalPath)
            . '.tmp-' . bin2hex(random_bytes(12));
        $handle = @fopen($temporaryPath, 'x+b');
        if ($handle === false) {
            throw new UpdaterException('A temporary updater journal file could not be created.');
        }

        $success = false;
        try {
            if (!@chmod($temporaryPath, 0600)) {
                throw new UpdaterException('The temporary updater journal permissions could not be secured.');
            }
            $openedStat = fstat($handle);
            clearstatcache(true, $temporaryPath);
            $pathStat = @lstat($temporaryPath);
            if (
                $openedStat === false
                || $pathStat === false
                || (($openedStat['mode'] & 0170000) !== 0100000)
                || (($pathStat['mode'] & 0170000) !== 0100000)
                || $openedStat['dev'] !== $pathStat['dev']
                || $openedStat['ino'] !== $pathStat['ino']
                || $openedStat['nlink'] !== 1
                || $pathStat['nlink'] !== 1
                || is_link($temporaryPath)
            ) {
                throw new UpdaterException('The temporary updater journal file changed unexpectedly.');
            }

            self::writeAll($handle, $entry->toJson());
            if (!fflush($handle)) {
                throw new UpdaterException('The temporary updater journal could not be flushed.');
            }
            $success = true;
        } finally {
            fclose($handle);
            if (!$success) {
                @unlink($temporaryPath);
            }
        }

        $current = $this->current();
        if (
            ($expectedCurrentJson === null && $current !== null)
            || ($expectedCurrentJson !== null && ($current === null || $current->toJson() !== $expectedCurrentJson))
        ) {
            @unlink($temporaryPath);
            throw new UpdaterException('The updater journal changed before the atomic write.');
        }

        clearstatcache(true, $this->journalPath);
        $existing = @lstat($this->journalPath);
        if ($existing !== false && (
            (($existing['mode'] & 0170000) !== 0100000)
            || is_link($this->journalPath)
        )) {
            @unlink($temporaryPath);
            throw new UpdaterException('The updater journal destination is not a regular file.');
        }
        if (!@rename($temporaryPath, $this->journalPath)) {
            @unlink($temporaryPath);
            throw new UpdaterException('The updater journal could not be replaced atomically.');
        }

        clearstatcache(true, $this->journalPath);
        $verified = $this->current();
        if ($verified === null || $verified->toJson() !== $entry->toJson()) {
            throw new UpdaterException('The updater journal failed post-write verification.');
        }
    }

    private static function assertPrivateDirectory(string $path): void
    {
        clearstatcache(true, $path);
        $stat = @lstat($path);
        $real = realpath($path);
        if (
            $stat === false
            || (($stat['mode'] & 0170000) !== 0040000)
            || is_link($path)
            || $real === false
            || (($stat['mode'] & 0700) !== 0700)
            || (($stat['mode'] & 0077) !== 0)
            || (($stat['mode'] & 07000) !== 0)
        ) {
            throw new UpdaterException('The updater journal directory must be private and pre-provisioned.');
        }
    }

    /** @param resource $stream */
    private static function writeAll($stream, string $contents): void
    {
        $offset = 0;
        $length = strlen($contents);
        while ($offset < $length) {
            $written = fwrite($stream, substr($contents, $offset));
            if ($written === false || $written === 0) {
                throw new UpdaterException('The updater journal could not be written completely.');
            }
            $offset += $written;
        }
    }
}
