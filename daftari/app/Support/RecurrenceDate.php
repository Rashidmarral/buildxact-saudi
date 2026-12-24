<?php

namespace App\Support;

use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * The next run date of a recurring document (journal, expense, invoice, bill,
 * payment voucher).
 *
 * A monthly schedule that starts on the 31st has to land on the LAST day of
 * every month — 31 Jan, 28 Feb, 31 Mar, 30 Apr — and not drift. Plain
 * "add one month" overflows (31 Jan → 3 Mar, which skips February entirely),
 * and "add one month without overflow" alone sticks on the shorter month's day
 * (28 Feb → 28 Mar → 28 Apr). So each step is anchored to the day-of-month of
 * the schedule's own start date and clamped to the length of the month it
 * lands in; a start on the 1st–28th behaves exactly as before.
 */
class RecurrenceDate
{
    public static function next(DateTimeInterface $from, string $frequency, ?DateTimeInterface $anchor = null): Carbon
    {
        $date = Carbon::instance($from);

        if ($frequency === 'weekly') {
            return $date->copy()->addWeek();
        }

        $months = match ($frequency) {
            'quarterly' => 3,
            'yearly' => 12,
            default => 1,
        };

        $day = $anchor ? Carbon::instance($anchor)->day : $date->day;

        // Land on the 1st first so adding months can never overflow, then pick the anchored day.
        $next = $date->copy()->day(1)->addMonthsNoOverflow($months);

        return $next->day(min($day, $next->daysInMonth));
    }
}
