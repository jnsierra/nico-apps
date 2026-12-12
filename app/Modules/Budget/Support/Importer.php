<?php

namespace App\Modules\Budget\Support;

use App\Modules\Budget\Models\Category;
use App\Modules\Budget\Models\Expense;
use App\Modules\Budget\Models\Item;
use App\Modules\Budget\Models\Person;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Saves what PasteImport read. Categories and people named in the rows are created when they do not
 * exist yet. All or nothing: one transaction per paste.
 */
final class Importer
{
    /** @param  list<array>  $rows  as PasteImport::items() returns them */
    public static function items(array $rows): int
    {
        return DB::transaction(function () use ($rows): int {
            $next = (int) Item::max('sort_order');

            foreach ($rows as $row) {
                Item::create([
                    'description' => $row['description'],
                    'units' => Money::fromCents($row['units']),
                    'unit_amount' => Money::fromCents($row['unit_cents']),
                    'kind' => $row['kind'],
                    'person_id' => self::person($row['owner']),
                    'category_id' => self::category($row['category']),
                    'sort_order' => ++$next,
                ]);
            }

            return count($rows);
        });
    }

    /**
     * @param  list<array>  $rows  as PasteImport::expenses() returns them
     * @param  string  $period  the month all of them are charged to
     */
    public static function expenses(array $rows, string $period): int
    {
        return DB::transaction(function () use ($rows, $period): int {
            foreach ($rows as $row) {
                Expense::create([
                    'spent_on' => $row['date'],
                    'period' => $period,
                    'description' => $row['description'],
                    'category_id' => self::category($row['category']),
                    'amount' => Money::fromCents($row['cents']),
                    'kind' => $row['kind'],
                    'person_id' => self::person($row['owner']),
                    // A name that matches no budget line is not an error: the expense just stays unlinked.
                    'budget_item_id' => $row['item'] === null ? null : Item::where('description', $row['item'])->value('id'),
                ]);
            }

            return count($rows);
        });
    }

    private static function category(string $name): int
    {
        return Category::firstOrCreate(['name' => $name], ['sort_order' => (int) Category::max('sort_order') + 1])->id;
    }

    private static function person(?string $name): ?int
    {
        return Person::isSharedName($name)
            ? null
            : Person::firstOrCreate(['name' => trim($name)], ['sort_order' => (int) Person::max('sort_order') + 1])->id;
    }
}
