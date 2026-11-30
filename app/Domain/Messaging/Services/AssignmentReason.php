<?php

declare(strict_types=1);

namespace App\Domain\Messaging\Services;

/**
 * Why a chat changed hands, written to its History with the assignment (handoff II.3): contact owner,
 * available agent, became available, first reply, reassigned by a teammate, owner left. Set around the
 * save that assigns; the timeline hook reads it.
 */
final class AssignmentReason
{
    /** @var list<array{reason: string, by: ?string}> */
    private static array $stack = [];

    /**
     * @template T
     *
     * @param  callable(): T  $fn
     * @return T
     */
    public static function with(string $reason, callable $fn, ?string $by = null): mixed
    {
        self::$stack[] = ['reason' => $reason, 'by' => $by];
        try {
            return $fn();
        } finally {
            array_pop(self::$stack);
        }
    }

    /** @return array{reason: string, by: ?string}|null */
    public static function current(): ?array
    {
        return self::$stack === [] ? null : self::$stack[array_key_last(self::$stack)];
    }
}
