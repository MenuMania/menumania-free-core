<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Application;

use DateTimeImmutable;
use MenuMania\FreeCore\Contract\IdGenerator;
use MenuMania\FreeCore\Contract\TicketRepository;
use MenuMania\FreeCore\Contract\TicketRepositorySnapshot;
use MenuMania\FreeCore\Domain\Ticket;
use MenuMania\FreeCore\Domain\TicketDiagnosticContext;
use MenuMania\FreeCore\Domain\TicketMessage;
use MenuMania\FreeCore\Domain\TicketStatus;

/** Framework-independent ticket workflows with revision-checked persistence. */
final class TicketManagement
{
    private TicketRepository $tickets;
    private IdGenerator $ids;

    public function __construct(TicketRepository $tickets, IdGenerator $ids)
    {
        $this->tickets = $tickets;
        $this->ids = $ids;
    }

    public function createTicket(
        string $subject,
        string $category,
        string $requesterReference,
        string $initialMessage,
        DateTimeImmutable $createdAt,
        ?TicketDiagnosticContext $diagnostics = null
    ): Ticket {
        $ticketId = $this->ids->generate();
        $message = new TicketMessage(
            $this->ids->generate(),
            $ticketId,
            $requesterReference,
            $initialMessage,
            $createdAt,
            $diagnostics
        );
        $ticket = new Ticket(
            $ticketId,
            $subject,
            $category,
            $requesterReference,
            $createdAt,
            TicketStatus::OPEN,
            [$message]
        );

        $this->tickets->save($ticket, null);

        return $ticket;
    }

    public function appendMessage(
        string $ticketId,
        string $authorReference,
        string $body,
        DateTimeImmutable $createdAt,
        ?TicketDiagnosticContext $diagnostics = null
    ): Ticket {
        $snapshot = $this->loadTicket($ticketId);
        $message = new TicketMessage(
            $this->ids->generate(),
            $ticketId,
            $authorReference,
            $body,
            $createdAt,
            $diagnostics
        );
        $updated = $snapshot->ticket()->appendMessage($message);
        $this->tickets->save($updated, $snapshot->revision());

        return $updated;
    }

    public function transitionStatus(string $ticketId, string $status): Ticket
    {
        $snapshot = $this->loadTicket($ticketId);
        $updated = $snapshot->ticket()->transitionTo($status);
        $this->tickets->save($updated, $snapshot->revision());

        return $updated;
    }

    private function loadTicket(string $ticketId): TicketRepositorySnapshot
    {
        $snapshot = $this->tickets->findById($ticketId);
        if ($snapshot === null) {
            throw new TicketNotFoundException($ticketId);
        }

        return $snapshot;
    }
}
