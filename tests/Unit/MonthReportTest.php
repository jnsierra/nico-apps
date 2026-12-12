<?php

namespace Tests\Unit;

use App\Modules\Budget\Models\Item;
use App\Modules\Budget\Support\MonthReport;
use PHPUnit\Framework\TestCase;

class MonthReportTest extends TestCase
{
    private const PEOPLE = [1 => ['name' => 'Ana', 'income' => 500000000], 2 => ['name' => 'Luis', 'income' => 300000000]];

    private const CATEGORIES = [10 => 'Hogar', 20 => 'Comida', 30 => 'Ocio'];

    private static function item(int $id, int $cents, string $kind, ?int $person, int $category, int $units = 100): array
    {
        return ['id' => $id, 'description' => "Ítem {$id}", 'cents' => $cents, 'kind' => $kind, 'person' => $person, 'category' => $category, 'units' => $units];
    }

    private static function expense(int $cents, string $kind, ?int $person, int $category, ?int $item = null): array
    {
        return ['cents' => $cents, 'kind' => $kind, 'person' => $person, 'category' => $category, 'item' => $item];
    }

    private static function report(): MonthReport
    {
        return MonthReport::compute(self::PEOPLE, self::CATEGORIES, [
            self::item(1, 180000000, 'fixed', null, 10),
            self::item(2, 120000001, 'fixed', null, 20, 200),
            self::item(3, 20000000, 'provision', 1, 10),
            self::item(4, 30000000, 'variable', 2, 30),
        ], [
            self::expense(180000000, 'fixed', null, 10, 1),
            self::expense(64050000, 'fixed', null, 20, 2),
            self::expense(2700000, 'variable', 2, 20),
            self::expense(7900100, 'variable', 1, 30),
        ]);
    }

    public function test_totals_of_the_month(): void
    {
        $report = self::report();

        $this->assertSame(800000000, $report->income);
        $this->assertSame(350000001, $report->budget);
        $this->assertSame(254650100, $report->spent);
        $this->assertSame(10600100, $report->unlinked);
    }

    public function test_every_breakdown_adds_up_to_the_same_totals(): void
    {
        $report = self::report();

        foreach ([$report->categories, $report->kinds, $report->owners] as $breakdown) {
            $this->assertSame($report->budget, array_sum(array_column($breakdown, 'budget')));
            $this->assertSame($report->spent, array_sum(array_column($breakdown, 'spent')));
            $this->assertSame(4, array_sum(array_column($breakdown, 'items')));
        }

        // And so do the people: income − what each one keeps = budget (or spending).
        $this->assertSame($report->income - $report->budget, array_sum(array_column($report->people, 'planned')));
        $this->assertSame($report->income - $report->spent, array_sum(array_column($report->people, 'real')));
    }

    public function test_budget_and_spending_by_category_in_their_order(): void
    {
        $this->assertSame([
            ['id' => 10, 'name' => 'Hogar', 'budget' => 200000000, 'spent' => 180000000, 'items' => 2, 'expenses' => 1],
            ['id' => 20, 'name' => 'Comida', 'budget' => 120000001, 'spent' => 66750000, 'items' => 1, 'expenses' => 2],
            ['id' => 30, 'name' => 'Ocio', 'budget' => 30000000, 'spent' => 7900100, 'items' => 1, 'expenses' => 1],
        ], self::report()->categories);
    }

    public function test_a_category_with_spending_but_no_budget_still_shows(): void
    {
        $report = MonthReport::compute(self::PEOPLE, self::CATEGORIES, [self::item(1, 1000, 'fixed', null, 10)], [self::expense(500, 'variable', null, 30)]);

        $this->assertSame(['Hogar', 'Ocio'], array_column($report->categories, 'name'));
        $this->assertSame(0, $report->categories[1]['budget']);
        $this->assertSame(500, $report->categories[1]['spent']);
    }

    public function test_kinds_and_owners(): void
    {
        $report = self::report();

        $this->assertSame(['budget' => 300000001, 'spent' => 244050000, 'items' => 2], $report->kinds['fixed']);
        $this->assertSame(['budget' => 20000000, 'spent' => 0, 'items' => 1], $report->kinds['provision']);
        $this->assertSame(['budget' => 30000000, 'spent' => 10600100, 'items' => 1], $report->kinds['variable']);

        $this->assertSame(['budget' => 300000001, 'spent' => 244050000, 'items' => 2], $report->owners[0]);
        $this->assertSame(['budget' => 20000000, 'spent' => 7900100, 'items' => 1], $report->owners[1]);
        $this->assertSame(['budget' => 30000000, 'spent' => 2700000, 'items' => 1], $report->owners[2]);
    }

    public function test_what_is_shared_is_split_in_equal_parts_to_the_cent(): void
    {
        $report = self::report();

        // 3.000.000,01 shared: the odd cent goes to the first person.
        $this->assertSame([
            'income' => 500000000, 'own_budget' => 20000000, 'shared_budget' => 150000001,
            'own_spent' => 7900100, 'shared_spent' => 122025000, 'planned' => 329999999, 'real' => 370074900,
        ], $report->people[1]);
        $this->assertSame(150000000, $report->people[2]['shared_budget']);
        $this->assertSame(120000000, $report->people[2]['planned']);
    }

    public function test_a_line_counts_the_expenses_that_paid_it(): void
    {
        $items = array_column(self::report()->items, null, 'id');

        $this->assertSame(['spent' => 180000000, 'count' => 1], array_intersect_key($items[1], ['spent' => 0, 'count' => 0]));
        $this->assertSame(['units' => 200, 'spent' => 64050000, 'count' => 1], array_intersect_key($items[2], ['units' => 0, 'spent' => 0, 'count' => 0]));
        $this->assertSame(0, $items[3]['count']);
    }

    public function test_an_expense_pointing_to_a_line_that_is_gone_counts_as_unlinked(): void
    {
        $report = MonthReport::compute(self::PEOPLE, self::CATEGORIES, [], [self::expense(700, 'fixed', null, 10, 99)]);

        $this->assertSame(700, $report->unlinked);
        $this->assertSame(700, $report->spent);
        $this->assertSame(0, $report->budget);
    }

    public function test_a_budget_line_is_units_times_value_rounded_to_the_cent(): void
    {
        $this->assertSame(120000000, Item::total('2.00', '600000.00'));
        $this->assertSame(8333333, Item::total(2.5, 33333.33)); // 83.333,325
        $this->assertSame(1, Item::total('0.5', '0.01'));
        $this->assertSame(0, Item::total(null, '1000'));
    }

    public function test_an_empty_month_without_people(): void
    {
        $report = MonthReport::compute([], [], [], []);

        $this->assertSame([0, 0, 0], [$report->income, $report->budget, $report->spent]);
        $this->assertSame([], $report->categories);
        $this->assertSame([], $report->people);
    }
}
