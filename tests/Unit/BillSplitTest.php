<?php

namespace Tests\Unit;

use App\Modules\Dining\Support\BillSplit;
use PHPUnit\Framework\TestCase;

class BillSplitTest extends TestCase
{
    private static function diner(bool $pays = true, int $seats = 100, ?int $fixed = null): array
    {
        return ['pays' => $pays, 'seats' => $seats, 'fixed' => $fixed];
    }

    private static function item(int $cents, array $diners, bool $common = false): array
    {
        return ['cents' => $cents, 'common' => $common, 'diners' => $diners];
    }

    private static function due(BillSplit $split): array
    {
        return array_map(fn (array $row): int => $row['due'], $split->rows);
    }

    public function test_the_bill_is_divided_among_the_seats_of_those_who_pay(): void
    {
        // Four at the table, 3 does not pay, 1 pays for two.
        $split = BillSplit::compute(40000000, [1 => self::diner(seats: 200), 2 => self::diner(), 3 => self::diner(false), 4 => self::diner()]);

        $this->assertSame([1 => 20000000, 2 => 10000000, 3 => 0, 4 => 10000000], self::due($split));
        $this->assertSame(400, $split->seats);
        $this->assertSame(10000000, $split->perSeat());
        $this->assertSame(0, $split->unassigned);
    }

    public function test_the_seats_of_somebody_who_does_not_pay_do_not_count(): void
    {
        $split = BillSplit::compute(30000000, [1 => self::diner(), 2 => self::diner(false, 500), 3 => self::diner()]);

        $this->assertSame([1 => 15000000, 2 => 0, 3 => 15000000], self::due($split));
    }

    public function test_a_payer_takes_their_seat_and_a_percentage_of_somebody_elses(): void
    {
        // 1 pays their own and half of 2's.
        $split = BillSplit::compute(30000000, [1 => self::diner(), 2 => self::diner(), 3 => self::diner()], [
            ['payer' => 1, 'diner' => 2, 'percent' => 5000],
        ]);

        $this->assertSame([1 => 15000000, 2 => 5000000, 3 => 10000000], self::due($split));
        $this->assertSame([['diner' => 2, 'percent' => 5000, 'cents' => 5000000]], $split->rows[1]['gives']);
        $this->assertSame([['payer' => 1, 'percent' => 5000, 'cents' => 5000000]], $split->rows[2]['gets']);
        $this->assertSame(10000000, $split->rows[2]['own']);
    }

    public function test_two_people_can_share_one_diners_part_and_leave_them_at_zero(): void
    {
        $split = BillSplit::compute(30000000, [1 => self::diner(), 2 => self::diner(), 3 => self::diner()], [
            ['payer' => 1, 'diner' => 3, 'percent' => 5000],
            ['payer' => 2, 'diner' => 3, 'percent' => 5000],
        ]);

        $this->assertSame([1 => 15000000, 2 => 15000000, 3 => 0], self::due($split));
    }

    public function test_covers_are_read_against_the_part_by_seats_not_chained(): void
    {
        // 1 covers all of 2, and 2 covers all of 3: 2 still pays 3's part.
        $split = BillSplit::compute(30000000, [1 => self::diner(), 2 => self::diner(), 3 => self::diner()], [
            ['payer' => 1, 'diner' => 2, 'percent' => 10000],
            ['payer' => 2, 'diner' => 3, 'percent' => 10000],
        ]);

        $this->assertSame([1 => 20000000, 2 => 10000000, 3 => 0], self::due($split));
    }

    public function test_a_payer_without_a_seat_can_still_cover_somebody(): void
    {
        $split = BillSplit::compute(20000000, [1 => self::diner(seats: 0), 2 => self::diner(), 3 => self::diner()], [
            ['payer' => 1, 'diner' => 2, 'percent' => 10000],
        ]);

        $this->assertSame([1 => 10000000, 2 => 0, 3 => 10000000], self::due($split));
    }

    public function test_covers_that_mean_nothing_are_ignored(): void
    {
        $diners = [1 => self::diner(), 2 => self::diner(), 3 => self::diner(false)];
        $split = BillSplit::compute(20000000, $diners, [
            ['payer' => 1, 'diner' => 1, 'percent' => 5000],  // themselves
            ['payer' => 3, 'diner' => 1, 'percent' => 5000],  // the payer does not pay
            ['payer' => 2, 'diner' => 9, 'percent' => 5000],  // not at the table
            ['payer' => 1, 'diner' => 2, 'percent' => 0],
        ]);

        $this->assertSame([1 => 10000000, 2 => 10000000, 3 => 0], self::due($split));
    }

    public function test_nobody_is_covered_beyond_one_hundred_percent(): void
    {
        $split = BillSplit::compute(30000000, [1 => self::diner(), 2 => self::diner(), 3 => self::diner()], [
            ['payer' => 1, 'diner' => 3, 'percent' => 7000],
            ['payer' => 2, 'diner' => 3, 'percent' => 7000],
        ]);

        $this->assertSame([1 => 17000000, 2 => 13000000, 3 => 0], self::due($split));
    }

    public function test_a_bill_in_whole_pesos_is_divided_in_whole_pesos_and_adds_up(): void
    {
        // $ 100.000 among three, one of them covered by thirds.
        $split = BillSplit::compute(10000000, [1 => self::diner(), 2 => self::diner(), 3 => self::diner()], [
            ['payer' => 1, 'diner' => 3, 'percent' => 3333],
            ['payer' => 2, 'diner' => 3, 'percent' => 3333],
        ]);

        $this->assertSame(10000000, array_sum(self::due($split)));
        foreach (self::due($split) as $cents) {
            $this->assertSame(0, $cents % 100);
        }
        $this->assertSame([1 => 3333400, 2 => 3333300, 3 => 3333300], array_map(fn (array $row): int => $row['own'], $split->rows));
    }

    public function test_a_bill_with_cents_is_divided_to_the_cent(): void
    {
        $split = BillSplit::compute(10001, [1 => self::diner(), 2 => self::diner(), 3 => self::diner()]);

        $this->assertSame([1 => 3334, 2 => 3334, 3 => 3333], self::due($split));
    }

    public function test_every_split_adds_up_to_the_bill(): void
    {
        mt_srand(7);

        for ($i = 0; $i < 300; $i++) {
            $diners = $covers = [];
            for ($id = 1, $n = mt_rand(1, 7); $id <= $n; $id++) {
                $diners[$id] = self::diner(mt_rand(0, 3) > 0, mt_rand(0, 6) * 50);
            }
            for ($c = mt_rand(0, 8); $c > 0; $c--) {
                $covers[] = ['payer' => mt_rand(1, $n), 'diner' => mt_rand(1, $n), 'percent' => mt_rand(0, 10000)];
            }

            $total = mt_rand(1, 90000000);
            $split = BillSplit::compute($total, $diners, $covers);

            self::assertConsistent($split);
            // With somebody paying by seats and no fixed amounts, an even bill always adds up.
            if (array_filter($diners, fn (array $d): bool => $d['pays'] && $d['seats'] > 0)) {
                $this->assertSame(0, $split->unassigned);
            }
        }
    }

    /** What must hold for any bill, whatever its kind. */
    private static function assertConsistent(BillSplit $split): void
    {
        self::assertSame($split->total, array_sum(self::due($split)) + $split->unassigned);
        self::assertSame($split->total - $split->unassigned, $split->assigned());
        self::assertGreaterThanOrEqual(0, min(self::due($split)));
        // Every peso somebody takes over is a peso taken off somebody else.
        self::assertSame(array_sum(array_column($split->rows, 'covering')), array_sum(array_column($split->rows, 'covered')));

        foreach ($split->rows as $row) {
            self::assertLessThanOrEqual($row['own'], $row['covered']);
            self::assertSame(array_sum(array_column($row['gives'], 'cents')), $row['covering']);
            self::assertSame(array_sum(array_column($row['gets'], 'cents')), $row['covered']);
            if (! $row['pays']) {
                self::assertSame(0, $row['due']);
            }
        }
    }

    // --- Fixed amounts ----------------------------------------------------------------------

    public function test_one_diner_pays_a_fixed_amount_and_the_rest_is_divided_by_seats(): void
    {
        // $ 705.000 among five: one puts exactly $ 125.000, the other four $ 145.000 each.
        $diners = [1 => self::diner(), 2 => self::diner(), 3 => self::diner(), 4 => self::diner(), 5 => self::diner(fixed: 12500000)];
        $split = BillSplit::compute(70500000, $diners);

        $this->assertSame([1 => 14500000, 2 => 14500000, 3 => 14500000, 4 => 14500000, 5 => 12500000], self::due($split));
        $this->assertSame([400, 58000000, 14500000, 0], [$split->seats, $split->pool, $split->perSeat(), $split->unassigned]);
        $this->assertTrue($split->rows[5]['fixed']);
        $this->assertFalse($split->rows[1]['fixed']);
    }

    public function test_a_fixed_amount_can_be_more_than_a_seat_and_seats_can_differ(): void
    {
        $split = BillSplit::compute(60000000, [1 => self::diner(fixed: 30000000), 2 => self::diner(seats: 200), 3 => self::diner()]);

        $this->assertSame([1 => 30000000, 2 => 20000000, 3 => 10000000], self::due($split));
    }

    public function test_when_everybody_has_a_fixed_amount_the_bill_may_not_add_up(): void
    {
        $five = fn (int $last): array => [1 => self::diner(fixed: 14500000), 2 => self::diner(fixed: 14500000), 3 => self::diner(fixed: 14500000), 4 => self::diner(fixed: 14500000), 5 => self::diner(fixed: $last)];

        $this->assertSame(0, BillSplit::compute(70500000, $five(12500000))->unassigned);
        // $ 5.000 short, then $ 5.000 over: said, not fixed up.
        $short = BillSplit::compute(70500000, $five(12000000));
        $this->assertSame([500000, 70000000, null], [$short->unassigned, $short->assigned(), $short->perSeat()]);
        $over = BillSplit::compute(70500000, $five(13000000));
        $this->assertSame(-500000, $over->unassigned);
        $this->assertSame(13000000, $over->rows[5]['due']);
    }

    public function test_fixed_amounts_beyond_the_bill_leave_nothing_for_the_seats(): void
    {
        $split = BillSplit::compute(10000000, [1 => self::diner(fixed: 12000000), 2 => self::diner()]);

        $this->assertSame([1 => 12000000, 2 => 0], self::due($split));
        $this->assertSame(-2000000, $split->unassigned);
    }

    public function test_a_fixed_part_can_be_covered_by_somebody_else(): void
    {
        $split = BillSplit::compute(30000000, [1 => self::diner(), 2 => self::diner(), 3 => self::diner(fixed: 8000000)], [
            ['payer' => 1, 'diner' => 3, 'percent' => 5000],
        ]);

        $this->assertSame([1 => 15000000, 2 => 11000000, 3 => 4000000], self::due($split));
    }

    // --- Diners who do not pay --------------------------------------------------------------

    public function test_a_guest_somebody_pays_for_has_a_part_and_it_goes_to_them(): void
    {
        // Four at the table, 4 is a guest of 1: the same as 1 having two seats.
        $diners = [1 => self::diner(), 2 => self::diner(), 3 => self::diner(), 4 => self::diner(false)];
        $split = BillSplit::compute(40000000, $diners, [['payer' => 1, 'diner' => 4, 'percent' => 10000]]);

        $this->assertSame([1 => 20000000, 2 => 10000000, 3 => 10000000, 4 => 0], self::due($split));
        $this->assertSame([10000000, 10000000], [$split->rows[4]['own'], $split->rows[4]['covered']]);
        $this->assertSame([['diner' => 4, 'percent' => 10000, 'cents' => 10000000]], $split->rows[1]['gives']);
        $this->assertSame(10000000, $split->perSeat());
        self::assertConsistent($split);
    }

    public function test_a_guest_can_be_paid_by_several_and_what_is_left_goes_to_everybody(): void
    {
        $diners = [1 => self::diner(), 2 => self::diner(), 3 => self::diner(), 4 => self::diner(false)];

        // Half each between 1 and 2.
        $split = BillSplit::compute(40000000, $diners, [['payer' => 1, 'diner' => 4, 'percent' => 5000], ['payer' => 2, 'diner' => 4, 'percent' => 5000]]);
        $this->assertSame([1 => 15000000, 2 => 15000000, 3 => 10000000, 4 => 0], self::due($split));

        // 1 takes 40 %: the other 60 % ($ 60.000) is split among the three who pay.
        $split = BillSplit::compute(40000000, $diners, [['payer' => 1, 'diner' => 4, 'percent' => 4000]]);
        $this->assertSame([1 => 16000000, 2 => 12000000, 3 => 12000000, 4 => 0], self::due($split));
        $this->assertSame(
            [['payer' => 1, 'percent' => 4000, 'cents' => 4000000], ['payer' => BillSplit::EVERYBODY, 'percent' => null, 'cents' => 6000000]],
            $split->rows[4]['gets'],
        );
        $this->assertSame([['diner' => 4, 'percent' => null, 'cents' => 2000000]], $split->rows[2]['gives']);
        self::assertConsistent($split);
    }

    public function test_a_guest_with_a_fixed_amount_is_exactly_that_for_whoever_pays_for_them(): void
    {
        // The guest had $ 50.000; 2 pays for them. The other $ 250.000 are split between the two seats.
        $split = BillSplit::compute(30000000, [1 => self::diner(), 2 => self::diner(), 3 => self::diner(false, fixed: 5000000)], [
            ['payer' => 2, 'diner' => 3, 'percent' => 10000],
        ]);

        $this->assertSame([1 => 12500000, 2 => 17500000, 3 => 0], self::due($split));
    }

    public function test_a_fixed_amount_is_exact_even_with_a_guest_at_the_table(): void
    {
        // Whoever pays by seats takes the guest; the fixed amount stays as typed.
        $split = BillSplit::compute(30000000, [1 => self::diner(), 2 => self::diner(fixed: 8000000), 3 => self::diner(false)], [
            ['payer' => 1, 'diner' => 3, 'percent' => 5000],
        ]);

        $this->assertSame(8000000, $split->rows[2]['due']);
        $this->assertSame(22000000, $split->rows[1]['due']);
        $this->assertSame(0, $split->unassigned);
    }

    // --- Itemized bills ---------------------------------------------------------------------

    public function test_an_itemized_bill_gives_each_one_their_items_and_an_equal_part_of_what_is_common(): void
    {
        // Three dishes, a starter between 1 and 2, $ 24.000 of tax and $ 30.000 of tip.
        $diners = [1 => self::diner(), 2 => self::diner(), 3 => self::diner()];
        $items = [
            self::item(5000000, [1]), self::item(4000000, [2]), self::item(6000000, [3]),
            self::item(3000000, [1, 2]), self::item(2400000, [], true),
        ];
        $split = BillSplit::compute(23400000, $diners, [], $items, 3000000);

        $this->assertSame([1 => 8300000, 2 => 7300000, 3 => 7800000], self::due($split));
        $this->assertSame([6500000, 1800000], [$split->rows[1]['items'], $split->rows[1]['common']]);
        $this->assertSame([0, null], [$split->unassigned, $split->perSeat()]);
        self::assertConsistent($split);
    }

    public function test_an_itemized_bill_says_how_much_is_not_registered_or_belongs_to_nobody(): void
    {
        $diners = [1 => self::diner(), 2 => self::diner()];

        // The invoice says $ 100.000 and only $ 90.000 of items were typed.
        $this->assertSame(1000000, BillSplit::compute(10000000, $diners, [], [self::item(5000000, [1]), self::item(4000000, [2])])->unassigned);
        // An item nobody owns, or of somebody who is not at the table, is not handed out.
        $this->assertSame(4000000, BillSplit::compute(9000000, $diners, [], [self::item(5000000, [1]), self::item(4000000, [])])->unassigned);
        $this->assertSame(4000000, BillSplit::compute(9000000, $diners, [], [self::item(5000000, [1]), self::item(4000000, [9])])->unassigned);
        // More items than the invoice.
        $this->assertSame(-1000000, BillSplit::compute(8000000, $diners, [], [self::item(5000000, [1]), self::item(4000000, [2])])->unassigned);
    }

    public function test_on_an_itemized_bill_a_guests_items_are_paid_by_the_chosen_ones_or_by_everybody(): void
    {
        // 3 does not pay and had $ 60.000. Common ($ 30.000) is only for the two who pay.
        $diners = [1 => self::diner(), 2 => self::diner(), 3 => self::diner(false)];
        $items = [self::item(5000000, [1]), self::item(4000000, [2]), self::item(6000000, [3]), self::item(3000000, [], true)];

        // Nobody chosen: in equal parts between the two who pay.
        $split = BillSplit::compute(18000000, $diners, [], $items);
        $this->assertSame([1 => 9500000, 2 => 8500000, 3 => 0], self::due($split));
        $this->assertSame([6000000, 0], [$split->rows[3]['items'], $split->rows[3]['common']]);
        self::assertConsistent($split);

        // 2 pays for the guest.
        $split = BillSplit::compute(18000000, $diners, [['payer' => 2, 'diner' => 3, 'percent' => 10000]], $items);
        $this->assertSame([1 => 6500000, 2 => 11500000, 3 => 0], self::due($split));

        // An item shared with the guest: the guest's half follows the same rule.
        $split = BillSplit::compute(4000000, $diners, [['payer' => 1, 'diner' => 3, 'percent' => 10000]], [self::item(4000000, [2, 3])]);
        $this->assertSame([1 => 2000000, 2 => 2000000, 3 => 0], self::due($split));
    }

    public function test_seats_and_fixed_amounts_mean_nothing_on_an_itemized_bill(): void
    {
        $split = BillSplit::compute(9000000, [1 => self::diner(seats: 300), 2 => self::diner(fixed: 100)], [], [self::item(5000000, [1]), self::item(4000000, [2])]);

        $this->assertSame([1 => 5000000, 2 => 4000000], self::due($split));
        $this->assertSame([0, false], [$split->seats, $split->rows[2]['fixed']]);
    }

    public function test_every_bill_of_any_kind_is_consistent(): void
    {
        mt_srand(23);

        for ($i = 0; $i < 400; $i++) {
            $diners = $covers = $items = [];
            for ($id = 1, $n = mt_rand(1, 6); $id <= $n; $id++) {
                $diners[$id] = self::diner(mt_rand(0, 3) > 0, mt_rand(0, 4) * 50, mt_rand(0, 3) ? null : mt_rand(0, 30) * 500000);
            }
            for ($c = mt_rand(0, 6); $c > 0; $c--) {
                $covers[] = ['payer' => mt_rand(1, $n), 'diner' => mt_rand(1, $n), 'percent' => mt_rand(0, 10000)];
            }
            for ($k = mt_rand(0, 6); $k > 0; $k--) {
                $owners = array_values(array_filter(range(1, $n + 1), fn (): bool => mt_rand(0, 2) === 0));
                $items[] = self::item(mt_rand(1, 400) * 50000, $owners, mt_rand(0, 4) === 0);
            }

            $itemized = mt_rand(0, 1) === 1;
            self::assertConsistent(BillSplit::compute(mt_rand(1, 900) * 100000 + (mt_rand(0, 5) ? 0 : 37), $diners, $covers, $itemized ? $items : null, $itemized ? mt_rand(0, 3) * 1000000 : 0));
        }
    }

    public function test_with_nobody_paying_the_whole_bill_is_unassigned(): void
    {
        $split = BillSplit::compute(5000000, [1 => self::diner(false), 2 => self::diner(seats: 0)]);

        $this->assertSame([1 => 0, 2 => 0], self::due($split));
        $this->assertSame(5000000, $split->unassigned);
        $this->assertNull($split->perSeat());
    }
}
