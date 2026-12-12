<?php

namespace Tests\Unit;

use App\Modules\Dining\Support\BillAccounts;
use PHPUnit\Framework\TestCase;

class BillAccountsTest extends TestCase
{
    private const R = BillAccounts::RESTAURANT;

    /** $ 330.000 among three, $ 110.000 each. */
    private const DUE = [1 => 11000000, 2 => 11000000, 3 => 11000000];

    private static function pay(int $from, ?int $to, int $cents): array
    {
        return ['from' => $from, 'to' => $to, 'cents' => $cents];
    }

    private static function balances(BillAccounts $accounts): array
    {
        return array_map(fn (array $row): int => $row['balance'], $accounts->rows);
    }

    public function test_with_nothing_paid_everybody_owes_the_restaurant_their_part(): void
    {
        $accounts = BillAccounts::compute(33000000, self::DUE, []);

        $this->assertSame([1 => -11000000, 2 => -11000000, 3 => -11000000], self::balances($accounts));
        $this->assertSame([0, 33000000], [$accounts->paid, $accounts->left]);
        $this->assertSame([self::pay(1, self::R, 11000000), self::pay(2, self::R, 11000000), self::pay(3, self::R, 11000000)], $accounts->transfers);
    }

    public function test_a_deposit_then_the_rest_then_a_refund(): void
    {
        // 1 books with $ 100.000, 2 pays the other $ 230.000.
        $payments = [self::pay(1, null, 10000000), self::pay(2, null, 23000000)];
        $accounts = BillAccounts::compute(33000000, self::DUE, $payments);

        $this->assertSame([1 => -1000000, 2 => 12000000, 3 => -11000000], self::balances($accounts));
        $this->assertSame([33000000, 0], [$accounts->paid, $accounts->left]);
        // The largest debt first.
        $this->assertSame([self::pay(3, 2, 11000000), self::pay(1, 2, 1000000)], $accounts->transfers);

        // 3 gives 2 the money back.
        $accounts = BillAccounts::compute(33000000, self::DUE, [...$payments, self::pay(3, 2, 11000000)]);

        $this->assertSame([1 => -1000000, 2 => 1000000, 3 => 0], self::balances($accounts));
        $this->assertSame(['due' => 11000000, 'paid' => 0, 'given' => 11000000, 'received' => 0, 'balance' => 0], $accounts->rows[3]);
        $this->assertSame(['due' => 11000000, 'paid' => 23000000, 'given' => 0, 'received' => 11000000, 'balance' => 1000000], $accounts->rows[2]);
        $this->assertSame([self::pay(1, 2, 1000000)], $accounts->transfers);

        // And 1 settles: nothing is left.
        $accounts = BillAccounts::compute(33000000, self::DUE, [...$payments, self::pay(3, 2, 11000000), self::pay(1, 2, 1000000)]);

        $this->assertSame([1 => 0, 2 => 0, 3 => 0], self::balances($accounts));
        $this->assertSame([], $accounts->transfers);
    }

    public function test_whoever_put_money_up_is_repaid_before_the_restaurant_gets_the_rest(): void
    {
        // Only a deposit of $ 150.000 by 1: 1 is owed $ 40.000 and the restaurant $ 180.000.
        $accounts = BillAccounts::compute(33000000, self::DUE, [self::pay(1, null, 15000000)]);

        $this->assertSame([1 => 4000000, 2 => -11000000, 3 => -11000000], self::balances($accounts));
        $this->assertSame(18000000, $accounts->left);
        $this->assertSame([self::pay(2, 1, 4000000), self::pay(2, self::R, 7000000), self::pay(3, self::R, 11000000)], $accounts->transfers);
    }

    public function test_somebody_with_no_part_can_put_all_the_money_up(): void
    {
        $accounts = BillAccounts::compute(33000000, self::DUE + [4 => 0], [self::pay(4, null, 33000000)]);

        $this->assertSame(33000000, $accounts->rows[4]['balance']);
        $this->assertSame([self::pay(1, 4, 11000000), self::pay(2, 4, 11000000), self::pay(3, 4, 11000000)], $accounts->transfers);
    }

    public function test_paying_the_restaurant_too_much_leaves_somebody_owed_with_nobody_to_pay_them(): void
    {
        $accounts = BillAccounts::compute(33000000, self::DUE, [self::pay(1, null, 35000000)]);

        $this->assertSame(-2000000, $accounts->left);
        $this->assertSame(24000000, $accounts->rows[1]['balance']);
        // The other two pay their parts to 1; the $ 20.000 extra are the restaurant's to give back.
        $this->assertSame([self::pay(2, 1, 11000000), self::pay(3, 1, 11000000)], $accounts->transfers);
    }

    public function test_payments_that_mean_nothing_are_ignored(): void
    {
        $accounts = BillAccounts::compute(33000000, self::DUE, [
            self::pay(9, null, 500),   // not at the table
            self::pay(1, 9, 500),      // to somebody who is not
            self::pay(1, 1, 500),      // to themselves
            self::pay(1, null, 0),
            self::pay(1, 2, -500),
        ]);

        $this->assertSame(0, $accounts->paid);
        $this->assertSame([1 => -11000000, 2 => -11000000, 3 => -11000000], self::balances($accounts));
    }

    public function test_the_balances_always_add_up_and_the_suggested_payments_settle_them(): void
    {
        mt_srand(11);

        for ($i = 0; $i < 300; $i++) {
            $due = $payments = [];
            for ($id = 1, $n = mt_rand(1, 6); $id <= $n; $id++) {
                $due[$id] = mt_rand(0, 5) * 1250000;
            }
            $total = array_sum($due);
            for ($p = mt_rand(0, 6); $p > 0; $p--) {
                $payments[] = self::pay(mt_rand(1, $n), mt_rand(0, 2) ? null : mt_rand(1, $n), mt_rand(1, 40) * 250000);
            }

            $accounts = BillAccounts::compute($total, $due, $payments);
            $this->assertSame($accounts->paid - $total, array_sum(self::balances($accounts)));

            // Applying every suggested payment leaves no debtor, and the restaurant paid in full unless it was overpaid.
            $balances = self::balances($accounts);
            $left = $accounts->left;
            foreach ($accounts->transfers as $line) {
                $this->assertGreaterThan(0, $line['cents']);
                $balances[$line['from']] += $line['cents'];
                if ($line['to'] === self::R) {
                    $left -= $line['cents'];
                } else {
                    $balances[$line['to']] -= $line['cents'];
                }
            }

            $this->assertGreaterThanOrEqual(0, min($balances));
            $this->assertSame(min(0, $accounts->left), $left);
            if ($accounts->left >= 0) {
                $this->assertSame(0, array_sum($balances));
            }
        }
    }
}
