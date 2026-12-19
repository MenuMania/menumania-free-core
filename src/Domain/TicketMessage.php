<?php

declare(strict_types=1);

namespace MenuMania\\FreeCore\\Domain;

use DateTimeImmutable;

final class TicketMessage
{
    private string $id;
    private string $ticketId;
    private string $authorReference;
    private string $body;
    private DateTimeImmutable $createdAt;
    private ?TicketDiagnosticContext $diagnostics;

    public function __construct(
        string $id,
        string $ticketId,
        string $authorReference,
        string $body,
        DateTimeImmutable $createdAt,
        ?TicketDiagnosticContext $diagnostics = null
    ) {
        $id = trim($id);
        $ticketId = trim($ticketId);
        $authorReference = trim($authorReference);
        $body = trim($body);

        if ($id === '' || $ticketId === '' || $authorReference === '') {
            throw new DomainValidationException('Ticket message identifiers and author reference are required.');
        }
        if ($body === '' || strlen($body) > 10000) {
            throw new DomainValidationException('Ticket message body must contain 1 to 10000 bytes.');
        }

        $this->id = $id;
        $this->ticketId = $ticketId;
        $this->authorReference = $authorReference;
        $this->body = $body;
        $this->createdAt = $createdAt;
        $this->diagnostics = $diagnostics;
    }

    public function id(): string { return $this->id; }
    public function ticketId(): string { return $this->ticketId; }
    public function authorReference(): string { return $this->authorReference; }
    public function body(): string { return $this->body; }
    public function createdAt(): DateTimeImmutable { return $this->createdAt; }
    public function diagnostics(): ?TicketDiagnosticContext { return $this->diagnostics; }
}
