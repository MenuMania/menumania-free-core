<?php

declare(strict_types=1);

namespace MenuMania\\FreeCore\\Domain;

/**
 * Ticket lifecycle values and the complete allowed transition graph.
 *
 * Kept as constants rather than a native enum to preserve PHP 8.0 support.
 */
final class TicketStatus
{
    public const OPEN = 'open';
    public const WAITING_FOR_SUPPORT = 'waiting_for_support';
    public const WAITING_FOR_CAFE = 'waiting_for_cafe';
    public const RESOLVED = 'resolved';
    public const CLOSED = 'closed';

    /** @return string[] */
    public static function all(): array
    {
        return [
            self::OPEN,
            self::WAITING_FOR_SUPPORT,
            self::WAITING_FOR_CAFE,
            self::RESOLVED,
            self::CLOSED,
        ];
    }

    /** @return string[] */
    public static function allowedNext(string $status): array
    {
        switch ($status) {
            case self::OPEN:
                return [self::WAITING_FOR_SUPPORT];
            case self::WAITING_FOR_SUPPORT:
                return [self::WAITING_FOR_CAFE, self::RESOLVED];
            case self::WAITING_FOR_CAFE:
                return [self::WAITING_FOR_SUPPORT, self::RESOLVED];
            case self::RESOLVED:
                return [self::CLOSED, self::OPEN];
            case self::CLOSED:
                return [];
            default:
                return [];
        }
    }

    public static function isValid(string $status): bool
    {
        return in_array($status, self::all(), true);
    }

    public static function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::allowedNext($from), true);
    }
}
