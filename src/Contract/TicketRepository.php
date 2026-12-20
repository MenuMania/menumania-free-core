<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Contract;

use MenuMania\FreeCore\Domain\Ticket;

/**
 * Persistence boundary for a complete Ticket aggregate and its append-only history.
 * Implementations must scope operations to the authenticated host context and
 * atomically compare the expected revision before persisting an aggregate.
 */
interface TicketRepository
{
    /** Return the complete aggregate and current revision, or null when absent. */
    public function findById(string $ticketId): ?TicketRepositorySnapshot;

    /**
     * Create when expectedRevision is null; otherwise replace only when the
     * stored revision equals expectedRevision. Return the new persisted revision.
     *
     * @throws TicketConcurrencyException when create/update is stale or conflicts.
     * @throws TicketHistoryMutationException when an update edits or removes an existing message.
     */
    public function save(Ticket $ticket, ?int $expectedRevision): int;
}
