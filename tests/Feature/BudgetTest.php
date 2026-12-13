<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Budget\Enums\ItemKind;
use App\Modules\Budget\Enums\ProposalStatus;
use App\Modules\Budget\Filament\Pages\MonthPage;
use App\Modules\Budget\Filament\Resources\Categories\Pages\ManageCategories;
use App\Modules\Budget\Filament\Resources\Expenses\Pages\ManageExpenses;
use App\Modules\Budget\Filament\Resources\Items\Pages\ManageItems;
use App\Modules\Budget\Filament\Resources\Members\Pages\ManageMembers;
use App\Modules\Budget\Filament\Resources\People\Pages\ManagePeople;
use App\Modules\Budget\Filament\Resources\Proposals\Pages\ManageProposals;
use App\Modules\Budget\Filament\Resources\Proposals\ProposalResource;
use App\Modules\Budget\Models\Category;
use App\Modules\Budget\Models\Expense;
use App\Modules\Budget\Models\Income;
use App\Modules\Budget\Models\Item;
use App\Modules\Budget\Models\Member;
use App\Modules\Budget\Models\Person;
use App\Modules\Budget\Models\Proposal;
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
            ->callAction('create', ['name' => 'Tere', 'incomes' => [['description' => 'Salario', 'amount' => '4.500.000', 'currency' => 'COP']]])->assertHasNoActionErrors();
        $this->assertSame('4500000.00', Person::where('name', 'Tere')->firstOrFail()->incomes()->value('amount'));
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
            ->callAction('create', ['name' => 'Ambos'])->assertHasActionErrors(['name']);

        Livewire::test(ManagePeople::class)
            ->callAction('create', ['name' => 'Ana', 'incomes' => [['description' => 'Salario', 'amount' => 5000000, 'currency' => 'COP']]])->assertHasNoActionErrors();
        Livewire::test(ManagePeople::class)
            ->callAction('create', ['name' => 'Ana'])->assertHasActionErrors(['name']);
        $this->assertSame(500000000, Person::where('name', 'Ana')->firstOrFail()->incomeCents());

        $this->assertSame('Todos', Person::sharedLabel());
        Person::create(['name' => 'Luis']);
        $this->assertSame('Ambos', Person::sharedLabel());
    }

    public function test_a_person_has_several_incomes_and_one_in_dollars_counts_in_pesos_at_its_rate(): void
    {
        $this->household();
        $this->login();

        // "4.000" in the rate field is four thousand, as in every money field of the panel.
        Livewire::test(ManagePeople::class)->callAction('create', ['name' => 'Nora', 'incomes' => [
            ['description' => 'Contrato', 'amount' => '2.000', 'currency' => 'USD', 'exchange_rate' => '4.000'],
            ['description' => 'Arriendo', 'amount' => '900.000', 'currency' => 'COP'],
        ]])->assertHasNoActionErrors();

        $nora = Person::where('name', 'Nora')->firstOrFail();
        $this->assertSame(
            [['Contrato', '2000.00', 'USD', '4000.00', '8000000.00'], ['Arriendo', '900000.00', 'COP', '1.00', '900000.00']],
            $nora->incomes->map(fn (Income $i): array => [$i->description, $i->amount, $i->currency, $i->exchange_rate, $i->base_amount])->all(),
        );
        $this->assertSame(890000000, $nora->incomeCents());

        // The month adds it in pesos, and says where it comes from.
        $this->assertSame(800000000 + 890000000, MonthSummary::report(self::JUNE)->income);
        $this->get('/presupuesto?mes='.self::JUNE)->assertOk()
            ->assertSee(self::money(['Contrato · US$ 2.000 × 4.000', '$ 8.000.000', 'Ingreso total', '$ 8.900.000']));
        Livewire::test(ManagePeople::class)->assertSee(self::money(['$ 8.900.000', 'Contrato US$ 2.000 × 4.000 · Arriendo $ 900.000', '$ 16.900.000']));

        // Editing opens with every amount formatted; a new rate changes the income, an untouched save does not.
        $edit = Livewire::test(ManagePeople::class)->mountAction(TestAction::make('edit')->table($nora));
        $rows = $edit->get('mountedActions.0.data.incomes');
        $key = array_key_first($rows);
        $this->assertSame([['2.000', '4.000'], ['900.000', '1']], array_values(array_map(fn (array $row): array => [$row['amount'], $row['exchange_rate']], $rows)));
        $edit->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame(890000000, $nora->fresh()->incomeCents());

        Livewire::test(ManagePeople::class)->mountAction(TestAction::make('edit')->table($nora))
            ->set("mountedActions.0.data.incomes.{$key}.exchange_rate", '4.150,50')
            ->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame(830100000 + 90000000, $nora->fresh()->incomeCents());

        // Turning an income in pesos into dollars asks for the rate: the 1 it carried is not kept.
        $rent = array_key_last($rows);
        Livewire::test(ManagePeople::class)->mountAction(TestAction::make('edit')->table($nora))
            ->set("mountedActions.0.data.incomes.{$rent}.currency", 'USD')
            ->assertSet("mountedActions.0.data.incomes.{$rent}.exchange_rate", null)
            ->callMountedAction()->assertHasActionErrors();
        $this->assertSame('COP', $nora->incomes()->where('description', 'Arriendo')->value('currency'));

        // Another currency needs its rate.
        Livewire::test(ManagePeople::class)
            ->callAction('create', ['name' => 'Otto', 'incomes' => [['description' => 'Contrato', 'amount' => '1.000', 'currency' => 'USD']]])
            ->assertHasActionErrors();
    }

    public function test_savings_are_a_kind_of_their_own(): void
    {
        $this->household();
        $this->login();
        $home = Category::where('name', 'Hogar')->value('id');

        Livewire::test(ManageItems::class)
            ->callAction('create', ['description' => 'Cuenta de ahorro', 'units' => 1, 'unit_amount' => '500.000', 'kind' => 'savings', 'category_id' => $home])
            ->assertHasNoActionErrors();
        Livewire::test(ManageItems::class)
            ->callAction('importItems', ['rows' => "Fondo de pensión\t1\t200000\t200000\tAhorro\tAna\tHogar"])->assertHasNoActionErrors();

        $this->assertSame([ItemKind::Savings, ItemKind::Savings], [$this->item('Cuenta de ahorro')->kind, $this->item('Fondo de pensión')->kind]);
        $this->assertSame(['budget' => 70000000, 'spent' => 0, 'items' => 2], MonthSummary::report(self::JUNE)->kinds['savings']);
        $this->get('/presupuesto?mes='.self::JUNE)->assertOk()->assertSeeInOrder(['Por tipo de gasto', 'Fijo', 'Variable', 'Provisión', 'Ahorro']);
    }

    // --- Relatives: who an expense was for ---------------------------------------------------

    public function test_an_expense_says_who_was_there_and_the_month_divides_it_among_them(): void
    {
        $this->household();
        $this->login();
        $food = Category::where('name', 'Alimentación')->value('id');

        foreach (['Lola', 'Tito', 'Abuela'] as $name) {
            Livewire::test(ManageMembers::class)->callAction('create', ['name' => $name])->assertHasNoActionErrors();
        }
        Livewire::test(ManageMembers::class)->callAction('create', ['name' => 'Lola'])->assertHasActionErrors(['name']);
        [$lola, $tito, $granny] = Member::ordered()->pluck('id')->all();
        $this->assertSame([1, 2, 3], Member::ordered()->pluck('sort_order')->all());

        // From the expenses list and from the month page: the same form, the same list of relatives.
        Livewire::test(ManageExpenses::class)->callAction('create', [
            'description' => 'Almuerzo familiar', 'amount' => '100.000', 'spent_on' => '2026-06-20', 'period' => self::JUNE,
            'category_id' => $food, 'member_ids' => [$lola, $tito, $granny],
        ])->assertHasNoActionErrors();
        Livewire::test(MonthPage::class, ['period' => self::JUNE])->mountAction('addExpense')
            ->fillForm(['description' => 'Helado', 'amount' => 20000, 'category_id' => $food, 'member_ids' => [$tito]])
            ->callMountedAction()->assertHasNoActionErrors();

        $lunch = Expense::where('description', 'Almuerzo familiar')->firstOrFail();
        $this->assertSame([$lola, $tito, $granny], $lunch->members->modelKeys());
        $this->assertSame([$tito], Expense::where('description', 'Helado')->firstOrFail()->members->modelKeys());

        // 100.000 among three (the odd peso's cent goes to the first) + 20.000 for Tito alone.
        $shares = MonthSummary::shares(self::JUNE);
        $this->assertSame([[$lola, 3333334, 1], [$tito, 5333333, 2], [$granny, 3333333, 1]], array_map(fn (array $row): array => [$row['id'], $row['cents'], $row['count']], $shares->rows));
        $this->assertSame(MonthSummary::report(self::JUNE)->spent, $shares->tagged + $shares->untagged);
        $this->get('/presupuesto?mes='.self::JUNE)->assertOk()
            ->assertSeeInOrder(self::money(['Por familiar', 'Lola', 'en 1 gasto', '$ 33.333,34', 'Tito', 'en 2 gastos', '$ 53.333,33', 'no tiene a nadie marcado']));

        // Editing opens with who was there ticked; unticking one saves it.
        $edit = Livewire::test(ManageExpenses::class)->filterTable('period', self::JUNE)->mountAction(TestAction::make('edit')->table($lunch));
        $this->assertEqualsCanonicalizing([$lola, $tito, $granny], $edit->get('mountedActions.0.data.member_ids'));
        $edit->fillForm(['member_ids' => [$lola]])->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame([$lola], $lunch->fresh()->members->modelKeys());

        // The list filters by relative.
        Livewire::test(ManageExpenses::class)->filterTable('period', self::JUNE)->filterTable('member', $tito)
            ->assertCanSeeTableRecords(Expense::where('description', 'Helado')->get())->assertCanNotSeeTableRecords([$lunch]);

        // Somebody on an expense cannot be deleted, only switched off: then they are not offered any more.
        Livewire::test(ManageMembers::class)
            ->assertActionHidden(TestAction::make('delete')->table(Member::find($lola)))
            ->assertActionVisible(TestAction::make('delete')->table(Member::find($granny)));
        Member::find($tito)->update(['is_active' => false]);
        $this->assertSame([$lola => 'Lola', $granny => 'Abuela'], Member::choices());
        $this->assertSame([$lola => 'Lola', $tito => 'Tito', $granny => 'Abuela'], Member::choices([$tito]));
    }

    // --- A person's own link -----------------------------------------------------------------

    public function test_a_personal_link_shows_the_month_and_what_is_sent_from_it_waits_for_approval(): void
    {
        $this->household();
        $ana = Person::where('name', 'Ana')->firstOrFail();
        $luis = Person::where('name', 'Luis')->firstOrFail();
        $food = Category::where('name', 'Alimentación')->value('id');
        $lola = Member::create(['name' => 'Lola', 'sort_order' => 1])->id;
        $tito = Member::create(['name' => 'Tito', 'sort_order' => 2])->id;
        Expense::where('period', self::JUNE)->first()->update(['notes' => 'Nota privada del dueño']);

        // No link until the owner creates one; then only that token opens it.
        $this->get('/h/'.str_repeat('a', 40))->assertNotFound();
        $this->login();
        Livewire::test(ManagePeople::class)->mountAction(TestAction::make('link')->table($ana))
            ->assertSchemaStateSet(['url' => $ana->fresh()->linkUrl()]);
        $token = $ana->fresh()->access_token;
        $this->assertSame(40, strlen($token));
        auth()->logout();

        $this->get("/h/{$token}?mes=".self::JUNE)->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSeeInOrder(['Este es el enlace de', 'Ana', 'Registrar un gasto', 'Junio 2026', 'Ingresos', 'Balance por persona', 'Gastos de Junio 2026', 'Arriendo junio'])
            ->assertSee(self::money('$ 8.000.000'))
            ->assertDontSee('Nota privada del dueño');
        $this->get("/h/{$token}?mes=cualquiera")->assertOk();

        // Sending an expense: it is a proposal in Ana's name, whatever the form says, and no expense yet.
        $spent = MonthSummary::report(self::JUNE)->spent;
        $form = ['description' => ' Mercado de la semana ', 'amount' => '185.500', 'spent_on' => '2026-06-20', 'category' => $food, 'members' => [$lola, 999], 'notes' => 'En efectivo', 'nonce' => str_repeat('n', 24), 'person_id' => $luis->id];
        $this->post("/h/{$token}/gastos", $form)->assertRedirect("/h/{$token}")->assertSessionHas('status');
        $this->post("/h/{$token}/gastos", $form)->assertRedirect("/h/{$token}");

        $proposal = Proposal::sole();
        $this->assertSame([$ana->id, 'Mercado de la semana', '185500.00', [$lola], true], [$proposal->person_id, $proposal->description, $proposal->amount, $proposal->member_ids, $proposal->isPending()]);
        $this->assertSame($spent, MonthSummary::report(self::JUNE)->spent);
        $this->get("/h/{$token}")->assertSeeInOrder(['Lo que enviaste', 'Mercado de la semana', 'Estaban: Lola', 'Por aprobar']);

        // What cannot be read is refused, and says why.
        $this->post("/h/{$token}/gastos", ['amount' => 'mucho', 'nonce' => str_repeat('x', 24)] + $form)->assertSessionHasErrorsIn('expense', ['amount']);
        $this->post("/h/{$token}/gastos", ['category' => 9999, 'nonce' => str_repeat('y', 24)] + $form)->assertSessionHasErrorsIn('expense', ['category']);
        $this->assertSame(1, Proposal::count());
        $this->followingRedirects()->post("/h/{$token}/gastos", ['amount' => 'mucho', 'nonce' => str_repeat('v', 24)] + $form)->assertOk()
            ->assertSee(['No entendí el valor', 'value="Mercado de la semana"', 'value="mucho"', 'value="En efectivo"'], false)
            ->assertSee('name="members[]" value="'.$lola.'" checked', false);

        // Only its sender takes it back, and only while it waits.
        $luis->newAccessToken();
        $this->post('/h/'.$luis->fresh()->access_token."/retirar/{$proposal->id}")->assertRedirect();
        $this->assertSame(1, Proposal::count());

        // The owner approves it in the panel: the form opens filled in, and what is saved is an expense.
        $this->login();
        $this->assertSame('1', ProposalResource::getNavigationBadge());
        Livewire::test(ManageProposals::class)->mountAction(TestAction::make('approve')->table($proposal))
            ->assertSchemaStateSet(['description' => 'Mercado de la semana', 'spent_on' => '2026-06-20', 'category_id' => $food, 'person_id' => 0, 'member_ids' => [$lola]])
            // The amount reaches the browser formatted: its mask would read "185500.00" as 18.550.000.
            ->assertSet('mountedActions.0.data.amount', '185.500')
            ->fillForm(['member_ids' => [$lola, $tito], 'person_id' => $ana->id])
            ->callMountedAction()->assertHasNoActionErrors();

        $expense = Expense::where('description', 'Mercado de la semana')->sole();
        $this->assertSame(['185500.00', $ana->id, [$lola, $tito], 'variable'], [$expense->amount, $expense->person_id, $expense->members->modelKeys(), $expense->kind->value]);
        $this->assertSame([ProposalStatus::Approved, $expense->id], [$proposal->fresh()->status, $proposal->fresh()->expense_id]);
        $this->assertNull($proposal->fresh()->approve(['description' => 'Otra vez']));
        $this->assertNull(ProposalResource::getNavigationBadge());

        // One that is not approved stays out, and its sender sees why. A withdrawn one is gone.
        auth()->logout();
        $this->post("/h/{$token}/gastos", ['description' => 'Zapatos', 'nonce' => str_repeat('z', 24)] + $form);
        $this->post("/h/{$token}/gastos", ['description' => 'Me equivoqué', 'nonce' => str_repeat('w', 24)] + $form);
        $this->post("/h/{$token}/retirar/".Proposal::where('description', 'Me equivoqué')->value('id'))->assertSessionHas('status', 'Retirado.');
        $this->login();
        Livewire::test(ManageProposals::class)
            ->callAction(TestAction::make('reject')->table(Proposal::where('description', 'Zapatos')->sole()), ['review_note' => 'Eso fue en mayo'])
            ->assertHasNoActionErrors();
        auth()->logout();
        $this->assertSame(0, Expense::whereIn('description', ['Zapatos', 'Me equivoqué'])->count());
        $this->get("/h/{$token}")->assertSeeInOrder(['Zapatos', 'Motivo: Eso fue en mayo', 'No aprobado'])->assertDontSee('Me equivoqué');

        // Changing the link kills the old one; switching it off closes the page.
        $ana->fresh()->newAccessToken();
        $this->get("/h/{$token}")->assertNotFound();
        $this->post("/h/{$token}/gastos", ['nonce' => str_repeat('q', 24)] + $form)->assertNotFound();
        $ana->fresh()->disableAccess();
        $this->assertNull($ana->fresh()->linkUrl());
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
