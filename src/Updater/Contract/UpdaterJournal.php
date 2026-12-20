<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Updater\Contract;

use MenuMania\FreeCore\Updater\UpdaterJournalEntry;

/**
 * Durable, secret-free progress journal for crash recovery.
 *
 * The deployment-wide updater lock must be held for every mutation.
 */
interface UpdaterJournal
{
    /** Start a new operation in the created phase. */
    public function begin(UpdaterJournalEntry $entry): void;

    /** Persist a legal forward/recovery transition for the same operation. */
    public function update(UpdaterJournalEntry $entry): void;

    /** Return the current record, or null when no operation is journaled. */
    public function current(): ?UpdaterJournalEntry;

    /** Clear only a terminal, successfully completed/aborted/rolled-back operation. */
    public function clear(string $operationId): void;
}
