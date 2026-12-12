<?php

namespace App\Support;

/**
 * Dividing a sum among people by weight, on integers. Shared by every module that hands money out
 * (trips, restaurant bills, budget): there is one allocator, so the parts always add up the same way.
 */
final class Allocation
{
    /**
     * Splits $cents by weight. Each part is rounded down and the cents left over go to the largest
     * remainders (ties: the given order), so the parts always add up to $cents.
     *
     * @param  array<int, int>  $weights  id => weight in hundredths
     * @param  array<int, int>  $order  id => position
     * @return array<int, int> id => cents
     */
    public static function byWeight(int $cents, array $weights, array $order = []): array
    {
        $totalWeight = array_sum($weights);

        if ($totalWeight <= 0) {
            // Nobody has weight: split evenly rather than lose the money.
            $weights = array_fill_keys(array_keys($weights), 1);
            $totalWeight = count($weights);
        }

        if ($totalWeight === 0) {
            return [];
        }

        // Exact amounts arrive as weights (their cents): when they already add up, they are the answer.
        if ($totalWeight === $cents) {
            return $weights;
        }

        // Weights can be as large as amounts of money: reduce them so cents × weight stays in 64 bits.
        $divisor = array_reduce($weights, fn (int $carry, int $w): int => self::gcd($carry, $w), 0) ?: 1;
        $weights = array_map(fn (int $w): int => intdiv($w, $divisor), $weights);
        $totalWeight = intdiv($totalWeight, $divisor);

        $parts = $remainders = [];
        foreach ($weights as $id => $weight) {
            $parts[$id] = intdiv($cents * $weight, $totalWeight);
            $remainders[$id] = ($cents * $weight) % $totalWeight;
        }

        $ids = array_keys($weights);
        usort($ids, fn (int $a, int $b): int => [$remainders[$b], $order[$a] ?? 0, $a] <=> [$remainders[$a], $order[$b] ?? 0, $b]);

        for ($left = $cents - array_sum($parts), $i = 0; $left > 0; $left--, $i++) {
            $parts[$ids[$i % count($ids)]]++;
        }

        return $parts;
    }

    private static function gcd(int $a, int $b): int
    {
        while ($b !== 0) {
            [$a, $b] = [$b, $a % $b];
        }

        return $a;
    }
}
