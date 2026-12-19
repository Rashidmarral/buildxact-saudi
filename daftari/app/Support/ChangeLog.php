<?php

namespace App\Support;

/** Lets system-driven updates (for example a costing recalculation) skip the master-data change log. */
class ChangeLog
{
    private static int $paused = 0;

    public static function paused(): bool
    {
        return self::$paused > 0;
    }

    /** @template T @param callable(): T $callback @return T */
    public static function without(callable $callback): mixed
    {
        self::$paused++;
        try {
            return $callback();
        } finally {
            self::$paused--;
        }
    }
}
