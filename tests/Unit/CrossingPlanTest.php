<?php

namespace Tests\Unit;

use App\Modules\Crossings\Support\CrossingPlan;
use PHPUnit\Framework\TestCase;

class CrossingPlanTest extends TestCase
{
    /** @return list<string> */
    private static function lines(array $balance, array $choices = []): array
    {
        return array_map(fn (array $t): string => "{$t['from']}>{$t['to']}:{$t['cents']}".($t['chosen'] ? '*' : ''), CrossingPlan::transfers($balance, $choices));
    }

    public function test_nobody_pays_when_the_events_cancel_out(): void
    {
        $this->assertSame([], self::lines([1 => 0, 2 => 0]));
    }

    public function test_each_debtor_makes_one_transfer_when_somebody_is_owed_that_much(): void
    {
        // Largest first against the largest would split the second debt; the closest fit does not.
        $this->assertSame(['1>4:60', '2>3:50', '5>4:10'], self::lines([1 => -60, 2 => -50, 3 => 50, 4 => 70, 5 => -10]));
    }

    public function test_a_debt_is_split_only_when_nobody_is_owed_that_much(): void
    {
        $this->assertSame(['1>2:60', '1>3:40'], self::lines([1 => -100, 2 => 60, 3 => 40]));
    }

    public function test_whoever_chooses_pays_everything_to_one_person_who_passes_the_rest_on(): void
    {
        $this->assertSame(['1>3:100*', '3>2:60'], self::lines([1 => -100, 2 => 60, 3 => 40], [1 => 3]));
    }

    public function test_what_somebody_receives_counts_before_they_pay_their_own_choice(): void
    {
        $this->assertSame(['2>1:30*', '1>3:50*'], self::lines([1 => -20, 2 => -30, 3 => 50], [1 => 3, 2 => 1]));
    }

    public function test_a_circle_of_choices_ends_and_still_settles(): void
    {
        $balance = [1 => -20, 2 => -30, 3 => 50];
        foreach (CrossingPlan::transfers($balance, [1 => 2, 2 => 1]) as $t) {
            $balance[$t['from']] += $t['cents'];
            $balance[$t['to']] -= $t['cents'];
        }

        $this->assertSame([1 => 0, 2 => 0, 3 => 0], $balance);
    }

    public function test_a_choice_that_makes_no_sense_is_ignored(): void
    {
        $this->assertSame(['1>2:10'], self::lines([1 => -10, 2 => 10], [1 => 1, 2 => 1, 7 => 2]));
        $this->assertSame(['1>2:10'], self::lines([1 => -10, 2 => 10], [1 => 9]));
    }
}
