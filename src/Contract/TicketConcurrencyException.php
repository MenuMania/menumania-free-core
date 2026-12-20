<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Contract;

use RuntimeException;

/** A stale or conflicting Ticket create/update; contains no ticket content. */
final class TicketConcurrencyException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The ticket revision does not match the stored revision.');
    }
}
