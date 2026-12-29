<?php

namespace Tests\Unit;

use App\Modules\Trips\Support\Settlement;
use App\Modules\Trips\Support\Split;
use PHPUnit\Framework\TestCase;

class SplitTest extends TestCase
{
    public function test_form_values_become_hundredths_and_empty_rows_are_dropped(): void
    {
        $this->assertSame([1 => 6000000, 4 => 150], Split::parse([1 => '60000', 2 => null, 3 => '', 4 => 1.5, 5 => 0, 6 => 'x']));
        $this->assertSame([], Split::parse(null));
    }

    public function test_the_rest_goes_to_the_empty_rows_by_weight(): void
    {
        // 100.000: Nicolás puts 60.000; the other 40.000 by people (2,25 · 1,25 · 1,25 · 1,25).
        $weights = [1 => 200, 2 => 225, 3 => 125, 4 => 125, 5 => 125];
        $split = Split::spreadRest(10000000, [1 => 6000000], $weights);

        $this->assertSame([1 => 6000000, 2 => 1500000, 3 => 833334, 4 => 833333, 5 => 833333], $split);
        $this->assertSame(0, Split::left(10000000, $split));
    }

    public function test_nothing_changes_when_there_is_no_rest_or_no_empty_row(): void
    {
        $this->assertSame([1 => 100, 2 => 50], Split::spreadRest(200, [1 => 100, 2 => 50], [1 => 1, 2 => 1]));
        $this->assertSame([1 => 300], Split::spreadRest(200, [1 => 300], [1 => 1, 2 => 1]));
    }

    public function test_exact_amounts_work_as_weights_even_when_they_are_large(): void
    {
        // Same currency: each one gets exactly what was typed.
        $this->assertSame([1 => 150000000000, 2 => 50000000000], Settlement::allocate(200000000000, [1 => 150000000000, 2 => 50000000000]));
        // Another currency: 90 EUR split 60/30, worth 391.545 COP → the same proportion.
        $this->assertSame([1 => 26103000, 2 => 13051500], Settlement::allocate(39154500, [1 => 6000, 2 => 3000]));
    }

    public function test_money_handed_over_follows_the_settlement_and_stops_at_what_is_owed(): void
    {
        $participants = [1 => ['weight' => 100, 'order' => 1], 2 => ['weight' => 100, 'order' => 2], 3 => ['weight' => 100, 'order' => 3]];
        // 1 paid 900 for the three; 2 paid 300 for the three → 1 is owed 500, 2 owes 100, 3 owes 400.
        $settlement = Settlement::compute($participants, [['paid_by' => 1, 'cents' => 90000], ['paid_by' => 2, 'cents' => 30000]]);

        $this->assertSame([1 => 25000], Split::amongCreditors(25000, 3, $settlement));
        // More than is owed to anybody: the extra stays unassigned.
        $this->assertSame([1 => 50000], Split::amongCreditors(70000, 3, $settlement));
    }

    public function test_money_handed_over_is_split_among_several_creditors(): void
    {
        $participants = [1 => ['weight' => 100, 'order' => 1], 2 => ['weight' => 100, 'order' => 2], 3 => ['weight' => 100, 'order' => 3]];
        // 1 paid 600 and 2 paid 300 for the three: 3 owes 300 to 1.
        // With a fixed line 3 → 2 of 100, an instalment of 250 covers that line first, then 1.
        $settlement = Settlement::compute($participants, [['paid_by' => 1, 'cents' => 60000], ['paid_by' => 2, 'cents' => 30000]], [], [
            ['id' => 1, 'from' => 3, 'to' => 2, 'cents' => 10000],
        ]);

        $this->assertSame([2 => 10000, 1 => 15000], Split::amongCreditors(25000, 3, $settlement));
    }

    public function test_money_handed_over_goes_to_whoever_pays_for_the_creditor(): void
    {
        // 2 paid 900 for the three and 1 answers for 2: 3 gives their 300 to 1, never to 2.
        $settlement = Settlement::compute(
            [1 => ['weight' => 100], 2 => ['weight' => 100, 'paid_by' => 1], 3 => ['weight' => 100]],
            [['paid_by' => 2, 'cents' => 90000]],
        );

        $this->assertSame([1 => 30000], Split::amongCreditors(30000, 3, $settlement));
        $this->assertSame([2 => 60000], Split::amongCreditors(60000, 1, $settlement));
    }
}
