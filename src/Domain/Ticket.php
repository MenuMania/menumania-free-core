<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Domain;

use DateTimeImmutable;

/**
 * Immutable ticket aggregate. Message history is append-only.
 */
final class Ticket
{
    private string $id;
    private string $subject;
    private string $category;
    private string $requesterReference;
    private DateTimeImmutable $createdAt;
    private string $status;

    /** @var TicketMessage[] */
    private array $messages;

    /**
     * @param TicketMessage[] $messages
     */
    public function __construct(
        string $id,
        string $subject,
        string $category,
        string $requesterReference,
        DateTimeImmutable $createdAt,
        string $status = TicketStatus::OPEN,
        array $messages = []
    ) {
        $id = trim($id);
        $subject = trim($subject);
        $category = trim($category);
        $requesterReference = trim($requesterReference);

        if ($id === '' || $requesterReference === '') {
            throw new DomainValidationException('Ticket id and requester reference are required.');
        }
        if ($subject === '' || strlen($subject) > 200) {
            throw new DomainValidationException('Ticket subject must contain 1 to 200 bytes.');
        }
        if (preg_match('/^[a-z][a-z0-9_]{1,63}$/D', $category) !== 1) {
            throw new DomainValidationException('Ticket category must be a lowercase category key.');
        }
        if (!TicketStatus::isValid($status)) {
            throw new DomainValidationException('Ticket status is invalid.');
        }

        $messageIds = [];
        foreach ($messages as $message) {
            if (!$message instanceof TicketMessage) {
                throw new DomainValidationException('Ticket messages must contain TicketMessage instances.');
            }
            if ($message->ticketId() !== $id) {
                throw new DomainValidationException('Every message must belong to this ticket.');
            }
            if (isset($messageIds[$message->id()])) {
                throw new DomainValidationException('Ticket message ids must be unique.');
            }
            $messageIds[$message->id()] = true;
        }

        $this->id = $id;
        $this->subject = $subject;
        $this->category = $category;
        $this->requesterReference = $requesterReference;
        $this->createdAt = $createdAt;
        $this->status = $status;
        $this->messages = array_values($messages);
    }

    public function id(): string { return $this->id; }
    public function subject(): string { return $this->subject; }
    public function category(): string { return $this->category; }
    public function requesterReference(): string { return $this->requesterReference; }
    public function createdAt(): DateTimeImmutable { return $this->createdAt; }
    public function status(): string { return $this->status; }

    /** @return TicketMessage[] */
    public function messages(): array
    {
        return $this->messages;
    }

    public function transitionTo(string $status): self
    {
        if (!TicketStatus::canTransition($this->status, $status)) {
            throw new DomainValidationException('Ticket status transition is not allowed.');
        }

        return new self(
            $this->id,
            $this->subject,
            $this->category,
            $this->requesterReference,
            $this->createdAt,
            $status,
            $this->messages
        );
    }

    public function appendMessage(TicketMessage $message): self
    {
        if ($this->status === TicketStatus::CLOSED) {
            throw new DomainValidationException('Closed tickets cannot receive new messages.');
        }
        if ($message->ticketId() !== $this->id) {
            throw new DomainValidationException('Message belongs to a different ticket.');
        }
        foreach ($this->messages as $existing) {
            if ($existing->id() === $message->id()) {
                throw new DomainValidationException('Ticket message id already exists.');
            }
        }

        return new self(
            $this->id,
            $this->subject,
            $this->category,
            $this->requesterReference,
            $this->createdAt,
            $this->status,
            array_merge($this->messages, [$message])
        );
    }
}
