<?php

namespace App\Modules\Dining\Support;

use App\Support\Allocation;

/**
 * Who pays how much of a restaurant bill. Pure arithmetic on integers: no database, no floats.
 *
 * - The bill is divided among the diners who pay, in proportion to their seats ("cupos"). A diner who
 *   does not pay has no part: what they ate is spread over everybody else's seats.
 * - A cover moves a percentage of one diner's part to another payer, on top of that payer's own part.
 *   Covers are read against the part by seats, never against what is left after other covers.
 * - The parts always add up to the bill. A bill in whole pesos is divided in whole pesos.
 */
final class BillSplit
{
    /**
     * @param  array<int, array{seats: int, own: int, covered: int, covering: int, due: int, gives: list<array{diner: int, percent: int, cents: int}>, gets: list<array{payer: int, percent: int, cents: int}>}>  $rows
     *                                                                                                                                                                                                                   diner id => seats counted (hundredths), part by seats, what others take from it, what they take from others, and what they hand over in the end
     * @param  int  $seats  seats counted in all, in hundredths
     * @param  int  $unassigned  cents nobody pays (only when no diner pays)
     */
    private function __construct(
        public readonly int $total,
        public readonly array $rows,
        public readonly int $seats,
        public readonly int $unassigned,
    ) {}

    /**
     * @param  array<int, array{pays: bool, seats: int, order?: int}>  $diners  id => pays?, seats in hundredths
     * @param  list<array{payer: int, diner: int, percent: int}>  $covers  percent in hundredths (5000 = 50 %)
     */
    public static function compute(int $total, array $diners, array $covers = []): self
    {
        $weights = $order = [];
        foreach ($diners as $id => $diner) {
            $order[$id] = $diner['order'] ?? 0;
            if ($diner['pays'] && $diner['seats'] > 0) {
                $weights[$id] = $diner['seats'];
            }
        }

        // Nobody splits a restaurant bill to the cent when the bill itself has none.
        $unit = $total % 100 === 0 ? 100 : 1;
        $scale = fn (array $parts): array => array_map(fn (int $part): int => $part * $unit, $parts);
        $own = $weights === [] ? [] : $scale(Allocation::byWeight(intdiv($total, $unit), $weights, $order));

        $rows = [];
        foreach ($diners as $id => $diner) {
            $rows[$id] = [
                'seats' => $weights[$id] ?? 0, 'own' => $own[$id] ?? 0,
                'covered' => 0, 'covering' => 0, 'due' => 0, 'gives' => [], 'gets' => [],
            ];
        }

        foreach (self::valid($covers, $diners, $own) as $dinerId => $percents) {
            // The diner keeps whatever percentage nobody took. Listed last, so a peso that cannot be
            // divided goes to whoever covers before it goes back to the diner.
            $kept = 10000 - array_sum($percents);
            $parts = $scale(Allocation::byWeight(
                intdiv($own[$dinerId], $unit),
                $percents + ($kept > 0 ? [$dinerId => $kept] : []),
                array_flip([...array_keys($percents), $dinerId]),
            ));

            foreach ($percents as $payerId => $percent) {
                $rows[$dinerId]['covered'] += $parts[$payerId];
                $rows[$dinerId]['gets'][] = ['payer' => $payerId, 'percent' => $percent, 'cents' => $parts[$payerId]];
                $rows[$payerId]['covering'] += $parts[$payerId];
                $rows[$payerId]['gives'][] = ['diner' => $dinerId, 'percent' => $percent, 'cents' => $parts[$payerId]];
            }
        }

        foreach ($rows as $id => $row) {
            $rows[$id]['due'] = $row['own'] - $row['covered'] + $row['covering'];
        }

        return new self($total, $rows, array_sum($weights), $total - array_sum($own));
    }

    /** Value of one seat, for display. Null when nobody pays. */
    public function perSeat(): ?int
    {
        return $this->seats > 0 ? intdiv($this->total * 100, $this->seats) : null;
    }

    /**
     * Covers that mean something: both pay, the diner has a part, nobody covers themselves, and a
     * diner is never covered beyond 100 % (what would go over is dropped, in the given order).
     *
     * @return array<int, array<int, int>> diner id => payer id => percent
     */
    private static function valid(array $covers, array $diners, array $own): array
    {
        $valid = [];
        foreach ($covers as $cover) {
            ['payer' => $payer, 'diner' => $diner, 'percent' => $percent] = $cover;

            if ($payer === $diner || $percent <= 0 || empty($own[$diner]) || empty($diners[$payer]['pays'])) {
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
