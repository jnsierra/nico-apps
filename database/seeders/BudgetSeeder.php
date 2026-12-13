<?php

namespace Database\Seeders;

use App\Modules\Budget\Enums\ItemKind;
use App\Modules\Budget\Models\Category;
use App\Modules\Budget\Models\Expense;
use App\Modules\Budget\Models\Item;
use App\Modules\Budget\Models\Person;
use Illuminate\Database\Seeder;

/**
 * An invented household budget: sample data for local development and the base of the tests.
 * The real budget is typed (or pasted) in the panel; it never goes in a seeder.
 */
class BudgetSeeder extends Seeder
{
    public const PERIOD = '2026-06';

    public function run(): void
    {
        if (Person::exists()) {
            return;
        }

        // Income: 8.000.000 a month. Ana's 5.000.000 are a salary and a rent; Luis has one income.
        $ana = Person::create(['name' => 'Ana', 'sort_order' => 1]);
        $ana->incomes()->create(['description' => 'Salario', 'amount' => '4200000', 'sort_order' => 1]);
        $ana->incomes()->create(['description' => 'Arriendo del local', 'amount' => '800000', 'sort_order' => 2]);
        $luis = Person::create(['name' => 'Luis', 'sort_order' => 2]);
        $luis->incomes()->create(['description' => 'Salario', 'amount' => '3000000', 'sort_order' => 1]);
        $owners = ['Ana' => $ana->id, 'Luis' => $luis->id, 'Ambos' => null];

        $categories = [];
        foreach (['Hogar', 'Alimentación', 'Transporte', 'Ocio'] as $position => $name) {
            $categories[$name] = Category::create(['name' => $name, 'sort_order' => $position + 1])->id;
        }

        // Budget: 4.951.001 a month. 3.900.001 shared, 651.000 Ana's, 400.000 Luis's.
        $items = [];
        foreach ([
            ['Arriendo', 1, '1800000', ItemKind::Fixed, 'Ambos', 'Hogar'],
            ['Servicios', 1, '300001', ItemKind::Fixed, 'Ambos', 'Hogar'],
            ['Mercado', 2, '600000', ItemKind::Fixed, 'Ambos', 'Alimentación'],
            ['Almuerzos de oficina', 8, '25000', ItemKind::Variable, 'Luis', 'Alimentación'],
            ['Gasolina', 2, '150000', ItemKind::Fixed, 'Ambos', 'Transporte'],
            ['Seguro del carro', 1, '200000', ItemKind::Provision, 'Ana', 'Transporte'],
            ['Gimnasio', 1, '120000', ItemKind::Fixed, 'Ana', 'Ocio'],
            ['Salidas', 1.5, '200000', ItemKind::Variable, 'Ambos', 'Ocio'],
            ['Plataformas', 1, '31000', ItemKind::Fixed, 'Ana', 'Ocio'],
            ['Curso de inglés', 1, '200000', ItemKind::Fixed, 'Luis', 'Ocio'],
            ['Impuesto predial', 1, '300000', ItemKind::Provision, 'Ana', 'Hogar'],
        ] as $position => [$description, $units, $unit, $kind, $owner, $category]) {
            $items[$description] = Item::create([
                'description' => $description, 'units' => $units, 'unit_amount' => $unit, 'kind' => $kind,
                'person_id' => $owners[$owner], 'category_id' => $categories[$category], 'sort_order' => $position + 1,
            ])->id;
        }

        // June 2026, which for this household started on May 28 (payday).
        foreach ([
            ['2026-05-28', 'Arriendo junio', '1800000', ItemKind::Fixed, 'Ambos', 'Hogar', 'Arriendo'],
            ['2026-05-30', 'Mercado quincena', '640500', ItemKind::Fixed, 'Ambos', 'Alimentación', 'Mercado'],
            ['2026-06-03', 'Gasolina', '148000', ItemKind::Fixed, 'Ambos', 'Transporte', 'Gasolina'],
            ['2026-06-05', 'Gimnasio', '120000', ItemKind::Fixed, 'Ana', 'Ocio', 'Gimnasio'],
            ['2026-06-08', 'Almuerzo', '27000', ItemKind::Variable, 'Luis', 'Alimentación', 'Almuerzos de oficina'],
            ['2026-06-12', 'Cine y comida', '185000', ItemKind::Variable, 'Ambos', 'Ocio', null],
            ['2026-06-14', 'Arreglo de la lavadora', '260000', ItemKind::Variable, 'Ambos', 'Hogar', null],
            ['2026-06-20', 'Libro', '79001', ItemKind::Variable, 'Ana', 'Ocio', null],
        ] as [$date, $description, $amount, $kind, $owner, $category, $item]) {
            Expense::create([
                'spent_on' => $date, 'period' => self::PERIOD, 'description' => $description, 'amount' => $amount, 'kind' => $kind,
                'person_id' => $owners[$owner], 'category_id' => $categories[$category], 'budget_item_id' => $item ? $items[$item] : null,
            ]);
        }
    }
}
