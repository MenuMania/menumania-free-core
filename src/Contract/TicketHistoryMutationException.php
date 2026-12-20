<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Contract;

use RuntimeException;

/** Raised when an update edits or removes an already persisted ticket message. */
final class TicketHistoryMutationException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Existing ticket messages are append-only.');
    }
}
