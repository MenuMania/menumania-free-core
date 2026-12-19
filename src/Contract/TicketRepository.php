<?php

declare(strict_types=1);

namespace MenuMania\\FreeCore\\Contract;

use MenuMania\\FreeCore\\Domain\\Ticket;

/**
 * Persistence boundary for a complete Ticket aggregate and its append-only history.
 *
 * Implementations must scope every operation to the authenticated host context
 * and persist each aggregate update atomically. Core does not provide identity,
 * tenant context, database access or transport.
 */
interface TicketRepository
{
    /** Return the complete ticket aggregate, or null when it does not exist. */
    public function findById(string $ticketId): ?Ticket;

    /** Atomically create or replace the complete ticket aggregate. */
    public function save(Ticket $ticket): void;
}
