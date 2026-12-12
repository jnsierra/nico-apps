<?php

namespace App\Modules\Budget\Support;

use App\Support\Allocation;

/**
 * One month against the budget. Pure arithmetic on integer cents: no database, no floats.
 *
 * Every figure is a sum over the same two lists (budget lines and expenses), so the totals by
 * category, by kind and by owner always add up to the same budget and the same spending.
 * What is shared (no owner) is divided among the people in equal parts.
 */
final class MonthReport
{
    /**
     * @param  list<array{id: int, name: string, budget: int, spent: int, items: int, expenses: int}>  $categories  only those with a budget or spending, in their order
     * @param  array<string, array{budget: int, spent: int, items: int}>  $kinds  kind => totals
     * @param  array<int, array{budget: int, spent: int, items: int}>  $owners  person id (0 = shared) => totals
     * @param  array<int, array{income: int, own_budget: int, shared_budget: int, own_spent: int, shared_spent: int, planned: int, real: int}>  $people  person id => income, their own and their part of what is shared, and what is left
     * @param  list<array{id: int, description: string, category: int, person: ?int, kind: string, units: int, budget: int, spent: int, count: int}>  $items  count = expenses that paid this line
     * @param  int  $unlinked  cents spent without pointing to a budget line
     */
    private function __construct(
        public readonly int $income,
        public readonly int $budget,
        public readonly int $spent,
        public readonly array $categories,
        public readonly array $kinds,
        public readonly array $owners,
        public readonly array $people,
        public readonly array $items,
        public readonly int $unlinked,
    ) {}

    /**
     * @param  array<int, array{name: string, income: int}>  $people  id => name and monthly income in cents, in order
     * @param  array<int, string>  $categories  id => name, in order
     * @param  list<array{id: int, description: string, cents: int, kind: string, person: ?int, category: int, units?: int}>  $items  the budget
     * @param  list<array{cents: int, kind: string, person: ?int, category: int, item?: ?int}>  $expenses  the month
     */
    public static function compute(array $people, array $categories, array $items, array $expenses): self
    {
        $blank = ['budget' => 0, 'spent' => 0, 'items' => 0];
        $byCategory = $byKind = $byOwner = $lines = [];
        $budget = $spent = $unlinked = 0;

        foreach ($items as $item) {
            $budget += $item['cents'];

            foreach ([[&$byCategory, $item['category']], [&$byKind, $item['kind']], [&$byOwner, $item['person'] ?? 0]] as [&$group, $key]) {
                $group[$key] ??= $blank;
                $group[$key]['budget'] += $item['cents'];
                $group[$key]['items']++;
            }
            unset($group);

            $lines[$item['id']] = [
                'id' => $item['id'], 'description' => $item['description'], 'category' => $item['category'],
                'person' => $item['person'], 'kind' => $item['kind'], 'units' => $item['units'] ?? 100,
                'budget' => $item['cents'], 'spent' => 0, 'count' => 0,
            ];
        }

        $expenseCount = [];
        foreach ($expenses as $expense) {
            $spent += $expense['cents'];
            $expenseCount[$expense['category']] = ($expenseCount[$expense['category']] ?? 0) + 1;

            foreach ([[&$byCategory, $expense['category']], [&$byKind, $expense['kind']], [&$byOwner, $expense['person'] ?? 0]] as [&$group, $key]) {
                $group[$key] ??= $blank;
                $group[$key]['spent'] += $expense['cents'];
            }
            unset($group);

            if (isset($lines[$expense['item'] ?? null])) {
                $lines[$expense['item']]['spent'] += $expense['cents'];
                $lines[$expense['item']]['count']++;
            } else {
                $unlinked += $expense['cents'];
            }
        }

        $categoryRows = [];
        foreach ($categories + array_fill_keys(array_keys($byCategory), '—') as $id => $name) {
            if (isset($byCategory[$id])) {
                $categoryRows[] = ['id' => $id, 'name' => $name] + $byCategory[$id] + ['expenses' => $expenseCount[$id] ?? 0];
            }
        }

        // What is shared is split in equal parts; a cent that cannot be divided goes to the first person.
        $equal = array_fill_keys(array_keys($people), 1);
        $order = array_flip(array_keys($people));
        $sharedBudget = $people ? Allocation::byWeight($byOwner[0]['budget'] ?? 0, $equal, $order) : [];
        $sharedSpent = $people ? Allocation::byWeight($byOwner[0]['spent'] ?? 0, $equal, $order) : [];

        $income = 0;
        $peopleRows = [];
        foreach ($people as $id => $person) {
            $income += $person['income'];
            $own = $byOwner[$id] ?? $blank;
            $peopleRows[$id] = [
                'income' => $person['income'],
                'own_budget' => $own['budget'], 'shared_budget' => $sharedBudget[$id],
                'own_spent' => $own['spent'], 'shared_spent' => $sharedSpent[$id],
                'planned' => $person['income'] - $own['budget'] - $sharedBudget[$id],
                'real' => $person['income'] - $own['spent'] - $sharedSpent[$id],
            ];
        }

        return new self($income, $budget, $spent, $categoryRows, $byKind, $byOwner, $peopleRows, array_values($lines), $unlinked);
    }
}
