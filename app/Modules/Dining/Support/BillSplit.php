<?php

namespace App\Modules\Dining\Support;

use App\Support\Allocation;

/**
 * Who pays how much of a restaurant bill. Pure arithmetic on integers: no database, no floats.
 *
 * Three steps; only the first depends on the kind of bill.
 *
 * 1. Each diner's own part.
 *    - Even ("Americano"): a diner pays a fixed amount or by seats ("cupos"); what the fixed amounts
 *      leave of the bill is divided among the seats.
 *    - Itemized: the sum of their items (an item of several is split in equal parts), plus an equal
 *      part of what is common (taxes, service, tip) for those who pay.
 * 2. Diners who do not pay. Their part goes to whoever was chosen to pay for them (covers), and what
 *    nobody took, to everybody who pays (by seats, or in equal parts on an itemized bill). On an even
 *    bill, a guest nobody was chosen for has no part at all: the bill is divided among the others.
 * 3. Covers between diners who pay: "X pays a percentage of Y's part", always read against Y's own
 *    part of step 1, never chained.
 *
 * What cannot be handed to anybody stays in $unassigned (negative: more was handed out than the bill).
 * A bill in whole pesos is divided in whole pesos.
 */
final class BillSplit
{
    /** Stands for "everybody who pays" where a payer id is expected. */
    public const EVERYBODY = 0;

    /**
     * @param  array<int, array{pays: bool, seats: int, fixed: bool, items: int, common: int, own: int, covered: int, covering: int, due: int, gives: list<array{diner: int, percent: ?int, cents: int}>, gets: list<array{payer: int, percent: ?int, cents: int}>}>  $rows
     *                                                                                                                                                                                                                                                                       diner id => how their own part is made up (seats counted in hundredths, or fixed; items and common on an itemized bill), what others take from it, what they take from others, and what they hand over in the end. percent null = their share of a guest nobody in particular pays for
     * @param  int  $seats  seats counted in all, in hundredths
     * @param  int  $pool  cents divided among those seats
     * @param  int  $unassigned  cents of the bill nobody pays (negative: handed out beyond the bill)
     */
    private function __construct(
        public readonly int $total,
        public readonly array $rows,
        public readonly int $seats,
        public readonly int $pool,
        public readonly int $unassigned,
    ) {}

    /**
     * @param  array<int, array{pays: bool, seats: int, fixed?: ?int, order?: int}>  $diners  id => pays?, seats in hundredths, fixed amount in cents (null = by seats); in display order
     * @param  list<array{payer: int, diner: int, percent: int}>  $covers  percent in hundredths (5000 = 50 %)
     * @param  list<array{cents: int, common: bool, diners: list<int>}>|null  $items  the invoice line by line; null = an even bill
     * @param  int  $tip  on an itemized bill, the part of $total that is tip: common to those who pay
     */
    public static function compute(int $total, array $diners, array $covers = [], ?array $items = null, int $tip = 0): self
    {
        $order = [];
        foreach (array_keys($diners) as $position => $id) {
            $order[$id] = $diners[$id]['order'] ?? $position;
        }

        $payers = array_keys(array_filter($diners, fn (array $diner): bool => $diner['pays']));
        $sponsors = self::sponsors($covers, $diners);

        $amounts = [$total, $tip, ...array_map(fn (array $diner): int => $diner['fixed'] ?? 0, $diners), ...array_column($items ?? [], 'cents')];
        // Nobody splits a restaurant bill to the cent when nothing on it has cents.
        $unit = array_filter($amounts, fn (int $cents): bool => $cents % 100 !== 0) ? 1 : 100;
        $divide = fn (int $cents, array $weights, array $weightOrder): array => array_map(
            fn (int $part): int => $part * $unit,
            Allocation::byWeight(intdiv($cents, $unit), $weights, $weightOrder),
        );

        $rows = [];
        foreach ($diners as $id => $diner) {
            $rows[$id] = [
                'pays' => $diner['pays'], 'seats' => 0, 'fixed' => false, 'items' => 0, 'common' => 0,
                'own' => 0, 'covered' => 0, 'covering' => 0, 'due' => 0, 'gives' => [], 'gets' => [],
            ];
        }

        // --- 1. Each diner's own part ---------------------------------------------------------
        $seats = $pool = 0;
        if ($items === null) {
            // A guest counts only when somebody in particular pays for them.
            $counted = array_filter($diners, fn (array $diner, int $id): bool => $diner['pays'] || isset($sponsors[$id]), ARRAY_FILTER_USE_BOTH);
            $weights = [];
            $fixed = 0;
            foreach ($counted as $id => $diner) {
                if (($diner['fixed'] ?? null) !== null) {
                    $rows[$id]['fixed'] = true;
                    $rows[$id]['own'] = max(0, $diner['fixed']);
                    $fixed += $rows[$id]['own'];
                } elseif ($diner['seats'] > 0) {
                    $weights[$id] = $rows[$id]['seats'] = $diner['seats'];
                }
            }

            $seats = array_sum($weights);
            $pool = $weights === [] ? 0 : max(0, $total - $fixed);
            foreach ($weights === [] ? [] : $divide($pool, $weights, $order) as $id => $cents) {
                $rows[$id]['own'] = $cents;
            }

            // Whoever pays by seats takes what nobody in particular pays of a guest, by seats too.
            $everybody = array_intersect_key($weights, array_flip($payers));
        } else {
            foreach ($items as $item) {
                $owners = array_values(array_unique(array_filter($item['diners'], fn (int $id): bool => isset($diners[$id]))));
                $key = $item['common'] ? 'common' : 'items';
                $among = $item['common'] ? $payers : $owners;

                foreach ($among === [] ? [] : $divide($item['cents'], array_fill_keys($among, 1), $order) as $id => $cents) {
                    $rows[$id][$key] += $cents;
                }
            }
            foreach ($payers === [] ? [] : $divide($tip, array_fill_keys($payers, 1), $order) as $id => $cents) {
                $rows[$id]['common'] += $cents;
            }
            foreach ($rows as $id => $row) {
                $rows[$id]['own'] = $row['items'] + $row['common'];
            }

            $everybody = array_fill_keys($payers, 1);
        }

        // --- 2 and 3. Parts that somebody else pays --------------------------------------------
        foreach ($rows as $dinerId => $row) {
            $percents = $sponsors[$dinerId] ?? [];
            $kept = 10000 - array_sum($percents);
            $guest = ! $row['pays'];

            if ($row['own'] === 0 || (! $guest && $percents === [])) {
                continue;
            }

            // Listed last, so a peso that cannot be divided goes to whoever covers before it goes back.
            $parts = $divide($row['own'], $percents + ($kept > 0 ? [-1 => $kept] : []), array_flip([...array_keys($percents), -1]));

            foreach ($percents as $payerId => $percent) {
                $rows[$dinerId]['covered'] += $parts[$payerId];
                $rows[$dinerId]['gets'][] = ['payer' => $payerId, 'percent' => $percent, 'cents' => $parts[$payerId]];
                $rows[$payerId]['covering'] += $parts[$payerId];
                $rows[$payerId]['gives'][] = ['diner' => $dinerId, 'percent' => $percent, 'cents' => $parts[$payerId]];
            }

            // What nobody in particular took of a guest's part is everybody's. (A payer keeps theirs.)
            $rest = $parts[-1] ?? 0;
            if ($guest && $rest > 0 && $everybody !== []) {
                $rows[$dinerId]['covered'] += $rest;
                $rows[$dinerId]['gets'][] = ['payer' => self::EVERYBODY, 'percent' => null, 'cents' => $rest];
                foreach ($divide($rest, $everybody, $order) as $payerId => $cents) {
                    if ($cents > 0) {
                        $rows[$payerId]['covering'] += $cents;
                        $rows[$payerId]['gives'][] = ['diner' => $dinerId, 'percent' => null, 'cents' => $cents];
                    }
                }
            }
        }

        foreach ($rows as $id => $row) {
            $rows[$id]['due'] = $row['pays'] ? $row['own'] - $row['covered'] + $row['covering'] : 0;
        }

        return new self($total, $rows, $seats, $pool, $total - array_sum(array_column($rows, 'due')));
    }

    /** Value of one seat, for display. Null when nothing is divided by seats. */
    public function perSeat(): ?int
    {
        return $this->seats > 0 ? intdiv($this->pool * 100, $this->seats) : null;
    }

    /** Cents of the bill that were handed to somebody. */
    public function assigned(): int
    {
        return $this->total - $this->unassigned;
    }

    /**
     * Covers that can mean something: the payer pays, nobody covers themselves, and a diner is never
     * covered beyond 100 % (what would go over is dropped, in the given order).
     *
     * @return array<int, array<int, int>> diner id => payer id => percent
     */
    private static function sponsors(array $covers, array $diners): array
    {
        $valid = [];
        foreach ($covers as $cover) {
            ['payer' => $payer, 'diner' => $diner, 'percent' => $percent] = $cover;

            if ($payer === $diner || $percent <= 0 || ! isset($diners[$diner]) || empty($diners[$payer]['pays'])) {
                continue;
            }

            $percent = min($percent, 10000 - array_sum($valid[$diner] ?? []));
            if ($percent > 0) {
                $valid[$diner][$payer] = ($valid[$diner][$payer] ?? 0) + $percent;
            }
        }

        return $valid;
    }
}
