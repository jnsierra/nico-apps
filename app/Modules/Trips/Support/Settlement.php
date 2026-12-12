<?php

namespace App\Modules\Trips\Support;

/**
 * Who owes whom in a trip. Pure arithmetic on integer cents: no database, no floats.
 *
 * - Every expense is split by weight among its participants (the whole trip, unless the expense
 *   names its own). Expenses that share the same split are added up first and divided once, which is
 *   what the spreadsheet did (total × weight ÷ total weight) and keeps rounding to a single cent.
 * - balance = paid − share + payments sent − payments received. Positive: the others owe them.
 * - Transfers: debtors against creditors, in order. "Me" goes first, then the largest amount.
 * - Transfers fixed by hand are taken as given; the automatic ones settle whatever they leave open.
 */
final class Settlement
{
    /**
     * @param  array<int, int>  $paid  participant id => cents paid in expenses
     * @param  array<int, int>  $share  participant id => cents of expenses that are theirs
     * @param  array<int, int>  $sent  participant id => cents paid to other participants
     * @param  array<int, int>  $received  participant id => cents received from other participants
     * @param  array<int, int>  $balance  participant id => cents (positive = is owed)
     * @param  list<array{from: int, to: int, cents: int}>  $transfers  the automatic ones
     * @param  list<array{id: int|null, from: int, to: int, cents: int}>  $fixed  the ones fixed by hand
     */
    private function __construct(
        public readonly int $total,
        public readonly array $paid,
        public readonly array $share,
        public readonly array $sent,
        public readonly array $received,
        public readonly array $balance,
        public readonly array $transfers,
        public readonly array $fixed = [],
    ) {}

    /** Everything still to be paid: fixed and automatic transfers together. */
    public function pendingCents(): int
    {
        return array_sum(array_column($this->fixed, 'cents')) + array_sum(array_column($this->transfers, 'cents'));
    }

    /**
     * @param  array<int, array{weight: int, is_me?: bool, order?: int}>  $participants  by id; weight in hundredths
     * @param  iterable<array{paid_by: int, cents: int, shares?: array<int, int>|null}>  $expenses  shares: id => weight
     *                                                                                              in hundredths, null = everybody by trip weight
     * @param  iterable<array{from: int, to: int, cents: int}>  $payments
     * @param  iterable<array{id?: int|null, from: int, to: int, cents: int}>  $fixed  transfers agreed by hand, not paid yet
     */
    public static function compute(array $participants, iterable $expenses, iterable $payments = [], iterable $fixed = []): self
    {
        $zero = array_fill_keys(array_keys($participants), 0);
        $paid = $share = $sent = $received = $zero;
        $total = 0;

        $tripWeights = array_map(fn (array $p): int => $p['weight'], $participants);
        $order = array_map(fn (array $p): int => $p['order'] ?? 0, $participants);

        /** @var array<string, array{weights: array<int, int>, cents: int}> $groups */
        $groups = [];

        foreach ($expenses as $expense) {
            $total += $expense['cents'];
            $paid[$expense['paid_by']] = ($paid[$expense['paid_by']] ?? 0) + $expense['cents'];

            $weights = array_filter($expense['shares'] ?? [], fn (int $w): bool => $w > 0) ?: $tripWeights;
            ksort($weights);
            $key = json_encode($weights);

            $groups[$key] ??= ['weights' => $weights, 'cents' => 0];
            $groups[$key]['cents'] += $expense['cents'];
        }

        foreach ($groups as $group) {
            foreach (self::allocate($group['cents'], $group['weights'], $order) as $id => $cents) {
                $share[$id] = ($share[$id] ?? 0) + $cents;
            }
        }

        foreach ($payments as $payment) {
            $sent[$payment['from']] = ($sent[$payment['from']] ?? 0) + $payment['cents'];
            $received[$payment['to']] = ($received[$payment['to']] ?? 0) + $payment['cents'];
        }

        $balance = [];
        foreach (array_keys($paid + $share + $sent + $received) as $id) {
            $balance[$id] = ($paid[$id] ?? 0) - ($share[$id] ?? 0) + ($sent[$id] ?? 0) - ($received[$id] ?? 0);
        }

        // A fixed transfer does not change anybody's balance (no money moved yet). It only takes its
        // amount out of what is left to distribute: as if paid, for the purpose of suggesting the rest.
        $open = $balance;
        $kept = [];
        foreach ($fixed as $transfer) {
            if ($transfer['cents'] <= 0 || $transfer['from'] === $transfer['to'] || ! isset($open[$transfer['from']], $open[$transfer['to']])) {
                continue;
            }

            $open[$transfer['from']] += $transfer['cents'];
            $open[$transfer['to']] -= $transfer['cents'];
            $kept[] = ['id' => $transfer['id'] ?? null, 'from' => $transfer['from'], 'to' => $transfer['to'], 'cents' => $transfer['cents']];
        }

        return new self($total, $paid, $share, $sent, $received, $balance, self::transfers($open, $participants), $kept);
    }

    /**
     * Splits $cents by weight. Each part is rounded down and the cents left over go to the largest
     * remainders (ties: participant order), so the parts always add up to $cents.
     *
     * @param  array<int, int>  $weights  id => weight in hundredths
     * @param  array<int, int>  $order  id => position
     * @return array<int, int> id => cents
     */
    public static function allocate(int $cents, array $weights, array $order = []): array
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

    /**
     * @param  array<int, int>  $balance
     * @param  array<int, array{weight: int, is_me?: bool, order?: int}>  $participants
     * @return list<array{from: int, to: int, cents: int}>
     */
    private static function transfers(array $balance, array $participants): array
    {
        $sorted = function (array $amounts) use ($participants): array {
            $ids = array_keys($amounts);
            // "Me" first, then the largest amount, then the order of the participants.
            $key = fn (int $id): array => [empty($participants[$id]['is_me']), -$amounts[$id], $participants[$id]['order'] ?? 0, $id];
            usort($ids, fn (int $a, int $b): int => $key($a) <=> $key($b));

            return array_map(fn (int $id): array => ['id' => $id, 'cents' => $amounts[$id]], $ids);
        };

        $debtors = $sorted(array_map(fn (int $c): int => -$c, array_filter($balance, fn (int $c): bool => $c < 0)));
        $creditors = $sorted(array_filter($balance, fn (int $c): bool => $c > 0));

        $transfers = [];
        for ($d = 0, $c = 0; $d < count($debtors) && $c < count($creditors);) {
            $cents = min($debtors[$d]['cents'], $creditors[$c]['cents']);
            $transfers[] = ['from' => $debtors[$d]['id'], 'to' => $creditors[$c]['id'], 'cents' => $cents];

            if (($debtors[$d]['cents'] -= $cents) === 0) {
                $d++;
            }
            if (($creditors[$c]['cents'] -= $cents) === 0) {
                $c++;
            }
        }

        return $transfers;
    }
}
