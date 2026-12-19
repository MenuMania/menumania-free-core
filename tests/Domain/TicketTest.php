<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Tests\Domain;

use DateTimeImmutable;
use MenuMania\FreeCore\Domain\DomainValidationException;
use MenuMania\FreeCore\Domain\Ticket;
use MenuMania\FreeCore\Domain\TicketDiagnosticContext;
use MenuMania\FreeCore\Domain\TicketMessage;
use MenuMania\FreeCore\Domain\TicketStatus;
use PHPUnit\Framework\TestCase;

final class TicketTest extends TestCase
{
    private function ticket(array $messages = []): Ticket
    {
        return new Ticket(
            'ticket-1',
            'مشکل نمایش منو',
            'menu_display',
            'requester-ref-1',
            new DateTimeImmutable('2026-12-19T10:00:00+00:00'),
            TicketStatus::OPEN,
            $messages
        );
    }

    private function message(string $id = 'message-1', string $ticketId = 'ticket-1'): TicketMessage
    {
        return new TicketMessage(
            $id,
            $ticketId,
            'actor-ref-1',
            'لطفاً این مورد را بررسی کنید.',
            new DateTimeImmutable('2026-12-19T10:01:00+00:00')
        );
    }

    public function testCreatesTicketInOpenStatusByDefault(): void
    {
        $ticket = $this->ticket();
        self::assertSame(TicketStatus::OPEN, $ticket->status());
        self::assertSame([], $ticket->messages());
    }

    public function testAllowsOnlyApprovedLifecycleTransitions(): void
    {
        $ticket = $this->ticket();
        $waiting = $ticket->transitionTo(TicketStatus::WAITING_FOR_SUPPORT);
        $replyPending = $waiting->transitionTo(TicketStatus::WAITING_FOR_CAFE);
        $waitingAgain = $replyPending->transitionTo(TicketStatus::WAITING_FOR_SUPPORT);
        $resolved = $waitingAgain->transitionTo(TicketStatus::RESOLVED);
        $reopened = $resolved->transitionTo(TicketStatus::OPEN);
        $closed = $resolved->transitionTo(TicketStatus::CLOSED);

        self::assertSame(TicketStatus::OPEN, $ticket->status());
        self::assertSame(TicketStatus::WAITING_FOR_SUPPORT, $waiting->status());
        self::assertSame(TicketStatus::WAITING_FOR_CAFE, $replyPending->status());
        self::assertSame(TicketStatus::WAITING_FOR_SUPPORT, $waitingAgain->status());
        self::assertSame(TicketStatus::OPEN, $reopened->status());
        self::assertSame(TicketStatus::CLOSED, $closed->status());
    }

    public function testRejectsSkippedOrTerminalStatusTransitions(): void
    {
        $this->expectException(DomainValidationException::class);
        $this->ticket()->transitionTo(TicketStatus::CLOSED);
    }

    public function testClosedTicketCannotBeReopened(): void
    {
        $closed = $this->ticket()
            ->transitionTo(TicketStatus::WAITING_FOR_SUPPORT)
            ->transitionTo(TicketStatus::RESOLVED)
            ->transitionTo(TicketStatus::CLOSED);

        $this->expectException(DomainValidationException::class);
        $closed->transitionTo(TicketStatus::OPEN);
    }

    public function testResolvedTicketCanBeReopened(): void
    {
        $resolved = $this->ticket()
            ->transitionTo(TicketStatus::WAITING_FOR_SUPPORT)
            ->transitionTo(TicketStatus::RESOLVED);

        self::assertSame(TicketStatus::OPEN, $resolved->transitionTo(TicketStatus::OPEN)->status());
    }

    public function testAppendsMessagesWithoutMutatingPriorTicket(): void
    {
        $ticket = $this->ticket();
        $updated = $ticket->appendMessage($this->message());

        self::assertCount(0, $ticket->messages());
        self::assertCount(1, $updated->messages());
        self::assertSame('message-1', $updated->messages()[0]->id());
    }

    public function testMessageDoesNotAutomaticallyChangeTicketStatus(): void
    {
        $updated = $this->ticket()->appendMessage($this->message());
        self::assertSame(TicketStatus::OPEN, $updated->status());
    }

    public function testRejectsMessageForAnotherTicket(): void
    {
        $this->expectException(DomainValidationException::class);
        $this->ticket()->appendMessage($this->message('message-1', 'ticket-2'));
    }

    public function testClosedTicketCannotReceiveNewMessages(): void
    {
        $closed = $this->ticket()
            ->transitionTo(TicketStatus::WAITING_FOR_SUPPORT)
            ->transitionTo(TicketStatus::RESOLVED)
            ->transitionTo(TicketStatus::CLOSED);

        $this->expectException(DomainValidationException::class);
        $closed->appendMessage($this->message());
    }

    public function testRejectsDuplicateMessageIds(): void
    {
        $ticket = $this->ticket()->appendMessage($this->message());
        $this->expectException(DomainValidationException::class);
        $ticket->appendMessage($this->message());
    }

    public function testRejectsDuplicateMessagesInInitialAggregate(): void
    {
        $message = $this->message();
        $this->expectException(DomainValidationException::class);
        $this->ticket([$message, $message]);
    }

    public function testRejectsInvalidCategoryAndStatus(): void
    {
        try {
            new Ticket('ticket-1', 'Subject', 'Invalid Category', 'requester', new DateTimeImmutable());
            self::fail('Invalid category should be rejected.');
        } catch (DomainValidationException $exception) {
            self::assertSame('Ticket category must be a lowercase category key.', $exception->getMessage());
        }

        $this->expectException(DomainValidationException::class);
        new Ticket('ticket-1', 'Subject', 'general', 'requester', new DateTimeImmutable(), 'unknown');
    }

    public function testDiagnosticContextKeepsOnlyStrictAllowlistedValues(): void
    {
        $context = new TicketDiagnosticContext([
            'error_code' => 'MENU_FETCH_FAILED',
            'app_version' => '1.2.3',
            'screen' => 'guest_menu',
            'password' => 'must-not-be-kept',
            'otp' => '123456',
            'free_text' => 'arbitrary content',
        ]);

        self::assertSame([
            'error_code' => 'MENU_FETCH_FAILED',
            'app_version' => '1.2.3',
            'screen' => 'guest_menu',
        ], $context->values());
    }

    public function testRejectsFreeFormDiagnosticValuesOnAllowedKeys(): void
    {
        $this->expectException(DomainValidationException::class);
        new TicketDiagnosticContext(['error_code' => 'phone-number-123456']);
    }

    public function testRejectsInvalidScreenDiagnosticValue(): void
    {
        $this->expectException(DomainValidationException::class);
        new TicketDiagnosticContext(['screen' => '/menu/123?token=secret']);
    }

    public function testMessageRetainsOptionalDiagnosticContext(): void
    {
        $context = new TicketDiagnosticContext(['screen' => 'ticket']);
        $message = new TicketMessage(
            'message-1',
            'ticket-1',
            'actor-ref-1',
            'A message',
            new DateTimeImmutable(),
            $context
        );

        self::assertSame(['screen' => 'ticket'], $message->diagnostics()->values());
    }

    public function testRejectsEmptyMessageBody(): void
    {
        $this->expectException(DomainValidationException::class);
        new TicketMessage('message-1', 'ticket-1', 'actor', '   ', new DateTimeImmutable());
    }

    public function testRejectsEmptyTicketSubject(): void
    {
        $this->expectException(DomainValidationException::class);
        new Ticket('ticket-1', ' ', 'general', 'requester', new DateTimeImmutable());
    }
}
