<?php

namespace Tests\Unit;

use App\Modules\Budget\Support\MemberShares;
use PHPUnit\Framework\TestCase;

class MemberSharesTest extends TestCase
{
    private const FAMILY = [1 => 'Lola', 2 => 'Tito', 3 => 'Abuela'];

    public function test_an_expense_is_divided_in_equal_parts_among_who_was_there(): void
    {
        $shares = MemberShares::compute(self::FAMILY, [
            ['cents' => 9000000, 'members' => [1, 2, 3]],
            ['cents' => 5000000, 'members' => [2]],
            ['cents' => 1200000, 'members' => []],
            ['cents' => 300000],
        ]);

        $this->assertSame([
            ['id' => 1, 'name' => 'Lola', 'cents' => 3000000, 'count' => 1],
            ['id' => 2, 'name' => 'Tito', 'cents' => 8000000, 'count' => 2],
            ['id' => 3, 'name' => 'Abuela', 'cents' => 3000000, 'count' => 1],
        ], $shares->rows);
        $this->assertSame([14000000, 1500000], [$shares->tagged, $shares->untagged]);
    }

    public function test_no_cent_is_lost_and_the_odd_one_goes_to_the_first_in_the_list(): void
    {
        // 100,00 among three: 33,34 + 33,33 + 33,33. Ticked in another order, the list still decides.
        $shares = MemberShares::compute(self::FAMILY, [['cents' => 10000, 'members' => [3, 1, 2]]]);

        $this->assertSame([3334, 3333, 3333], array_column($shares->rows, 'cents'));
        $this->assertSame($shares->tagged, array_sum(array_column($shares->rows, 'cents')));
    }

    public function test_somebody_who_is_not_in_the_list_takes_no_part_and_nobody_is_listed_without_expenses(): void
    {
        $shares = MemberShares::compute(self::FAMILY, [
            ['cents' => 10000, 'members' => [2, 99, 2]],
            ['cents' => 500, 'members' => [99]],
        ]);

        $this->assertSame([['id' => 2, 'name' => 'Tito', 'cents' => 10000, 'count' => 1]], $shares->rows);
        $this->assertSame(500, $shares->untagged);
        $this->assertSame([[], 0, 0], [($empty = MemberShares::compute([], []))->rows, $empty->tagged, $empty->untagged]);
    }
}
