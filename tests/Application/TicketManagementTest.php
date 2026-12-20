<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Tests\Application;

use DateTimeImmutable;
use MenuMania\FreeCore\Application\TicketManagement;
use MenuMania\FreeCore\Application\TicketNotFoundException;
use MenuMania\FreeCore\Contract\IdGenerator;
use MenuMania\FreeCore\Contract\TicketConcurrencyException;
use MenuMania\FreeCore\Contract\TicketHistoryMutationException;
use MenuMania\FreeCore\Contract\TicketRepository;
use MenuMania\FreeCore\Contract\TicketRepositorySnapshot;
use MenuMania\FreeCore\Domain\DomainValidationException;
use MenuMania\FreeCore\Domain\Ticket;
use MenuMania\FreeCore\Domain\TicketDiagnosticContext;
use MenuMania\FreeCore\Domain\TicketMessage;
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
        self::assertSame($created, $repository->findById($created->id())->ticket());
        self::assertSame(1, $repository->findById($created->id())->revision());
    }

    public function testAppendsMessageWithoutChangingStatusAndIncrementsRevision(): void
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
        self::assertCount(2, $repository->findById($ticket->id())->ticket()->messages());
        self::assertSame(2, $repository->findById($ticket->id())->revision());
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
        self::assertSame('waiting_for_support', $repository->findById($ticket->id())->ticket()->status());
        self::assertSame(2, $repository->findById($ticket->id())->revision());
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

        self::assertSame('open', $repository->findById($ticket->id())->ticket()->status());
        self::assertSame(1, $repository->findById($ticket->id())->revision());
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

    public function testRepositoryRejectsStaleRevisionWithoutReplacingNewerAggregate(): void
    {
        [$service, $repository] = $this->service();
        $ticket = $service->createTicket(
            'Subject',
            'general',
            'requester-ref',
            'Initial',
            new DateTimeImmutable()
        );
        $stale = $repository->findById($ticket->id());
        $repository->save($stale->ticket()->transitionTo('waiting_for_support'), $stale->revision());

        try {
            $repository->save(
                $stale->ticket()->appendMessage(new TicketMessage(
                    'stale-message',
                    $ticket->id(),
                    'support-ref',
                    'This stale write must not replace the newer state.',
                    new DateTimeImmutable()
                )),
                $stale->revision()
            );
            self::fail('A stale write must be rejected.');
        } catch (TicketConcurrencyException $exception) {
            self::assertSame('The ticket revision does not match the stored revision.', $exception->getMessage());
        }

        $stored = $repository->findById($ticket->id());
        self::assertSame('waiting_for_support', $stored->ticket()->status());
        self::assertCount(1, $stored->ticket()->messages());
        self::assertSame(2, $stored->revision());
    }
}

final class InMemoryTicketRepository implements TicketRepository
{
    /** @var array<string, TicketRepositorySnapshot> */
    private array $tickets = [];

    public function __construct(?Ticket $ticket)
    {
        if ($ticket !== null) {
            $this->tickets[$ticket->id()] = new TicketRepositorySnapshot($ticket, 1);
        }
    }

    public function findById(string $ticketId): ?TicketRepositorySnapshot
    {
        return $this->tickets[$ticketId] ?? null;
    }

    public function save(Ticket $ticket, ?int $expectedRevision): int
    {
        $current = $this->tickets[$ticket->id()] ?? null;
        if ($expectedRevision === null) {
            if ($current !== null) {
                throw new TicketConcurrencyException();
            }
            $nextRevision = 1;
        } else {
            if ($current === null || $current->revision() !== $expectedRevision || $expectedRevision < 1) {
                throw new TicketConcurrencyException();
            }
            if ($expectedRevision === PHP_INT_MAX) {
                throw new TicketConcurrencyException();
            }
            if (!$this->preservesMessageHistory($current->ticket(), $ticket)) {
                throw new TicketHistoryMutationException();
            }
            $nextRevision = $expectedRevision + 1;
        }

        $this->tickets[$ticket->id()] = new TicketRepositorySnapshot($ticket, $nextRevision);

        return $nextRevision;
    }

    private function preservesMessageHistory(Ticket $current, Ticket $updated): bool
    {
        $previousMessages = $current->messages();
        $updatedMessages = $updated->messages();
        if (count($updatedMessages) < count($previousMessages)) {
            return false;
        }

        foreach ($previousMessages as $index => $previous) {
            if (!isset($updatedMessages[$index]) || $updatedMessages[$index] != $previous) {
                return false;
            }
        }

        return true;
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
