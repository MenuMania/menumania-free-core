<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Tests\Infrastructure\Filesystem;

use DateTimeImmutable;
use MenuMania\FreeCore\Contract\TicketConcurrencyException;
use MenuMania\FreeCore\Contract\TicketHistoryMutationException;
use MenuMania\FreeCore\Domain\Ticket;
use MenuMania\FreeCore\Domain\TicketDiagnosticContext;
use MenuMania\FreeCore\Domain\TicketMessage;
use MenuMania\FreeCore\Infrastructure\Filesystem\FileTicketRepository;
use MenuMania\FreeCore\Infrastructure\Filesystem\FileTicketRepositoryException;
use PHPUnit\Framework\TestCase;

final class FileTicketRepositoryTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $temporary = tempnam(sys_get_temp_dir(), 'menumania-ticket-');
        if ($temporary === false) {
            self::fail('Unable to allocate a temporary test path.');
        }
        unlink($temporary);
        if (!mkdir($temporary, 0700)) {
            self::fail('Unable to create the temporary test directory.');
        }
        $this->directory = $temporary;
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . DIRECTORY_SEPARATOR . '*') ?: [] as $path) {
            if (is_file($path) || is_link($path)) {
                unlink($path);
            }
        }
        foreach (glob($this->directory . DIRECTORY_SEPARATOR . '.*') ?: [] as $path) {
            if (is_file($path) || is_link($path)) {
                unlink($path);
            }
        }
        rmdir($this->directory);
    }

    public function testCreatesAndRoundTripsCompleteTicketAggregate(): void
    {
        $repository = new FileTicketRepository($this->directory);
        $ticket = $this->ticket();
        self::assertSame(1, $repository->save($ticket, null));

        $snapshot = $repository->findById($ticket->id());
        self::assertNotNull($snapshot);
        self::assertEquals($ticket, $snapshot->ticket());
        self::assertSame(1, $snapshot->revision());
    }

    public function testPreservesMessageOrderDiagnosticsAndDatePrecision(): void
    {
        $repository = new FileTicketRepository($this->directory);
        $createdAt = new DateTimeImmutable('2026-12-20T01:02:03.123456+03:30');
        $diagnostics = new TicketDiagnosticContext([
            'error_code' => 'MENU_FETCH_FAILED',
            'app_version' => '1.2.3',
            'screen' => 'guest_menu',
        ]);
        $first = new TicketMessage('message-1', 'ticket-1', 'requester', 'First', $createdAt, $diagnostics);
        $second = new TicketMessage(
            'message-2',
            'ticket-1',
            'support',
            'Second',
            new DateTimeImmutable('2026-12-20T01:03:04.654321+03:30')
        );
        $ticket = new Ticket(
            'ticket-1',
            'Subject',
            'general',
            'requester',
            $createdAt,
            'waiting_for_cafe',
            [$first, $second]
        );

        $repository->save($ticket, null);
        $snapshot = $repository->findById('ticket-1');
        self::assertNotNull($snapshot);
        $loaded = $snapshot->ticket();

        self::assertSame(['message-1', 'message-2'], array_map(
            static function (TicketMessage $message): string {
                return $message->id();
            },
            $loaded->messages()
        ));
        self::assertSame($diagnostics->values(), $loaded->messages()[0]->diagnostics()->values());
        self::assertSame('2026-12-20T01:02:03.123456+03:30', $loaded->createdAt()->format('Y-m-d\TH:i:s.uP'));
    }

    public function testRoundTripsEveryTicketStatus(): void
    {
        $repository = new FileTicketRepository($this->directory);
        foreach (['open', 'waiting_for_support', 'waiting_for_cafe', 'resolved', 'closed'] as $index => $status) {
            $ticket = new Ticket(
                'ticket-' . $index,
                'Subject',
                'general',
                'requester',
                new DateTimeImmutable('2026-12-20T01:00:00+00:00'),
                $status
            );
            self::assertSame(1, $repository->save($ticket, null));
            $snapshot = $repository->findById($ticket->id());
            self::assertNotNull($snapshot);
            self::assertSame($status, $snapshot->ticket()->status());
        }
    }

    public function testReturnsNullForMissingTicket(): void
    {
        self::assertNull((new FileTicketRepository($this->directory))->findById('missing'));
    }

    public function testUpdatesOnlyWhenExpectedRevisionMatches(): void
    {
        $repository = new FileTicketRepository($this->directory);
        $ticket = $this->ticket();
        $repository->save($ticket, null);

        $updated = $ticket->transitionTo('waiting_for_support');
        self::assertSame(2, $repository->save($updated, 1));
        $snapshot = $repository->findById($ticket->id());
        self::assertNotNull($snapshot);
        self::assertSame('waiting_for_support', $snapshot->ticket()->status());
        self::assertSame(2, $snapshot->revision());
    }

    public function testRejectsStaleWriteAndPreservesTheNewerAggregate(): void
    {
        $repository = new FileTicketRepository($this->directory);
        $ticket = $this->ticket();
        $repository->save($ticket, null);
        $stale = $repository->findById($ticket->id());
        self::assertNotNull($stale);

        $repository->save($stale->ticket()->transitionTo('waiting_for_support'), $stale->revision());
        $staleAppend = $stale->ticket()->appendMessage(new TicketMessage(
            'message-stale',
            $ticket->id(),
            'support',
            'Stale message',
            new DateTimeImmutable()
        ));

        try {
            $repository->save($staleAppend, $stale->revision());
            self::fail('A stale revision must be rejected.');
        } catch (TicketConcurrencyException $exception) {
            self::assertSame('The ticket revision does not match the stored revision.', $exception->getMessage());
        }

        $stored = $repository->findById($ticket->id());
        self::assertNotNull($stored);
        self::assertSame('waiting_for_support', $stored->ticket()->status());
        self::assertCount(1, $stored->ticket()->messages());
        self::assertSame(2, $stored->revision());
    }


    public function testRejectsRemovalOrMutationOfExistingMessages(): void
    {
        $repository = new FileTicketRepository($this->directory);
        $ticket = $this->ticket();
        $repository->save($ticket, null);

        $withoutHistory = new Ticket(
            $ticket->id(),
            $ticket->subject(),
            $ticket->category(),
            $ticket->requesterReference(),
            $ticket->createdAt(),
            'waiting_for_support',
            []
        );
        try {
            $repository->save($withoutHistory, 1);
            self::fail('Existing messages must not be removed.');
        } catch (TicketHistoryMutationException $exception) {
            self::assertSame('Existing ticket messages are append-only.', $exception->getMessage());
        }

        $changedMessage = new TicketMessage(
            'message-1',
            $ticket->id(),
            'requester',
            'Changed message body',
            $ticket->createdAt()
        );
        $mutatedHistory = new Ticket(
            $ticket->id(),
            $ticket->subject(),
            $ticket->category(),
            $ticket->requesterReference(),
            $ticket->createdAt(),
            'waiting_for_support',
            [$changedMessage]
        );
        try {
            $repository->save($mutatedHistory, 1);
            self::fail('Existing messages must not be edited.');
        } catch (TicketHistoryMutationException $exception) {
            self::assertSame('Existing ticket messages are append-only.', $exception->getMessage());
        }

        $stored = $repository->findById($ticket->id());
        self::assertNotNull($stored);
        self::assertSame('open', $stored->ticket()->status());
        self::assertSame('Initial message', $stored->ticket()->messages()[0]->body());
        self::assertSame(1, $stored->revision());
    }

    public function testRejectsDuplicateCreateAndUpdateOfMissingTicket(): void
    {
        $repository = new FileTicketRepository($this->directory);
        $ticket = $this->ticket();
        $repository->save($ticket, null);

        try {
            $repository->save($ticket, null);
            self::fail('A duplicate create must fail.');
        } catch (TicketConcurrencyException $exception) {
            self::assertSame('The ticket revision does not match the stored revision.', $exception->getMessage());
        }

        $missing = new Ticket('missing', 'Subject', 'general', 'requester', new DateTimeImmutable());
        $this->expectException(TicketConcurrencyException::class);
        $repository->save($missing, 1);
    }

    public function testUsesVersionedJsonHashedPathsAndPrivatePermissions(): void
    {
        $repository = new FileTicketRepository($this->directory);
        $ticket = $this->ticket('../opaque/ticket:1');
        $repository->save($ticket, null);

        $path = $this->dataPath($ticket->id());
        self::assertFileExists($path);
        self::assertFileExists($this->lockPath($ticket->id()));
        self::assertStringNotContainsString($ticket->id(), basename($path));
        self::assertSame(0600, fileperms($path) & 0777);
        self::assertSame(0600, fileperms($this->lockPath($ticket->id())) & 0777);

        $document = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $document['schema_version']);
        self::assertSame(1, $document['revision']);
    }

    public function testRejectsCorruptJsonWithoutOverwritingIt(): void
    {
        $path = $this->dataPath('ticket-1');
        file_put_contents($path, '{"broken":');
        chmod($path, 0600);
        $before = file_get_contents($path);

        try {
            (new FileTicketRepository($this->directory))->findById('ticket-1');
            self::fail('Corrupt JSON must be rejected.');
        } catch (FileTicketRepositoryException $exception) {
            self::assertSame('The stored ticket data is invalid.', $exception->getMessage());
        }

        self::assertSame($before, file_get_contents($path));
    }

    public function testRejectsUnknownSchemaVersion(): void
    {
        file_put_contents($this->dataPath('ticket-1'), json_encode([
            'schema_version' => 2,
            'revision' => 1,
            'ticket' => [],
        ], JSON_THROW_ON_ERROR));
        chmod($this->dataPath('ticket-1'), 0600);

        $this->expectException(FileTicketRepositoryException::class);
        (new FileTicketRepository($this->directory))->findById('ticket-1');
    }

    public function testRejectsMismatchedStoredIdentifier(): void
    {
        $repository = new FileTicketRepository($this->directory);
        $repository->save($this->ticket('source-id'), null);
        copy($this->dataPath('source-id'), $this->dataPath('different-id'));
        chmod($this->dataPath('different-id'), 0600);

        $this->expectException(FileTicketRepositoryException::class);
        $repository->findById('different-id');
    }

    public function testRejectsSymlinkTicketFile(): void
    {
        $outside = tempnam(sys_get_temp_dir(), 'menumania-ticket-outside-');
        if ($outside === false) {
            self::fail('Unable to create outside test file.');
        }
        file_put_contents($outside, '{}');
        if (!symlink($outside, $this->dataPath('ticket-link'))) {
            unlink($outside);
            self::markTestSkipped('Symbolic links are not available in this environment.');
        }

        try {
            $this->expectException(FileTicketRepositoryException::class);
            (new FileTicketRepository($this->directory))->findById('ticket-link');
        } finally {
            unlink($this->dataPath('ticket-link'));
            unlink($outside);
        }
    }

    public function testRejectsSymlinkLockFile(): void
    {
        $outside = tempnam(sys_get_temp_dir(), 'menumania-ticket-lock-');
        if ($outside === false) {
            self::fail('Unable to create outside lock file.');
        }
        if (!symlink($outside, $this->lockPath('ticket-link'))) {
            unlink($outside);
            self::markTestSkipped('Symbolic links are not available in this environment.');
        }

        try {
            $this->expectException(FileTicketRepositoryException::class);
            (new FileTicketRepository($this->directory))->findById('ticket-link');
        } finally {
            unlink($this->lockPath('ticket-link'));
            unlink($outside);
        }
    }

    public function testRejectsUnsafeDirectoryConfiguration(): void
    {
        $this->expectException(FileTicketRepositoryException::class);
        new FileTicketRepository($this->directory . DIRECTORY_SEPARATOR . 'missing');
    }

    public function testRejectsHardLinkedTicketFile(): void
    {
        $repository = new FileTicketRepository($this->directory);
        $ticket = $this->ticket('ticket-hardlink');
        $repository->save($ticket, null);
        $outside = tempnam(sys_get_temp_dir(), 'menumania-ticket-hardlink-');
        if ($outside === false) {
            self::fail('Unable to allocate hard-link test path.');
        }
        unlink($outside);
        if (!@link($this->dataPath($ticket->id()), $outside)) {
            self::markTestSkipped('Hard links are not available in this environment.');
        }

        try {
            $this->expectException(FileTicketRepositoryException::class);
            $repository->findById($ticket->id());
        } finally {
            unlink($outside);
        }
    }

    public function testRejectsHardLinkedTicketLockBeforeChangingLinkedFilePermissions(): void
    {
        $repository = new FileTicketRepository($this->directory);
        $ticket = $this->ticket('ticket-lock-hardlink');
        $repository->save($ticket, null);
        $lockPath = $this->lockPath($ticket->id());
        chmod($lockPath, 0644);
        $outside = tempnam(sys_get_temp_dir(), 'menumania-ticket-lock-hardlink-');
        if ($outside === false) {
            self::fail('Unable to allocate hard-link test path.');
        }
        unlink($outside);
        if (!@link($lockPath, $outside)) {
            self::markTestSkipped('Hard links are not available in this environment.');
        }

        try {
            try {
                $repository->findById($ticket->id());
                self::fail('A hard-linked ticket lock must be rejected.');
            } catch (FileTicketRepositoryException $exception) {
                self::assertStringContainsString('lock file is unsafe', $exception->getMessage());
            }
            self::assertSame(0644, fileperms($outside) & 0777);
        } finally {
            unlink($outside);
        }
    }

    private function ticket(string $id = 'ticket-1'): Ticket
    {
        $createdAt = new DateTimeImmutable('2026-12-20T01:02:03.123456+00:00');
        $message = new TicketMessage('message-1', $id, 'requester', 'Initial message', $createdAt);

        return new Ticket($id, 'Subject', 'general', 'requester', $createdAt, 'open', [$message]);
    }

    private function dataPath(string $ticketId): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . hash('sha256', $ticketId) . '.json';
    }

    private function lockPath(string $ticketId): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . hash('sha256', $ticketId) . '.lock';
    }
}
