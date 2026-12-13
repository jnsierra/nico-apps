<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Budget\Enums\ItemKind;
use App\Modules\Budget\Filament\Pages\MonthPage;
use App\Modules\Budget\Filament\Resources\Categories\Pages\ManageCategories;
use App\Modules\Budget\Filament\Resources\Expenses\Pages\ManageExpenses;
use App\Modules\Budget\Filament\Resources\Items\Pages\ManageItems;
use App\Modules\Budget\Filament\Resources\People\Pages\ManagePeople;
use App\Modules\Budget\Models\Category;
use App\Modules\Budget\Models\Expense;
use App\Modules\Budget\Models\Item;
use App\Modules\Budget\Models\Person;
use App\Modules\Budget\Support\MonthSummary;
use App\Modules\Budget\Support\Period;
use Database\Seeders\BudgetSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

class BudgetTest extends TestCase
{
    use RefreshDatabase;

    private const JUNE = BudgetSeeder::PERIOD;

    protected function setUp(): void
    {
        parent::setUp();

        // The sample month is June 2026: "today" is inside it unless a test says otherwise.
        Carbon::setTestNow('2026-06-21 10:00:00');
    }

    private function household(): void
    {
        $this->seed(BudgetSeeder::class);
    }

    private function login(): void
    {
        $this->actingAs(User::factory()->create());
    }

    private static function money(string|array $text): string|array
    {
        return str_replace('$ ', "$\u{a0}", $text);
    }

    private function item(string $description): Item
    {
        return Item::where('description', $description)->firstOrFail();
    }

    // --- Access -----------------------------------------------------------------------------

    public function test_the_budget_needs_a_session(): void
    {
        foreach (['/presupuesto', '/presupuesto/gastos', '/presupuesto/items', '/presupuesto/categorias', '/presupuesto/personas'] as $path) {
            $this->get($path)->assertRedirect('/login');
        }
    }

    public function test_every_screen_opens_with_and_without_data(): void
    {
        $this->login();
        $paths = ['/presupuesto', '/presupuesto/gastos', '/presupuesto/items', '/presupuesto/categorias', '/presupuesto/personas', '/'];

        foreach ($paths as $path) {
            $this->get($path)->assertOk();
        }

        $this->household();

        foreach ($paths as $path) {
            $this->get($path)->assertOk();
        }
    }

    // --- The month --------------------------------------------------------------------------

    public function test_the_month_from_the_database_adds_up(): void
    {
        $this->household();
        $report = MonthSummary::report(self::JUNE);

        $this->assertSame(800000000, $report->income);
        $this->assertSame(495100100, $report->budget);
        $this->assertSame(325950100, $report->spent);
        $this->assertSame(52400100, $report->unlinked);

        foreach ([$report->categories, $report->kinds, $report->owners] as $breakdown) {
            $this->assertSame($report->budget, array_sum(array_column($breakdown, 'budget')));
            $this->assertSame($report->spent, array_sum(array_column($breakdown, 'spent')));
        }

        [$ana, $luis] = Person::orderBy('sort_order')->pluck('id')->all();
        $this->assertSame(239899950, $report->people[$ana]['planned']);
        $this->assertSame(64999950, $report->people[$luis]['planned']);
        $this->assertSame(328424900, $report->people[$ana]['real']);
        $this->assertSame(145625000, $report->people[$luis]['real']);
    }

    public function test_the_month_page_shows_budget_against_spending(): void
    {
        $this->household();
        $this->login();

        $this->get('/presupuesto?mes='.self::JUNE)->assertOk()
            ->assertSee('Junio 2026')
            ->assertSee(self::money(['$ 8.000.000', '$ 4.951.001', '$ 3.259.501', '$ 1.691.500']))
            ->assertSee('Disponible del presupuesto')
            ->assertSeeInOrder(['Hogar', self::money('$ 2.060.000 de $ 2.400.001 · 86 %'), self::money('Quedan $ 340.001')])
            ->assertSee(self::money('De lo gastado, $ 524.001 no apunta a ningún ítem del presupuesto.'))
            ->assertSee('Faltan 6 por pagar este mes.')
            ->assertSee('1 de 2')
            ->assertSee('Ver los 8 gastos de Junio 2026')
            ->assertSee('presupuesto/gastos?filters%5Bperiod%5D%5Bvalue%5D=2026-06', false)
            ->assertSeeInOrder(['Ana', self::money('$ 1.950.000,50'), self::money('$ 2.398.999,50'), self::money('$ 3.284.249'), 'Luis', self::money('$ 649.999,50'), self::money('$ 1.456.250')])
            ->assertSeeInOrder(['Por dueño', 'Ambos', self::money('gastado $ 3.033.500 de'), self::money('$ 3.900.001')])
            ->assertSeeInOrder(['Por tipo de gasto', 'Fijo', 'Variable', 'Provisión']);
    }

    public function test_spending_over_the_budget_is_said_so(): void
    {
        $this->household();
        Expense::create(['spent_on' => '2026-06-15', 'period' => self::JUNE, 'description' => 'Llantas', 'amount' => '900000', 'category_id' => Category::where('name', 'Transporte')->value('id')]);
        $this->login();

        $this->get('/presupuesto?mes='.self::JUNE)->assertOk()
            ->assertSeeInOrder(['Transporte', self::money('$ 1.048.000 de $ 500.000 · 210 %'), self::money('Pasado por $ 548.000')]);
    }

    public function test_another_month_has_the_same_budget_and_its_own_expenses(): void
    {
        $this->household();
        $this->login();

        $this->get('/presupuesto?mes=2026-07')->assertOk()
            ->assertSee('Julio 2026')
            ->assertSee(self::money('$ 4.951.001'))
            ->assertSee('Faltan 11 por pagar este mes.')
            ->assertDontSee('no apunta a ningún ítem');

        $this->assertSame(0, MonthSummary::report('2026-07')->spent);
    }

    public function test_the_arrows_move_one_month_and_a_bad_address_falls_back(): void
    {
        $this->household();
        $this->login();

        Livewire::withQueryParams(['mes' => self::JUNE])->test(MonthPage::class)
            ->callAction('nextMonth')->assertSet('period', '2026-07')
            ->callAction('previousMonth')->callAction('previousMonth')->assertSet('period', '2026-05');

        Livewire::withQueryParams(['mes' => 'junio'])->test(MonthPage::class)->assertSet('period', self::JUNE);
        $this->get('/presupuesto?mes=2026-13')->assertOk()->assertSee('Junio 2026');
    }

    public function test_an_inactive_line_leaves_the_budget(): void
    {
        $this->household();
        $this->item('Arriendo')->update(['is_active' => false]);

        $report = MonthSummary::report(self::JUNE);

        $this->assertSame(315100100, $report->budget);
        // Its expense is still spent; it just no longer pays a line.
        $this->assertSame(325950100, $report->spent);
        $this->assertSame(232400100, $report->unlinked);
    }

    // --- Typing expenses --------------------------------------------------------------------

    public function test_an_expense_is_added_from_the_month_page_into_that_month(): void
    {
        $this->household();
        $this->login();
        $food = Category::where('name', 'Alimentación')->value('id');

        Livewire::withQueryParams(['mes' => '2026-07'])->test(MonthPage::class)
            ->mountAction('addExpense')
            ->assertSchemaStateSet(['period' => '2026-07', 'spent_on' => '2026-06-21', 'person_id' => 0, 'kind' => ItemKind::Variable])
            ->fillForm(['description' => 'Mercado julio', 'amount' => 590000.5, 'category_id' => $food])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $expense = Expense::where('description', 'Mercado julio')->firstOrFail();
        $this->assertSame(['2026-07', '590000.50', null, ItemKind::Variable], [$expense->period, $expense->amount, $expense->person_id, $expense->kind]);
        $this->assertSame('2026-06-21', $expense->spent_on->toDateString());
    }

    public function test_registering_a_pending_line_opens_the_form_already_filled_in(): void
    {
        $this->household();
        $this->login();
        $course = $this->item('Curso de inglés');

        Livewire::withQueryParams(['mes' => self::JUNE])->test(MonthPage::class)
            ->mountAction(TestAction::make('payItem')->arguments(['item' => $course->id]))
            ->assertSchemaStateSet([
                'budget_item_id' => $course->id, 'description' => 'Curso de inglés', 'amount' => 200000.0,
                'category_id' => $course->category_id, 'kind' => ItemKind::Fixed, 'person_id' => $course->person_id, 'period' => self::JUNE,
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertSee('Faltan 5 por pagar este mes.');

        $this->assertSame(1, $course->expenses()->where('period', self::JUNE)->count());
    }

    public function test_choosing_a_budget_line_fills_in_category_kind_and_owner(): void
    {
        $this->household();
        $this->login();
        $insurance = $this->item('Seguro del carro');

        Livewire::test(ManageExpenses::class)
            ->mountAction('create')
            ->fillForm(['budget_item_id' => $insurance->id])
            ->assertSchemaStateSet([
                'description' => 'Seguro del carro', 'category_id' => $insurance->category_id, 'kind' => ItemKind::Provision, 'person_id' => $insurance->person_id,
            ])
            // A description already typed is kept.
            ->fillForm(['description' => 'Póliza anual', 'budget_item_id' => $this->item('Gimnasio')->id])
            ->assertSchemaStateSet(['description' => 'Póliza anual'])
            ->fillForm(['amount' => 2400000])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame($this->item('Gimnasio')->id, Expense::where('description', 'Póliza anual')->value('budget_item_id'));
    }

    public function test_amounts_are_typed_and_shown_with_thousands_separators(): void
    {
        $this->household();
        $this->login();
        $food = Category::where('name', 'Alimentación')->value('id');

        Livewire::test(ManageExpenses::class)
            ->callAction('create', ['description' => 'Mercado grande', 'amount' => '1.200.000', 'category_id' => $food])->assertHasNoActionErrors();
        Livewire::test(ManageExpenses::class)
            ->callAction('create', ['description' => 'Domicilio', 'amount' => '125.000,50', 'category_id' => $food])->assertHasNoActionErrors();
        Livewire::test(ManageExpenses::class)
            ->callAction('create', ['description' => 'Raro', 'amount' => 'mucho', 'category_id' => $food])->assertHasActionErrors(['amount']);

        $this->assertSame('1200000.00', Expense::where('description', 'Mercado grande')->value('amount'));
        $this->assertSame('125000.50', Expense::where('description', 'Domicilio')->value('amount'));

        // Editing opens with the amount formatted; saving it untouched keeps it to the cent.
        $expense = Expense::where('description', 'Domicilio')->firstOrFail();
        $edit = Livewire::test(ManageExpenses::class)->filterTable('period', $expense->period)->mountAction(TestAction::make('edit')->table($expense));
        $this->assertSame('125.000,50', $edit->get('mountedActions.0.data.amount'));
        $edit->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame('125000.50', $expense->fresh()->amount);

        // The live total of a budget line reads the formatted value.
        Livewire::test(ManageItems::class)
            ->callAction('create', ['description' => 'Colegio', 'units' => 1, 'unit_amount' => '1.350.000', 'category_id' => $food])->assertHasNoActionErrors();
        $this->assertSame('1350000.00', $this->item('Colegio')->amount);

        Livewire::test(ManagePeople::class)
            ->callAction('create', ['name' => 'Tere', 'monthly_income' => '4.500.000'])->assertHasNoActionErrors();
        $this->assertSame('4500000.00', Person::where('name', 'Tere')->value('monthly_income'));
    }

    public function test_an_expense_needs_its_basics(): void
    {
        $this->household();
        $this->login();

        Livewire::test(ManageExpenses::class)
            ->callAction('create', ['description' => '', 'amount' => 0, 'category_id' => null])
            ->assertHasActionErrors(['description', 'amount', 'category_id']);
    }

    public function test_the_expense_list_opens_on_the_current_month_with_its_total(): void
    {
        $this->household();
        Expense::create(['spent_on' => '2026-07-02', 'period' => '2026-07', 'description' => 'Peluquería', 'amount' => '45000', 'category_id' => Category::value('id')]);
        $this->login();

        // July is the latest month in use, so it is the default.
        $this->assertSame('2026-07', Period::default());
        $this->get('/presupuesto/gastos')->assertOk()->assertSee('Peluquería')->assertDontSee('Arriendo junio');
        // The link of the month page opens the list on that month.
        $this->get('/presupuesto/gastos?filters[period][value]='.self::JUNE)->assertOk()->assertSee('Arriendo junio')->assertDontSee('Peluquería');

        Livewire::test(ManageExpenses::class)
            ->filterTable('period', self::JUNE)
            ->assertCanSeeTableRecords(Expense::where('period', self::JUNE)->get())
            ->assertCountTableRecords(8)
            ->assertSee(self::money('$ 3.259.501'))
            ->filterTable('person_id', 0)
            ->assertCountTableRecords(5)
            ->filterTable('person_id', Person::where('name', 'Ana')->value('id'))
            ->assertCountTableRecords(2);
    }

    public function test_the_default_month_follows_the_latest_one_in_use(): void
    {
        $this->assertSame('2026-06', Period::default());

        $this->household();
        Carbon::setTestNow('2026-09-03');
        $this->assertSame('2026-09', Period::default());

        // Payday: the first expense of October is typed on September 28 and the rest follow.
        Carbon::setTestNow('2026-09-28');
        Expense::create(['spent_on' => '2026-09-28', 'period' => '2026-10', 'description' => 'Arriendo', 'amount' => '1', 'category_id' => Category::value('id')]);
        $this->assertSame('2026-10', Period::default());
        $this->assertSame('Octubre 2026', Period::label('2026-10'));
        $this->assertSame(['2026-12', '2026-11', '2026-10'], array_slice(array_keys(Period::options()), 0, 3));
        $this->assertSame('2025-09', array_key_last(Period::options()));
    }

    // --- The budget itself ------------------------------------------------------------------

    public function test_a_budget_line_is_units_times_value(): void
    {
        $this->household();
        $this->login();

        Livewire::test(ManageItems::class)
            ->mountAction('create')
            ->fillForm(['description' => 'Domicilios', 'units' => 2.5, 'unit_amount' => 33333.33, 'category_id' => Category::where('name', 'Alimentación')->value('id')])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $item = $this->item('Domicilios');
        $this->assertSame(['83333.33', null, ItemKind::Fixed, true, 12], [$item->amount, $item->person_id, $item->kind, $item->is_active, $item->sort_order]);

        $this->get('/presupuesto/items')->assertOk()->assertSee('Domicilios')->assertSee(self::money('2,5 × $ 33.333,33'));
    }

    public function test_deleting_a_budget_line_keeps_its_expenses(): void
    {
        $this->household();
        $rent = $this->item('Arriendo');
        $this->login();

        Livewire::test(ManageItems::class)->callAction(TestAction::make('delete')->table($rent));

        $this->assertNull(Item::find($rent->id));
        $this->assertNull(Expense::where('description', 'Arriendo junio')->firstOrFail()->budget_item_id);
    }

    public function test_a_category_or_person_in_use_cannot_be_deleted(): void
    {
        $this->household();
        $this->login();
        $used = Category::where('name', 'Hogar')->firstOrFail();
        $free = Category::create(['name' => 'Mascotas']);
        $guest = Person::create(['name' => 'Tere']);

        Livewire::test(ManageCategories::class)
            ->assertActionHidden(TestAction::make('delete')->table($used))
            ->callAction(TestAction::make('delete')->table($free));

        Livewire::test(ManagePeople::class)
            ->assertActionHidden(TestAction::make('delete')->table(Person::where('name', 'Ana')->firstOrFail()))
            ->callAction(TestAction::make('delete')->table($guest));

        $this->assertSame([null, null], [Category::find($free->id), Person::find($guest->id)]);
        $this->assertNotNull(Category::find($used->id));
    }

    public function test_people_have_an_income_and_names_that_mean_everybody_are_refused(): void
    {
        $this->login();

        Livewire::test(ManagePeople::class)
            ->callAction('create', ['name' => 'Ambos', 'monthly_income' => 1000])->assertHasActionErrors(['name']);

        Livewire::test(ManagePeople::class)
            ->callAction('create', ['name' => 'Ana', 'monthly_income' => 5000000])->assertHasNoActionErrors();
        Livewire::test(ManagePeople::class)
            ->callAction('create', ['name' => 'Ana', 'monthly_income' => 1])->assertHasActionErrors(['name']);

        $this->assertSame('Todos', Person::sharedLabel());
        Person::create(['name' => 'Luis']);
        $this->assertSame('Ambos', Person::sharedLabel());
    }

    // --- Importing from a spreadsheet -------------------------------------------------------

    public function test_the_budget_is_imported_from_pasted_rows(): void
    {
        $this->login();

        Livewire::test(ManageItems::class)
            ->callAction('importItems', ['rows' => implode("\n", [
                "Descripción\tUnidades\tValor Unidad\tTotal\tTipo de Gasto\tDueño\tCategoría",
                "Mercado\t2\t$ 600.000\t$ 1.200.000\tFijo\tAmbos\tAlimentación",
                "Seguro del carro\t1\t200000\t200000\tProvisión\tAna\tTransporte",
                "Almuerzos\t8\t25.000\t200.000\tVariable\tLuis\talimentación",
                "TOTAL MENSUAL\t\t\t1.600.000",
            ])])
            ->assertHasNoActionErrors();

        $this->assertSame(['Alimentación', 'Transporte'], Category::orderBy('sort_order')->pluck('name')->all());
        $this->assertSame(['Ana', 'Luis'], Person::orderBy('sort_order')->pluck('name')->all());
        $this->assertSame(['1200000.00', '200000.00', '200000.00'], Item::orderBy('sort_order')->pluck('amount')->all());

        $market = $this->item('Mercado');
        $this->assertSame([null, ItemKind::Fixed, '2.00'], [$market->person_id, $market->kind, $market->units]);
        $this->assertSame(ItemKind::Provision, $this->item('Seguro del carro')->kind);
    }

    public function test_expenses_are_imported_into_the_chosen_month_and_linked_by_name(): void
    {
        $this->household();
        $this->login();

        Livewire::test(ManageExpenses::class)
            ->callAction('importExpenses', ['period' => '2026-07', 'rows' => implode("\n", [
                "Fecha\tDescripción\tCategoría\tMonto\tTipo\tDueño\tÍtem Presupuesto",
                "29/06/2026\tArriendo julio\tHogar\t$ 1.800.000\tFijo\tAmbos\tArriendo",
                "30/06\tVeterinario\tMascotas\t95.000\tVariable\tLuis\t",
                "01/07/2026\tAlgo raro\tOcio\t12000\t\t\tNo existe",
            ])])
            ->assertHasNoActionErrors();

        $july = Expense::where('period', '2026-07')->orderBy('id')->get();
        $this->assertSame(['Arriendo julio', 'Veterinario', 'Algo raro'], $july->pluck('description')->all());
        $this->assertSame([$this->item('Arriendo')->id, null, null], $july->pluck('budget_item_id')->all());
        // The second row came without a year: it takes the one of the month it is charged to.
        $this->assertSame(['2026-06-29', '2026-06-30', '2026-07-01'], $july->map(fn (Expense $e): string => $e->spent_on->toDateString())->all());
        $this->assertSame([null, Person::where('name', 'Luis')->value('id'), null], $july->pluck('person_id')->all());
        $this->assertSame(ItemKind::Variable, $july[2]->kind);
        $this->assertTrue(Category::where('name', 'Mascotas')->exists());
        $this->assertSame(190700000, MonthSummary::report('2026-07')->spent);
    }

    public function test_one_bad_row_imports_nothing_and_says_which(): void
    {
        $this->household();
        $this->login();

        $page = Livewire::test(ManageExpenses::class)
            ->callAction('importExpenses', ['period' => '2026-07', 'rows' => "29/06/2026\tArriendo julio\tHogar\t1800000\n30/06/2026\tVeterinario\tMascotas\tcaro"])
            ->assertHasActionErrors(['rows']);

        $this->assertSame(['No se importó nada. Fila 2 (Veterinario): no se entiende el monto «caro».'], $page->errors()->all());

        Livewire::test(ManageItems::class)
            ->callAction('importItems', ['rows' => 'solo texto sin columnas'])
            ->assertHasActionErrors(['rows']);

        $this->assertSame(0, Expense::where('period', '2026-07')->count());
        $this->assertFalse(Category::where('name', 'Mascotas')->exists());
        $this->assertSame(11, Item::count());
    }
}
