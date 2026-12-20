<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Contract;

use InvalidArgumentException;
use MenuMania\FreeCore\Domain\Ticket;

/** A Ticket aggregate paired with the persistence revision observed on read. */
final class TicketRepositorySnapshot
{
    private Ticket $ticket;
    private int $revision;

    public function __construct(Ticket $ticket, int $revision)
    {
        if ($revision < 1) {
            throw new InvalidArgumentException('A persisted ticket revision must be positive.');
        }
        $this->ticket = $ticket;
        $this->revision = $revision;
    }

    public function ticket(): Ticket { return $this->ticket; }
    public function revision(): int { return $this->revision; }
}
