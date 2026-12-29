<?php

namespace App\Modules\Crossings\Support;

/**
 * Who pays whom once several events are added up. Pure arithmetic on integer cents: no database.
 *
 * The aim is that whoever owes makes a single transfer to a single person:
 * - Whoever has chosen whom to pay gives that person everything they owe. If it is more than that
 *   person was owed, they pass the rest on.
 * - Everybody else, largest debt first, pays whoever is owed closest to that amount and no less. Only
 *   when nobody is owed that much is a debt split, starting with who is owed the most.
 */
final class CrossingPlan
{
    /**
     * @param  array<int, int>  $balance  person id => cents (positive = is owed); they add up to zero
     * @param  array<int, int>  $choices  person id => whom they pay
     * @return list<array{from: int, to: int, cents: int, chosen: bool}>
     */
    public static function transfers(array $balance, array $choices = []): array
    {
        $transfers = [];
        $choices = array_filter($choices, fn (int $to, int $from): bool => $to !== $from && isset($balance[$from], $balance[$to]), ARRAY_FILTER_USE_BOTH);

        // Each choice is used once, so a circle of choices ends. Somebody who is still to be paid by
        // another choice waits: what they receive changes what they have to pass on.
        while ($ready = array_filter($choices, fn (int $to, int $from): bool => $balance[$from] < 0, ARRAY_FILTER_USE_BOTH)) {
            $first = array_diff_key($ready, array_flip($ready)) ?: $ready;
            $from = array_key_first($first);
            $to = $first[$from];

            $transfers[] = ['from' => $from, 'to' => $to, 'cents' => -$balance[$from], 'chosen' => true];
            $balance[$to] += $balance[$from];
            $balance[$from] = 0;
            unset($choices[$from]);
        }

        $debts = array_map(fn (int $cents): int => -$cents, array_filter($balance, fn (int $cents): bool => $cents < 0));
        $credits = array_filter($balance, fn (int $cents): bool => $cents > 0);
        // Ties keep the order they came in: the result is the same on every load.
        arsort($debts);

        foreach ($debts as $from => $owed) {
            while ($owed > 0 && $credits !== []) {
                $enough = array_filter($credits, fn (int $cents): bool => $cents >= $owed);
                $to = $enough ? array_search(min($enough), $enough, true) : array_search(max($credits), $credits, true);
                $cents = min($owed, $credits[$to]);

                $transfers[] = ['from' => $from, 'to' => $to, 'cents' => $cents, 'chosen' => false];
                $owed -= $cents;
                if (($credits[$to] -= $cents) === 0) {
                    unset($credits[$to]);
                }
            }
        }

        return $transfers;
    }
}
