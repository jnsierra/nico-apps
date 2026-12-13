<?php

namespace App\Modules\Budget\Support;

use App\Modules\Budget\Enums\ItemKind;
use App\Modules\Budget\Models\Category;
use App\Modules\Budget\Models\Expense;
use App\Modules\Budget\Models\Income;
use App\Modules\Budget\Models\Item;
use App\Modules\Budget\Models\Member;
use App\Modules\Budget\Models\Person;
use App\Support\Money;

/** What the month page shows, already formatted. */
final class MonthSummary
{
    /**
     * @param  list<array{label: string, value: string, tone: ?string}>  $totals
     * @param  list<array{name: string, budget: string, spent: string, left: string, over: bool, percent: int, bar: int}>  $categories
     * @param  list<array{id: int, description: string, about: string, budget: string, spent: ?string, status: string, paid: bool}>  $items
     * @param  list<array{name: string, facts: list<array{label: string, value: string}>, planned: string, planned_cents: int, real: string, real_cents: int}>  $people
     * @param  list<array{name: string, budget: string, spent: string, items: int}>  $owners
     * @param  list<array{name: string, budget: string, spent: string, items: int}>  $kinds
     * @param  list<array{name: string, amount: string, count: string}>  $members  what each relative accounts for
     */
    private function __construct(
        public readonly string $period,
        public readonly string $label,
        public readonly bool $empty,
        public readonly int $expenseCount,
        public readonly array $totals,
        public readonly array $categories,
        public readonly array $items,
        public readonly int $pendingItems,
        public readonly array $people,
        public readonly array $owners,
        public readonly array $kinds,
        public readonly ?string $unlinked,
        public readonly array $members = [],
        public readonly ?string $untagged = null,
    ) {}

    /** The month's expenses divided among the relatives ticked on each one. */
    public static function shares(string $period): MemberShares
    {
        $expenses = Expense::where('period', $period)->with('members:id')->get()->map(fn (Expense $expense): array => [
            'cents' => Money::toCents($expense->amount), 'members' => $expense->members->modelKeys(),
        ])->all();

        return MemberShares::compute(Member::ordered()->pluck('name', 'id')->all(), $expenses);
    }

    /**
     * The expenses of the month, newest first, ready to list. Without the notes: those are the owner's.
     *
     * @return list<array{date: string, description: string, about: string, amount: string}>
     */
    public static function expenses(string $period): array
    {
        $shared = Person::sharedLabel();

        return Expense::where('period', $period)->with(['category', 'person', 'members'])->orderByDesc('spent_on')->orderByDesc('id')->get()
            ->map(fn (Expense $expense): array => [
                'date' => $expense->spent_on->translatedFormat('j M'),
                'description' => $expense->description,
                'about' => implode(' · ', array_filter([
                    $expense->category->name,
                    $expense->person?->name ?? $shared,
                    $expense->members->isEmpty() ? null : 'Estaban: '.$expense->members->pluck('name')->implode(', '),
                ])),
                'amount' => Money::format(Money::toCents($expense->amount)),
            ])->all();
    }

    public static function report(string $period): MonthReport
    {
        $people = Person::with('incomes')->orderBy('sort_order')->orderBy('id')->get()
            ->mapWithKeys(fn (Person $p): array => [$p->id => ['name' => $p->name, 'income' => $p->incomeCents()]])->all();

        $items = Item::where('is_active', true)->orderBy('sort_order')->orderBy('id')->get()->map(fn (Item $item): array => [
            'id' => $item->id, 'description' => $item->description, 'cents' => Money::toCents($item->amount),
            'kind' => $item->kind->value, 'person' => $item->person_id, 'category' => $item->category_id, 'units' => Money::scale($item->units, 2),
        ])->all();

        $expenses = Expense::where('period', $period)->get()->map(fn (Expense $expense): array => [
            'cents' => Money::toCents($expense->amount), 'kind' => $expense->kind->value, 'person' => $expense->person_id,
            'category' => $expense->category_id, 'item' => $expense->budget_item_id,
        ])->all();

        return MonthReport::compute($people, Category::orderBy('sort_order')->orderBy('name')->pluck('name', 'id')->all(), $items, $expenses);
    }

    public static function for(string $period): self
    {
        $report = self::report($period);
        $money = fn (int $cents): string => Money::format($cents);
        $names = Person::pluck('name', 'id');
        $categoryNames = Category::pluck('name', 'id');
        $shared = Person::sharedLabel();
        $left = $report->budget - $report->spent;

        $totals = [
            ['label' => 'Ingresos', 'value' => $money($report->income), 'tone' => null],
            ['label' => 'Presupuesto', 'value' => $money($report->budget), 'tone' => null],
            ['label' => 'Gastado', 'value' => $money($report->spent), 'tone' => null],
            ['label' => $left < 0 ? 'Pasado del presupuesto' : 'Disponible del presupuesto', 'value' => $money(abs($left)), 'tone' => $left < 0 ? 'minus' : 'plus'],
            ['label' => 'Ingresos − presupuesto', 'value' => $money($report->income - $report->budget), 'tone' => $report->income < $report->budget ? 'minus' : null],
            ['label' => 'Ingresos − gastado', 'value' => $money($report->income - $report->spent), 'tone' => $report->income < $report->spent ? 'minus' : 'plus'],
        ];

        $categories = array_map(fn (array $row): array => [
            'name' => $row['name'],
            'budget' => $money($row['budget']),
            'spent' => $money($row['spent']),
            'left' => ($row['spent'] > $row['budget'] ? 'Pasado por ' : 'Quedan ').$money(abs($row['budget'] - $row['spent'])),
            'over' => $row['spent'] > $row['budget'],
            'percent' => self::percent($row['spent'], $row['budget']),
            'bar' => min(100, self::percent($row['spent'], $row['budget'])),
        ], $report->categories);

        $items = array_map(function (array $item) use ($money, $names, $categoryNames, $shared): array {
            $units = Money::formatWeight($item['units']);

            return [
                'id' => $item['id'],
                'description' => $item['description'],
                'about' => ($categoryNames[$item['category']] ?? '—').' · '.($names[$item['person']] ?? $shared),
                'budget' => $money($item['budget']),
                'spent' => $item['count'] ? $money($item['spent']) : null,
                // The sheet's rule: a line is paid as soon as one expense points to it. A line of several
                // units (two markets a month) says how many of them are in.
                'status' => match (true) {
                    $item['count'] === 0 => 'Pendiente',
                    $item['units'] > 100 && $item['units'] > $item['count'] * 100 => "{$item['count']} de {$units}",
                    default => 'Pagado',
                },
                'paid' => $item['count'] > 0,
            ];
        }, $report->items);

        // Pending first: it is the list of what is still to be paid this month.
        usort($items, fn (array $a, array $b): int => $a['paid'] <=> $b['paid']);

        // Where the income comes from, when one figure does not say it: several sources, or another currency.
        $sources = [];
        foreach (Income::orderBy('sort_order')->orderBy('id')->get()->groupBy('person_id') as $personId => $incomes) {
            if ($incomes->count() > 1 || $incomes->first()->isForeign()) {
                $sources[$personId] = $incomes->map(fn (Income $income): array => [
                    'label' => $income->description.($income->isForeign() ? ' · '.$income->conversionLabel() : ''),
                    'value' => $money($income->baseCents()),
                ])->all();
            }
        }

        $people = [];
        foreach ($report->people as $id => $row) {
            $people[] = [
                'name' => $names[$id],
                'facts' => [
                    ...($sources[$id] ?? []),
                    ['label' => isset($sources[$id]) ? 'Ingreso total' : 'Ingreso', 'value' => $money($row['income'])],
                    ['label' => 'Presupuesto propio', 'value' => $money($row['own_budget'])],
                    ['label' => 'Su parte de lo compartido', 'value' => $money($row['shared_budget'])],
                    ['label' => 'Gastado propio', 'value' => $money($row['own_spent'])],
                    ['label' => 'Su parte de lo gastado compartido', 'value' => $money($row['shared_spent'])],
                ],
                'planned' => $money($row['planned']), 'planned_cents' => $row['planned'],
                'real' => $money($row['real']), 'real_cents' => $row['real'],
            ];
        }

        $group = fn (string $name, array $row): array => ['name' => $name, 'budget' => $money($row['budget']), 'spent' => $money($row['spent']), 'items' => $row['items']];

        $owners = [];
        foreach ([0 => $shared] + $names->all() as $id => $name) {
            if (isset($report->owners[$id])) {
                $owners[] = $group($name, $report->owners[$id]);
            }
        }

        $kinds = [];
        foreach (ItemKind::cases() as $kind) {
            if (isset($report->kinds[$kind->value])) {
                $kinds[] = $group($kind->getLabel(), $report->kinds[$kind->value]);
            }
        }

        return new self(
            $period,
            Period::label($period),
            $report->budget === 0 && $report->spent === 0,
            Expense::where('period', $period)->count(),
            $totals,
            $categories,
            $items,
            count(array_filter($items, fn (array $item): bool => ! $item['paid'])),
            $people,
            $owners,
            $kinds,
            $report->unlinked > 0 && $report->items ? $money($report->unlinked) : null,
            array_map(fn (array $row): array => [
                'name' => $row['name'],
                'amount' => $money($row['cents']),
                'count' => $row['count'] === 1 ? 'en 1 gasto' : "en {$row['count']} gastos",
            ], ($shares = self::shares($period))->rows),
            // Only worth saying once somebody is ticked somewhere: before that, everything is "nobody".
            $shares->rows && $shares->untagged > 0 ? $money($shares->untagged) : null,
        );
    }

    /** Whole percent of $part over $whole; anything spent against no budget counts as 100. */
    private static function percent(int $part, int $whole): int
    {
        return $whole > 0 ? intdiv($part * 100 + intdiv($whole, 2), $whole) : ($part > 0 ? 100 : 0);
    }
}
