<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Contract;

use DateTimeImmutable;

/**
 * Coordinates media-reference retention with the current persisted Menu set.
 *
 * Implementations must serialize this operation with every Menu save/restore.
 * The callback runs while that coordination lock is held and must be
 * idempotent. Backup snapshots are deliberately not part of reference counts.
 */
interface MediaRetentionRepository
{
    /**
     * Delete media that has had no reference in any current Menu for at least
     * the requested retention period. A reference reintroduced by a Menu save
     * is active again and its retirement clock is reset.
     *
     * @param callable(string): void $deleteMedia Idempotent media deletion.
     * @return int Number of media references successfully deleted.
     */
    public function pruneUnreferencedMedia(
        callable $deleteMedia,
        DateTimeImmutable $now,
        int $retentionSeconds
    ): int;
}
