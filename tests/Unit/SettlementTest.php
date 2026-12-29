<?php

namespace Tests\Unit;

use App\Modules\Trips\Support\Settlement;
use PHPUnit\Framework\TestCase;

/** The numbers of the "Paipa 2026" spreadsheet are the reference: the app must give the same ones. */
class SettlementTest extends TestCase
{
    private const NICOLAS = 1;

    private const DIANA = 2;

    private const NELSON = 3;

    private const ELIANA = 4;

    private const CAROL = 5;

    private function participants(): array
    {
        return [
            self::NICOLAS => ['weight' => 200, 'is_me' => true, 'order' => 1],
            self::DIANA => ['weight' => 225, 'order' => 2],
            self::NELSON => ['weight' => 125, 'order' => 3],
            self::ELIANA => ['weight' => 125, 'order' => 4],
            self::CAROL => ['weight' => 125, 'order' => 5],
        ];
    }

    private function expenses(): array
    {
        return [
            ['paid_by' => self::DIANA, 'cents' => 224130000],
            ['paid_by' => self::NICOLAS, 'cents' => 62030000],
            ['paid_by' => self::NELSON, 'cents' => 124060000],
        ];
    }

    public function test_paipa_balances_match_the_spreadsheet(): void
    {
        $settlement = Settlement::compute($this->participants(), $this->expenses());

        $this->assertSame(410220000, $settlement->total);
        $this->assertSame([
            self::NICOLAS => 102555000,
            self::DIANA => 115374375,
            self::NELSON => 64096875,
            self::ELIANA => 64096875,
            self::CAROL => 64096875,
        ], $settlement->share);
        $this->assertSame([
            self::NICOLAS => -40525000,
            self::DIANA => 108755625,
            self::NELSON => 59963125,
            self::ELIANA => -64096875,
            self::CAROL => -64096875,
        ], $settlement->balance);
        $this->assertSame(0, array_sum($settlement->balance));
    }

    public function test_paipa_transfers_match_the_spreadsheet(): void
    {
        $settlement = Settlement::compute($this->participants(), $this->expenses());

        $this->assertSame([
            ['from' => self::NICOLAS, 'to' => self::DIANA, 'cents' => 40525000],
            ['from' => self::ELIANA, 'to' => self::DIANA, 'cents' => 64096875],
            ['from' => self::CAROL, 'to' => self::DIANA, 'cents' => 4133750],
            ['from' => self::CAROL, 'to' => self::NELSON, 'cents' => 59963125],
        ], $settlement->transfers);
        $this->assertSame(168718750, array_sum(array_column($settlement->transfers, 'cents')));
    }

    public function test_a_payment_settles_the_payer_and_lowers_what_the_receiver_is_owed(): void
    {
        // Second sheet of the spreadsheet: Nicolás pays Diana his 405.250.
        $settlement = Settlement::compute($this->participants(), $this->expenses(), [
            ['from' => self::NICOLAS, 'to' => self::DIANA, 'cents' => 40525000],
        ]);

        $this->assertSame(0, $settlement->balance[self::NICOLAS]);
        $this->assertSame(68230625, $settlement->balance[self::DIANA]);
        $this->assertSame(410220000, $settlement->total, 'A payment is not an expense.');
        $this->assertSame([
            ['from' => self::ELIANA, 'to' => self::DIANA, 'cents' => 64096875],
            ['from' => self::CAROL, 'to' => self::DIANA, 'cents' => 4133750],
            ['from' => self::CAROL, 'to' => self::NELSON, 'cents' => 59963125],
        ], $settlement->transfers);
    }

    public function test_a_transfer_fixed_by_hand_is_kept_and_the_rest_is_worked_out_around_it(): void
    {
        // Carol agrees to pay all she owes to Nelson instead of mostly to Diana.
        $settlement = Settlement::compute($this->participants(), $this->expenses(), [], [
            ['id' => 7, 'from' => self::CAROL, 'to' => self::NELSON, 'cents' => 64096875],
        ]);

        $this->assertSame(-64096875, $settlement->balance[self::CAROL], 'An agreement moves no money.');
        $this->assertSame([['id' => 7, 'from' => self::CAROL, 'to' => self::NELSON, 'cents' => 64096875]], $settlement->fixed);
        // Nelson now gets 41.337,50 more than he is owed: he passes it on to Diana.
        $this->assertSame([
            ['from' => self::NICOLAS, 'to' => self::DIANA, 'cents' => 40525000],
            ['from' => self::ELIANA, 'to' => self::DIANA, 'cents' => 64096875],
            ['from' => self::NELSON, 'to' => self::DIANA, 'cents' => 4133750],
        ], $settlement->transfers);

        // Once every transfer is made, fixed or not, nobody owes anything.
        $after = $settlement->balance;
        foreach ([...$settlement->fixed, ...$settlement->transfers] as $t) {
            $after[$t['from']] += $t['cents'];
            $after[$t['to']] -= $t['cents'];
        }
        $this->assertSame([0], array_values(array_unique($after)));
    }

    public function test_fixed_transfers_that_make_no_sense_are_ignored(): void
    {
        $plain = Settlement::compute($this->participants(), $this->expenses());
        $settlement = Settlement::compute($this->participants(), $this->expenses(), [], [
            ['from' => self::CAROL, 'to' => self::NELSON, 'cents' => 0],
            ['from' => self::CAROL, 'to' => self::CAROL, 'cents' => 1000],
            ['from' => self::CAROL, 'to' => 99, 'cents' => 1000],
        ]);

        $this->assertSame([], $settlement->fixed);
        $this->assertSame($plain->transfers, $settlement->transfers);
        $this->assertSame(168718750, $settlement->pendingCents());
    }

    public function test_an_expense_can_be_split_among_some_participants_only(): void
    {
        // Dinner for Nicolás and Diana only, one "person" each, paid by Diana.
        $settlement = Settlement::compute($this->participants(), [
            ['paid_by' => self::DIANA, 'cents' => 10000, 'shares' => [self::NICOLAS => 100, self::DIANA => 100, self::CAROL => 0]],
        ]);

        $this->assertSame(5000, $settlement->share[self::NICOLAS]);
        $this->assertSame(5000, $settlement->share[self::DIANA]);
        $this->assertSame(0, $settlement->share[self::CAROL]);
        $this->assertSame([['from' => self::NICOLAS, 'to' => self::DIANA, 'cents' => 5000]], $settlement->transfers);
    }

    public function test_leftover_cents_are_handed_out_so_the_parts_add_up(): void
    {
        $parts = Settlement::allocate(10000, [1 => 100, 2 => 100, 3 => 100], [1 => 1, 2 => 2, 3 => 3]);

        $this->assertSame([1 => 3334, 2 => 3333, 3 => 3333], $parts);
        $this->assertSame(10000, array_sum($parts));
    }

    public function test_nothing_to_settle_without_expenses(): void
    {
        $settlement = Settlement::compute($this->participants(), []);

        $this->assertSame(0, $settlement->total);
        $this->assertSame([], $settlement->transfers);
    }

    public function test_an_expense_paid_by_several_credits_each_one_what_they_put_in(): void
    {
        $settlement = Settlement::compute(
            [1 => ['weight' => 100], 2 => ['weight' => 100], 3 => ['weight' => 100]],
            [['payers' => [1 => 6000, 2 => 3000], 'cents' => 9000], ['paid_by' => 3, 'cents' => 3000]],
        );

        $this->assertSame(12000, $settlement->total);
        $this->assertSame([1 => 6000, 2 => 3000, 3 => 3000], $settlement->paid);
        $this->assertSame([1 => 2000, 2 => -1000, 3 => -1000], $settlement->balance);
    }

    /** Paipa, with Nicolás putting up the money for Diana too. */
    private function linked(): array
    {
        $participants = $this->participants();
        $participants[self::DIANA]['paid_by'] = self::NICOLAS;

        return $participants;
    }

    public function test_one_participant_answers_for_another(): void
    {
        $plain = Settlement::compute($this->participants(), $this->expenses());
        $settlement = Settlement::compute($this->linked(), $this->expenses());

        $this->assertSame($plain->balance, $settlement->balance, 'A link changes no balance.');
        $this->assertSame($plain->share, $settlement->share);
        // The others pay Nicolás what the two are owed together; he hands Diana what is hers.
        $this->assertSame([
            ['from' => self::ELIANA, 'to' => self::NICOLAS, 'cents' => 64096875],
            ['from' => self::CAROL, 'to' => self::NICOLAS, 'cents' => 4133750],
            ['from' => self::CAROL, 'to' => self::NELSON, 'cents' => 59963125],
            ['from' => self::NICOLAS, 'to' => self::DIANA, 'cents' => 108755625],
        ], $settlement->transfers);
    }

    public function test_agreements_made_before_the_link_are_kept_and_everybody_ends_at_zero(): void
    {
        // Carol had agreed to pay Diana directly.
        $settlement = Settlement::compute($this->linked(), $this->expenses(), [], [
            ['id' => 7, 'from' => self::CAROL, 'to' => self::DIANA, 'cents' => 5000000],
        ]);

        $this->assertCount(1, $settlement->fixed);
        $this->assertContains(['from' => self::NICOLAS, 'to' => self::DIANA, 'cents' => 103755625], $settlement->transfers);

        $after = $settlement->balance;
        foreach ([...$settlement->fixed, ...$settlement->transfers] as $t) {
            $after[$t['from']] += $t['cents'];
            $after[$t['to']] -= $t['cents'];
        }
        $this->assertSame([0], array_values(array_unique($after)));
    }
}
