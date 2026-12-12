<?php

namespace App\Modules\Budget\Support;

use App\Modules\Budget\Models\Expense;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A month of the budget, written "2026-06". It is a label chosen for each expense, not the month of
 * its date: the household's month starts on payday, a few days before the calendar's.
 */
final class Period
{
    public static function valid(mixed $period): bool
    {
        return is_string($period) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) === 1;
    }

    public static function current(): string
    {
        return today()->format('Y-m');
    }

    /**
     * The month a new expense most likely belongs to: the latest one already in use, or the calendar
     * month if that is later. So once the first expense of "next month" is typed, the rest follow it.
     */
    public static function default(): string
    {
        return max(self::current(), (string) Expense::max('period'));
    }

    public static function shift(string $period, int $months): string
    {
        return Carbon::createFromFormat('!Y-m', $period)->addMonthsNoOverflow($months)->format('Y-m');
    }

    /** "2026-06" → "Junio 2026". */
    public static function label(string $period): string
    {
        return Str::ucfirst(Carbon::createFromFormat('!Y-m', $period)->translatedFormat('F Y'));
    }

    /**
     * The months worth offering in a select, newest first: from the oldest one with expenses (or a year
     * back) to two months ahead.
     *
     * @return array<string, string> period => label
     */
    public static function options(): array
    {
        $last = self::shift(max(self::current(), (string) Expense::max('period')), 2);
        $first = min(self::shift(self::current(), -12), Expense::min('period') ?? self::current());

        $options = [];
        for ($period = $last; $period >= $first; $period = self::shift($period, -1)) {
            $options[$period] = self::label($period);
        }

        return $options;
    }
}
