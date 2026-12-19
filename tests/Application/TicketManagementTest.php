<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Tests\Application;

use DateTimeImmutable;
use MenuMania\FreeCore\Application\TicketManagement;
use MenuMania\FreeCore\Application\TicketNotFoundException;
use MenuMania\FreeCore\Contract\IdGenerator;
use MenuMania\FreeCore\Contract\TicketRepository;
use MenuMania\FreeCore\Domain\DomainValidationException;
use MenuMania\FreeCore\Domain\Ticket;
use MenuMania\FreeCore\Domain\TicketDiagnosticContext;
use PHPUnit\Framework\TestCase;

final class TicketManagementTest extends TestCase
{
    private function service(?Ticket $ticket = null): array
    {
        $repository = new InMemoryTicketRepository($ticket);
        $ids = new TicketSequenceIdGenerator();
        return [new TicketManagement($repository, $ids), $repository];
    }

    public function testCreatesTicketWithInitialMessageAndPersistsAggregate(): void
    {
        [$service, $repository] = $this->service();
        $created = $service->createTicket(
            'مشکل منو',
            'menu_display',
            'requester-ref',
            'صفحه منو باز نمی‌شود.',
            new DateTimeImmutable('2026-12-19T10:00:00+00:00')
        );

        self::assertSame('generated-1', $created->id());
        self::assertSame('open', $created->status());
        self::assertCount(1, $created->messages());
        self::assertSame('generated-2', $created->messages()[0]->id());
        self::assertSame($created, $repository->findById($created->id()));
    }

    public function testAppendsMessageWithoutChangingStatus(): void
    {
        [$service, $repository] = $this->service();
        $ticket = $service->createTicket(
            'Subject',
            'general',
            'requester-ref',
            'Initial',
            new DateTimeImmutable('2026-12-19T10:00:00+00:00')
        );
        $updated = $service->appendMessage(
            $ticket->id(),
            'support-ref',
            'We are checking.',
            new DateTimeImmutable('2026-12-19T10:05:00+00:00')
        );

        self::assertCount(2, $updated->messages());
        self::assertSame('open', $updated->status());
        self::assertCount(2, $repository->findById($ticket->id())->messages());
    }

    public function testTransitionsTicketAndPersistsIt(): void
    {
        [$service, $repository] = $this->service();
        $ticket = $service->createTicket(
            'Subject',
            'general',
            'requester-ref',
            'Initial',
            new DateTimeImmutable()
        );

        $updated = $service->transitionStatus($ticket->id(), 'waiting_for_support');

        self::assertSame('waiting_for_support', $updated->status());
        self::assertSame('waiting_for_support', $repository->findById($ticket->id())->status());
    }

    public function testRejectsInvalidTransitionWithoutSaving(): void
    {
        [$service, $repository] = $this->service();
        $ticket = $service->createTicket(
            'Subject',
            'general',
            'requester-ref',
            'Initial',
            new DateTimeImmutable()
        );

        try {
            $service->transitionStatus($ticket->id(), 'closed');
            self::fail('Invalid transition should fail.');
        } catch (DomainValidationException $exception) {
            self::assertSame('Ticket status transition is not allowed.', $exception->getMessage());
        }

        self::assertSame('open', $repository->findById($ticket->id())->status());
    }

    public function testPassesAllowlistedDiagnosticsToInitialMessage(): void
    {
        [$service] = $this->service();
        $context = new TicketDiagnosticContext(['error_code' => 'MENU_FETCH_FAILED']);
        $ticket = $service->createTicket(
            'Subject',
            'general',
            'requester-ref',
            'Initial',
            new DateTimeImmutable(),
            $context
        );

        self::assertSame(['error_code' => 'MENU_FETCH_FAILED'], $ticket->messages()[0]->diagnostics()->values());
    }

    public function testMissingTicketThrowsSpecificException(): void
    {
        [$service] = $this->service();

        $this->expectException(TicketNotFoundException::class);
        $service->appendMessage('missing', 'actor', 'Message', new DateTimeImmutable());
    }
}

final class InMemoryTicketRepository implements TicketRepository
{
    /** @var array<string, Ticket> */
    private array $tickets = [];

    public function __construct(?Ticket $ticket)
    {
        if ($ticket !== null) {
            $this->tickets[$ticket->id()] = $ticket;
        }
    }

    public function findById(string $ticketId): ?Ticket
    {
        return $this->tickets[$ticketId] ?? null;
    }

    public function save(Ticket $ticket): void
    {
        $this->tickets[$ticket->id()] = $ticket;
    }
}

final class TicketSequenceIdGenerator implements IdGenerator
{
    private int $next = 1;

    public function generate(): string
    {
        return 'generated-' . $this->next++;
    }
}
