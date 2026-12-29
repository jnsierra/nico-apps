<?php

namespace Tests\Unit;

use App\Support\PayerLinks;
use PHPUnit\Framework\TestCase;

class PayerLinksTest extends TestCase
{
    public function test_links_that_mean_nothing_are_dropped(): void
    {
        // 2 → 1 stands; 3 pays for themselves; 4 → 9 is not here; 5 → 2 would be a chain.
        $this->assertSame([2 => 1], PayerLinks::valid([1 => null, 2 => 1, 3 => 3, 4 => 9, 5 => 2]));
        // Each one paying for the other: neither.
        $this->assertSame([], PayerLinks::valid([1 => 2, 2 => 1]));
    }

    public function test_the_balance_moves_to_whoever_pays_and_the_two_settle_between_them(): void
    {
        $balance = [1 => -100, 2 => -50, 3 => 170, 4 => -20];
        $links = [2 => 1, 3 => 1];

        $this->assertSame([1 => 20, 2 => 0, 3 => 0, 4 => -20], PayerLinks::fold($balance, $links));
        $this->assertSame([['from' => 2, 'to' => 1, 'cents' => 50], ['from' => 1, 'to' => 3, 'cents' => 170]], PayerLinks::transfers($balance, $links));
    }

    public function test_the_note_says_what_they_put_up_and_for_whom(): void
    {
        $note = fn (int $id, array $links): ?string => PayerLinks::note($id, $links, [1 => 10, 2 => 20, 3 => 30], [1 => 'Nico', 2 => 'Diana', 3 => 'Caro'], fn (int $cents): string => (string) $cents);

        $this->assertSame('Lo paga Nico', $note(2, [2 => 1]));
        $this->assertSame('Pone 30: lo suyo y lo de Diana', $note(1, [2 => 1]));
        $this->assertSame('Pone 60: lo suyo, lo de Diana y lo de Caro', $note(1, [2 => 1, 3 => 1]));
        $this->assertNull($note(3, [2 => 1]));
    }
}
