<?php

namespace App\Modules\Trips\Support;

use App\Support\Money;

/**
 * Arithmetic of "a sum handed out among people, some parts typed by hand". Values are integers in
 * hundredths (cents, hundredths of a percent or of a person). Pure: no database, no floats.
 */
final class Split
{
    /**
     * Form values ("1500.50", 20, null, "") to hundredths, dropping empty and zero rows.
     *
     * @param  array<int|string, mixed>|null  $values
     * @return array<int, int>
     */
    public static function parse(?array $values): array
    {
        $parsed = [];
        foreach ($values ?? [] as $id => $value) {
            if (is_numeric($value) && ($scaled = Money::scale($value, 2)) > 0) {
                $parsed[(int) $id] = $scaled;
            }
        }

        return $parsed;
    }

    /** Whoever has the largest part (the first of them on a tie). */
    public static function largest(array $parsed): int
    {
        return (int) array_search(max($parsed), $parsed, true);
    }

    /** Why several payers cannot be saved: what they put in is not the expense. */
    public static function payersMismatch(int $given, int $total, string $currency): string
    {
        return 'Lo que puso cada uno suma '.Money::format($given, $currency).' y el gasto es de '.Money::format($total, $currency).'.';
    }

    /** What is still to hand out (negative = handed out too much). */
    public static function left(int $total, array $parsed): int
    {
        return $total - array_sum($parsed);
    }

    /**
     * Hands what is left of $total to the rows that are still empty, by weight. Rows already typed
     * are kept. With nothing left, or no empty row, returns the values unchanged.
     *
     * @param  array<int, int>  $parsed  id => hundredths already typed
     * @param  array<int, int>  $weights  id => weight of every row that may receive, in display order
     * @return array<int, int>
     */
    public static function spreadRest(int $total, array $parsed, array $weights): array
    {
        $left = self::left($total, $parsed);
        $empty = array_diff_key($weights, $parsed);

        if ($left <= 0 || $empty === []) {
            return $parsed;
        }

        return $parsed + array_filter(Settlement::allocate($left, $empty, array_flip(array_keys($weights))));
    }

    /**
     * Splits money one person hands over among the people it is owed to. Follows the lines of the
     * settlement where that person pays first, then anybody else who is still owed, each up to what
     * they are owed (somebody with a link is owed through whoever pays for them). What nobody is owed stays unassigned.
     *
     * @return array<int, int> receiver id => cents
     */
    public static function amongCreditors(int $cents, int $from, Settlement $settlement): array
    {
        $open = $settlement->groupedBalance();
        unset($open[$from]);
        $given = [];

        $give = function (int $to, int $limit) use (&$cents, &$given, &$open): void {
            $part = min($cents, $limit, max(0, $open[$to] ?? 0));
            if ($part > 0) {
                $given[$to] = ($given[$to] ?? 0) + $part;
                $open[$to] -= $part;
                $cents -= $part;
            }
        };

        foreach ([...$settlement->fixed, ...$settlement->transfers] as $line) {
            if ($line['from'] === $from) {
                // A fixed line may agree on more than the receiver's balance: honour the agreement.
                $open[$line['to']] = max($open[$line['to']] ?? 0, $line['cents']);
                $give($line['to'], $line['cents']);
            }
        }

        arsort($open);
        foreach ($open as $to => $owed) {
            $give($to, $owed);
        }

        return $given;
    }
}
