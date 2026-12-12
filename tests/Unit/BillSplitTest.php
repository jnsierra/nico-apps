<?php

namespace Tests\Unit;

use App\Modules\Dining\Support\BillSplit;
use PHPUnit\Framework\TestCase;

class BillSplitTest extends TestCase
{
    private static function diner(bool $pays = true, int $seats = 100): array
    {
        return ['pays' => $pays, 'seats' => $seats];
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
            ['payer' => 1, 'diner' => 3, 'percent' => 5000],  // the diner has no part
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

            $this->assertSame($total, array_sum(self::due($split)) + $split->unassigned);
            $this->assertGreaterThanOrEqual(0, min(self::due($split)));
            $this->assertContains($split->unassigned, [0, $total]);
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
