<?php

declare(strict_types=1);

namespace MenuMania\FreeCore\Infrastructure\Filesystem;

use DateTimeImmutable;
use JsonException;
use MenuMania\FreeCore\Contract\TicketConcurrencyException;
use MenuMania\FreeCore\Contract\TicketHistoryMutationException;
use MenuMania\FreeCore\Contract\TicketRepository;
use MenuMania\FreeCore\Contract\TicketRepositorySnapshot;
use MenuMania\FreeCore\Domain\Ticket;
use MenuMania\FreeCore\Domain\TicketDiagnosticContext;
use MenuMania\FreeCore\Domain\TicketMessage;
use Throwable;

/**
 * Private JSON-backed TicketRepository for a single trusted host installation.
 * The configured directory must be pre-provisioned, private and outside web root.
 */
final class FileTicketRepository implements TicketRepository
{
    private string $directory;

    public function __construct(string $directory)
    {
        if ($directory === '' || is_link($directory)) {
            throw new FileTicketRepositoryException('The ticket storage directory is invalid.');
        }

        $resolved = realpath($directory);
        if ($resolved === false || !is_dir($resolved) || !is_writable($resolved)) {
            throw new FileTicketRepositoryException('The ticket storage directory is unavailable.');
        }

        $this->directory = $resolved === DIRECTORY_SEPARATOR
            ? DIRECTORY_SEPARATOR
            : rtrim($resolved, DIRECTORY_SEPARATOR);
    }

    public function findById(string $ticketId): ?TicketRepositorySnapshot
    {
        $ticketId = trim($ticketId);
        if ($ticketId === '') {
            throw new FileTicketRepositoryException('A ticket identifier is required.');
        }

        $lock = $this->openLock($ticketId);
        try {
            if (!flock($lock, LOCK_SH)) {
                throw new FileTicketRepositoryException('The ticket could not be locked for reading.');
            }

            $path = $this->dataPath($ticketId);
            if (@lstat($path) === false) {
                return null;
            }

            return $this->readStoredTicket($path, $ticketId);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function save(Ticket $ticket, ?int $expectedRevision): int
    {
        if ($expectedRevision !== null && $expectedRevision < 1) {
            throw new TicketConcurrencyException();
        }

        $ticketId = $ticket->id();
        $lock = $this->openLock($ticketId);
        $temporaryPath = null;

        try {
            if (!flock($lock, LOCK_EX)) {
                throw new FileTicketRepositoryException('The ticket could not be locked for writing.');
            }

            $targetPath = $this->dataPath($ticketId);
            if (is_link($targetPath)) {
                throw new FileTicketRepositoryException('The existing ticket data file is unsafe.');
            }
            $targetExists = @lstat($targetPath) !== false;

            if ($expectedRevision === null) {
                if ($targetExists) {
                    throw new TicketConcurrencyException();
                }
                $nextRevision = 1;
            } else {
                if (!$targetExists) {
                    throw new TicketConcurrencyException();
                }

                $current = $this->readStoredTicket($targetPath, $ticketId);
                if ($current->revision() !== $expectedRevision || $expectedRevision === PHP_INT_MAX) {
                    throw new TicketConcurrencyException();
                }
                if (!$this->preservesAppendOnlyHistory($current->ticket(), $ticket)) {
                    throw new TicketHistoryMutationException();
                }
                $nextRevision = $expectedRevision + 1;
            }

            try {
                $payload = json_encode(
                    [
                        'schema_version' => 1,
                        'revision' => $nextRevision,
                        'ticket' => $this->encodeTicket($ticket),
                    ],
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
                ) . "\n";
            } catch (JsonException $exception) {
                throw new FileTicketRepositoryException('The ticket data could not be encoded.', 0, $exception);
            }

            $temporaryPath = $this->directoryPath(
                '.' . hash('sha256', $ticketId) . '.' . bin2hex(random_bytes(16)) . '.tmp'
            );
            $stream = @fopen($temporaryPath, 'xb');
            if ($stream === false) {
                throw new FileTicketRepositoryException('A temporary ticket data file could not be created.');
            }

            try {
                if (!@chmod($temporaryPath, 0600)) {
                    throw new FileTicketRepositoryException('The temporary ticket data file permissions could not be secured.');
                }
                $this->writeAll($stream, $payload);
                if (!fflush($stream)) {
                    throw new FileTicketRepositoryException('The ticket data could not be flushed.');
                }
            } finally {
                fclose($stream);
            }

            if (!@rename($temporaryPath, $targetPath)) {
                throw new FileTicketRepositoryException('The ticket data could not be committed.');
            }
            $temporaryPath = null;
        } catch (TicketConcurrencyException | TicketHistoryMutationException | FileTicketRepositoryException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new FileTicketRepositoryException('The ticket data could not be saved.', 0, $exception);
        } finally {
            if ($temporaryPath !== null && file_exists($temporaryPath)) {
                @unlink($temporaryPath);
            }
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return $nextRevision;
    }

    /** @return array<string, mixed> */
    private function encodeTicket(Ticket $ticket): array
    {
        $messages = [];
        foreach ($ticket->messages() as $message) {
            $diagnostics = $message->diagnostics();
            $messages[] = [
                'id' => $message->id(),
                'ticket_id' => $message->ticketId(),
                'author_reference' => $message->authorReference(),
                'body' => $message->body(),
                'created_at' => $message->createdAt()->format('Y-m-d\TH:i:s.uP'),
                'diagnostics' => $diagnostics === null ? null : $diagnostics->values(),
            ];
        }

        return [
            'id' => $ticket->id(),
            'subject' => $ticket->subject(),
            'category' => $ticket->category(),
            'requester_reference' => $ticket->requesterReference(),
            'created_at' => $ticket->createdAt()->format('Y-m-d\TH:i:s.uP'),
            'status' => $ticket->status(),
            'messages' => $messages,
        ];
    }

    private function readStoredTicket(string $path, string $expectedId): TicketRepositorySnapshot
    {
        $pathStat = @lstat($path);
        if (
            $pathStat === false
            || (($pathStat['mode'] & 0170000) !== 0100000)
            || (($pathStat['mode'] & 0777) !== 0600)
        ) {
            throw new FileTicketRepositoryException('The stored ticket file is unsafe or unavailable.');
        }

        $stream = @fopen($path, 'rb');
        if ($stream === false) {
            throw new FileTicketRepositoryException('The stored ticket file could not be opened.');
        }

        try {
            $openedStat = fstat($stream);
            $currentPathStat = @lstat($path);
            if (
                $openedStat === false
                || $currentPathStat === false
                || (($openedStat['mode'] & 0170000) !== 0100000)
                || (($openedStat['mode'] & 0777) !== 0600)
                || (($currentPathStat['mode'] & 0777) !== 0600)
                || $openedStat['nlink'] !== 1
                || $currentPathStat['nlink'] !== 1
                || $openedStat['ino'] !== $currentPathStat['ino']
                || $openedStat['dev'] !== $currentPathStat['dev']
                || $openedStat['ino'] !== $pathStat['ino']
                || $openedStat['dev'] !== $pathStat['dev']
                || $openedStat['size'] < 1
            ) {
                throw new FileTicketRepositoryException('The stored ticket file is unsafe or changed during access.');
            }

            $contents = stream_get_contents($stream);
            if (!is_string($contents) || strlen($contents) !== $openedStat['size']) {
                throw new FileTicketRepositoryException('The stored ticket file could not be read completely.');
            }
        } finally {
            fclose($stream);
        }

        try {
            $document = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            if (
                !is_array($document)
                || !$this->hasExactKeys($document, ['schema_version', 'revision', 'ticket'])
                || $document['schema_version'] !== 1
                || !is_int($document['revision'])
                || $document['revision'] < 1
                || !is_array($document['ticket'])
            ) {
                throw new FileTicketRepositoryException('The stored ticket data is invalid.');
            }

            $ticketData = $document['ticket'];
            if (!$this->hasExactKeys($ticketData, [
                'id',
                'subject',
                'category',
                'requester_reference',
                'created_at',
                'status',
                'messages',
            ])) {
                throw new FileTicketRepositoryException('The stored ticket data is invalid.');
            }

            foreach (['id', 'subject', 'category', 'requester_reference', 'created_at', 'status'] as $field) {
                if (!is_string($ticketData[$field])) {
                    throw new FileTicketRepositoryException('The stored ticket data is invalid.');
                }
            }
            if (
                $ticketData['id'] !== $expectedId
                || !is_array($ticketData['messages'])
                || !$this->isList($ticketData['messages'])
            ) {
                throw new FileTicketRepositoryException('The stored ticket data is invalid.');
            }

            $messages = [];
            foreach ($ticketData['messages'] as $messageData) {
                if (
                    !is_array($messageData)
                    || !$this->hasExactKeys($messageData, [
                        'id',
                        'ticket_id',
                        'author_reference',
                        'body',
                        'created_at',
                        'diagnostics',
                    ])
                ) {
                    throw new FileTicketRepositoryException('The stored ticket data is invalid.');
                }

                foreach (['id', 'ticket_id', 'author_reference', 'body', 'created_at'] as $field) {
                    if (!is_string($messageData[$field])) {
                        throw new FileTicketRepositoryException('The stored ticket data is invalid.');
                    }
                }

                $diagnostics = null;
                if ($messageData['diagnostics'] !== null) {
                    if (!is_array($messageData['diagnostics'])) {
                        throw new FileTicketRepositoryException('The stored ticket data is invalid.');
                    }
                    foreach ($messageData['diagnostics'] as $key => $value) {
                        if (!is_string($key) || !is_string($value)) {
                            throw new FileTicketRepositoryException('The stored ticket data is invalid.');
                        }
                    }
                    $diagnostics = new TicketDiagnosticContext($messageData['diagnostics']);
                    if (count($diagnostics->values()) !== count($messageData['diagnostics'])) {
                        throw new FileTicketRepositoryException('The stored ticket data is invalid.');
                    }
                }

                $messages[] = new TicketMessage(
                    $messageData['id'],
                    $messageData['ticket_id'],
                    $messageData['author_reference'],
                    $messageData['body'],
                    $this->decodeDate($messageData['created_at']),
                    $diagnostics
                );
            }

            $ticket = new Ticket(
                $ticketData['id'],
                $ticketData['subject'],
                $ticketData['category'],
                $ticketData['requester_reference'],
                $this->decodeDate($ticketData['created_at']),
                $ticketData['status'],
                $messages
            );

            return new TicketRepositorySnapshot($ticket, $document['revision']);
        } catch (FileTicketRepositoryException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new FileTicketRepositoryException('The stored ticket data is invalid.', 0, $exception);
        }
    }

    private function preservesAppendOnlyHistory(Ticket $current, Ticket $updated): bool
    {
        $previousMessages = $current->messages();
        $updatedMessages = $updated->messages();
        if (count($updatedMessages) < count($previousMessages)) {
            return false;
        }

        foreach ($previousMessages as $index => $previous) {
            $candidate = $updatedMessages[$index] ?? null;
            if (!$candidate instanceof TicketMessage || !$this->sameMessage($previous, $candidate)) {
                return false;
            }
        }

        return true;
    }

    private function sameMessage(TicketMessage $left, TicketMessage $right): bool
    {
        if (
            $left->id() !== $right->id()
            || $left->ticketId() !== $right->ticketId()
            || $left->authorReference() !== $right->authorReference()
            || $left->body() !== $right->body()
            || $left->createdAt()->format('Y-m-d\\TH:i:s.uP') !== $right->createdAt()->format('Y-m-d\\TH:i:s.uP')
        ) {
            return false;
        }

        $leftDiagnostics = $left->diagnostics();
        $rightDiagnostics = $right->diagnostics();
        if ($leftDiagnostics === null || $rightDiagnostics === null) {
            return $leftDiagnostics === null && $rightDiagnostics === null;
        }

        return $leftDiagnostics->values() === $rightDiagnostics->values();
    }

    private function decodeDate(string $value): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.uP', $value);
        $errors = DateTimeImmutable::getLastErrors();
        if (
            $date === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
            || $date->format('Y-m-d\TH:i:s.uP') !== $value
        ) {
            throw new FileTicketRepositoryException('The stored ticket date is invalid.');
        }

        return $date;
    }

    /** @param array<mixed> $value */
    private function isList(array $value): bool
    {
        $index = 0;
        foreach ($value as $key => $_) {
            if ($key !== $index) {
                return false;
            }
            $index++;
        }

        return true;
    }

    /**
     * @param array<mixed> $value
     * @param string[] $keys
     */
    private function hasExactKeys(array $value, array $keys): bool
    {
        if (count($value) !== count($keys)) {
            return false;
        }
        foreach ($keys as $key) {
            if (!array_key_exists($key, $value)) {
                return false;
            }
        }

        return true;
    }

    /** @param resource $stream */
    private function writeAll($stream, string $contents): void
    {
        $length = strlen($contents);
        $offset = 0;
        while ($offset < $length) {
            $written = fwrite($stream, substr($contents, $offset));
            if ($written === false || $written === 0) {
                throw new FileTicketRepositoryException('The ticket data could not be fully written.');
            }
            $offset += $written;
        }
    }

    /** @return resource */
    private function openLock(string $ticketId)
    {
        $path = $this->directoryPath(hash('sha256', $ticketId) . '.lock');
        clearstatcache(true, $path);
        $existingStat = @lstat($path);
        if (
            is_link($path)
            || ($existingStat !== false && (
                (($existingStat['mode'] & 0170000) !== 0100000)
                || $existingStat['nlink'] !== 1
            ))
        ) {
            throw new FileTicketRepositoryException('The ticket lock file is unsafe.');
        }

        $stream = @fopen($path, 'c+b');
        if ($stream === false) {
            throw new FileTicketRepositoryException('The ticket lock file could not be opened.');
        }
        // Verify link count and opened-path identity before chmod: chmod on
        // a hard link would otherwise change the linked file's permissions.
        $openedStat = fstat($stream);
        $pathStat = @lstat($path);
        if (
            $openedStat === false
            || $pathStat === false
            || (($openedStat['mode'] & 0170000) !== 0100000)
            || (($pathStat['mode'] & 0170000) !== 0100000)
            || $openedStat['ino'] !== $pathStat['ino']
            || $openedStat['dev'] !== $pathStat['dev']
            || $openedStat['nlink'] !== 1
            || $pathStat['nlink'] !== 1
            || is_link($path)
        ) {
            fclose($stream);
            throw new FileTicketRepositoryException('The ticket lock file is unsafe.');
        }

        if (!@chmod($path, 0600)) {
            fclose($stream);
            throw new FileTicketRepositoryException('The ticket lock file permissions could not be secured.');
        }
        clearstatcache(true, $path);
        $securedStat = fstat($stream);
        $securedPathStat = @lstat($path);
        if (
            $securedStat === false
            || $securedPathStat === false
            || (($securedStat['mode'] & 0170000) !== 0100000)
            || (($securedPathStat['mode'] & 0170000) !== 0100000)
            || $securedStat['ino'] !== $openedStat['ino']
            || $securedStat['dev'] !== $openedStat['dev']
            || $securedPathStat['ino'] !== $openedStat['ino']
            || $securedPathStat['dev'] !== $openedStat['dev']
            || $securedStat['nlink'] !== 1
            || $securedPathStat['nlink'] !== 1
            || (($securedPathStat['mode'] & 0777) !== 0600)
            || is_link($path)
        ) {
            fclose($stream);
            throw new FileTicketRepositoryException('The ticket lock file changed while securing its permissions.');
        }

        return $stream;
    }

    private function dataPath(string $ticketId): string
    {
        return $this->directoryPath(hash('sha256', $ticketId) . '.json');
    }

    private function directoryPath(string $filename): string
    {
        return $this->directory . DIRECTORY_SEPARATOR . $filename;
    }
}
