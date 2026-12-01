<?php

namespace App\Domain\Ledger;

/**
 * In-process marker that a v2 ledger write is happening inside the posting service's
 * transaction. Model hooks reject v2 writes made outside it. This is an early, friendly guard;
 * the enforced control is the database triggers (query builder and raw SQL bypass hooks).
 */
final class LedgerWriteScope
{
    private static int $depth = 0;

    public static function active(): bool
    {
        return self::$depth > 0;
    }

    /**
     * @template T
     * @param  callable():T  $callback
     * @return T
     */
    public static function run(callable $callback): mixed
    {
        self::$depth++;

        try {
            return $callback();
        } finally {
            self::$depth--;
        }
    }
}
