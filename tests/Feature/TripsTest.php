<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\User;
use App\Modules\Trips\Enums\ExpenseCategory;
use App\Modules\Trips\Enums\SplitMode;
use App\Modules\Trips\Enums\TripKind;
use App\Modules\Trips\Filament\Resources\Trips\Pages\CreateTrip;
use App\Modules\Trips\Filament\Resources\Trips\Pages\EditTrip;
use App\Modules\Trips\Filament\Resources\Trips\Pages\ListTrips;
use App\Modules\Trips\Filament\Resources\Trips\Pages\TripSettlement;
use App\Modules\Trips\Filament\Resources\Trips\RelationManagers\ExpensesRelationManager;
use App\Modules\Trips\Filament\Resources\Trips\RelationManagers\ParticipantsRelationManager;
use App\Modules\Trips\Filament\Resources\Trips\RelationManagers\PaymentsRelationManager;
use App\Modules\Trips\Filament\Resources\Trips\RelationManagers\ProposalsRelationManager;
use App\Modules\Trips\Filament\Resources\Trips\TripResource;
use App\Modules\Trips\Filament\Support\SplitEditor;
use App\Modules\Trips\Models\Expense;
use App\Modules\Trips\Models\ExpensePayer;
use App\Modules\Trips\Models\Participant;
use App\Modules\Trips\Models\Proposal;
use App\Modules\Trips\Models\Trip;
use App\Modules\Trips\Support\AccountAsOf;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Database\Seeders\PaipaSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class TripsTest extends TestCase
{
    use RefreshDatabase;

    private function paipa(): Trip
    {
        $this->seed(PaipaSeeder::class);

        return Trip::where('name', PaipaSeeder::NAME)->firstOrFail();
    }

    private function person(Trip $trip, string $name): Participant
    {
        return $trip->participants()->where('name', $name)->firstOrFail();
    }

    /** Money::format puts a non-breaking space after the symbol; here amounts are written with a plain one. */
    private static function money(string|array $text): string|array
    {
        return str_replace('$ ', "$\u{a0}", $text);
    }

    private function login(): User
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        return $user;
    }

    // --- Access -----------------------------------------------------------------------------

    public function test_everything_but_the_login_needs_a_session(): void
    {
        $trip = $this->paipa();

        foreach (['/', '/viajes', "/viajes/{$trip->id}", "/viajes/{$trip->id}/datos"] as $path) {
            $this->get($path)->assertRedirect('/login');
        }

        $this->get('/login')->assertOk();
    }

    public function test_the_logged_in_user_sees_the_trips(): void
    {
        $trip = $this->paipa();
        $this->login();

        $this->get('/viajes')->assertOk()->assertSee('Paipa 2026');
        $this->get("/viajes/{$trip->id}/datos")->assertOk();
    }

    // --- Money fields -----------------------------------------------------------------------

    public function test_amounts_are_typed_and_shown_with_thousands_separators(): void
    {
        $trip = $this->paipa();
        $this->login();
        [$carol, $nelson] = [$this->person($trip, 'Carol'), $this->person($trip, 'Nelson')];

        // The suggested payment opens with its amount formatted, cents included, and is saved exactly.
        $page = Livewire::test(TripSettlement::class, ['record' => $trip->id])
            ->mountAction(TestAction::make('registerPayment')->arguments(['from' => $carol->id, 'to' => $nelson->id, 'cents' => 59963125]));
        $this->assertSame('599.631,25', $page->get('mountedActions.0.data.amount'));
        $page->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame('599631.25', $trip->payments()->value('amount'));

        // Typed by hand, in the trip's currency and in another one.
        $manager = fn () => Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $trip, 'pageClass' => EditTrip::class]);
        $data = ['spent_on' => '2026-12-21', 'category' => ExpenseCategory::Food->value, 'paid_by_id' => $carol->id, 'split_mode' => 'all'];

        $manager()->callAction(TestAction::make('create')->table(), $data + ['description' => 'Cena', 'amount' => '1.250.300', 'currency' => 'COP'])->assertHasNoActionErrors();
        $manager()->callAction(TestAction::make('create')->table(), $data + ['description' => 'Museo', 'amount' => '12,50', 'currency' => 'EUR', 'exchange_rate' => 4500])->assertHasNoActionErrors();
        $manager()->callAction(TestAction::make('create')->table(), $data + ['description' => 'Raro', 'amount' => 'mucho', 'currency' => 'COP'])->assertHasActionErrors(['amount']);

        $this->assertSame('1250300.00', Expense::where('description', 'Cena')->value('amount'));
        $museum = Expense::where('description', 'Museo')->firstOrFail();
        $this->assertSame(['12.50', '56250.00'], [$museum->amount, $museum->base_amount]);

        // Every form that opens with an amount shows it formatted (the field's mask would misread "12.50").
        $edit = $manager()->mountAction(TestAction::make('edit')->table($museum));
        $this->assertSame('12,50', $edit->get('mountedActions.0.data.amount'));
        // An expense split among everybody opens as such, so it can be saved again as it is.
        $this->assertSame('all', $edit->get('mountedActions.0.data.split_mode'));
        $edit->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame('12.50', $museum->fresh()->amount);

        $proposal = Proposal::create([
            'trip_id' => $trip->id, 'participant_id' => $carol->id, 'kind' => 'expense', 'status' => 'pending', 'happened_on' => '2026-12-21',
            'description' => 'Peaje', 'category' => ExpenseCategory::Transport->value, 'from_participant_id' => $carol->id, 'amount' => '18400.50', 'nonce' => Str::random(20),
        ]);
        $approve = Livewire::test(ProposalsRelationManager::class, ['ownerRecord' => $trip, 'pageClass' => EditTrip::class])
            ->mountAction(TestAction::make('approve')->table($proposal));
        $this->assertSame('18.400,50', $approve->get('mountedActions.0.data.amount'));
    }

    // --- Settlement -------------------------------------------------------------------------

    public function test_the_database_gives_the_numbers_of_the_spreadsheet(): void
    {
        $trip = $this->paipa();
        $settlement = $trip->settlement();
        $cents = fn (string $name): int => $settlement->balance[$this->person($trip, $name)->id];

        $this->assertSame(410220000, $settlement->total);
        $this->assertSame(-40525000, $cents('Nicolás'));
        $this->assertSame(108755625, $cents('Diana'));
        $this->assertSame(59963125, $cents('Nelson'));
        $this->assertSame(-64096875, $cents('Eliana'));
        $this->assertSame(-64096875, $cents('Carol'));
        $this->assertSame(['lodging' => 410220000], $trip->categoryTotals());
    }

    public function test_the_settlement_screen_shows_balances_and_transfers(): void
    {
        $trip = $this->paipa();
        $this->login();

        $this->get("/viajes/{$trip->id}")
            ->assertOk()
            ->assertSeeInOrder(self::money(['Total del viaje', '$ 4.102.200', 'Por persona', '$ 512.775']))
            ->assertSeeInOrder(self::money(['Quién le paga a quién', 'Nicolás', 'Diana', '$ 405.250', 'Eliana', '$ 640.968,75', 'Carol', '$ 41.337,50', 'Nelson', '$ 599.631,25']))
            ->assertSee(self::money('Le deben $ 1.087.556,25'))
            ->assertSee(self::money('Debe $ 405.250'))
            ->assertSee(self::money('$ 1.687.187,50'));
    }

    public function test_a_suggested_transfer_can_be_registered_as_a_payment(): void
    {
        $trip = $this->paipa();
        $this->login();
        $nicolas = $this->person($trip, 'Nicolás');
        $diana = $this->person($trip, 'Diana');

        Livewire::test(TripSettlement::class, ['record' => $trip->id])
            ->callAction(TestAction::make('registerPayment')->arguments(['from' => $nicolas->id, 'to' => $diana->id, 'cents' => 40525000]))
            ->assertHasNoActionErrors();

        $payment = $trip->payments()->sole();
        $this->assertSame($nicolas->id, $payment->from_participant_id);
        $this->assertSame($diana->id, $payment->to_participant_id);
        $this->assertSame('405250.00', $payment->amount);

        $settlement = $trip->settlement();
        $this->assertSame(0, $settlement->balance[$nicolas->id]);
        $this->assertSame(68230625, $settlement->balance[$diana->id]);
    }

    public function test_a_line_of_the_settlement_can_be_adjusted_edited_and_put_back(): void
    {
        $trip = $this->paipa();
        $this->login();
        $carol = $this->person($trip, 'Carol');
        $nelson = $this->person($trip, 'Nelson');
        $diana = $this->person($trip, 'Diana');
        $page = fn () => Livewire::test(TripSettlement::class, ['record' => $trip->id]);

        // Starts from the automatic line (Carol → Nelson 599.631,25) and changes only the amount.
        $page()
            ->mountAction(TestAction::make('adjustTransfer')->arguments(['from' => $carol->id, 'to' => $nelson->id, 'cents' => 59963125]))
            ->assertActionDataSet(['from_participant_id' => $carol->id, 'to_participant_id' => $nelson->id])
            ->setActionData(['amount' => 640968.75])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $planned = $trip->plannedTransfers()->sole();
        $this->assertSame('640968.75', $planned->amount);
        $this->assertSame(-64096875, $trip->settlement()->balance[$carol->id], 'Adjusting is not paying.');
        $this->assertContains(['from' => $nelson->id, 'to' => $diana->id, 'cents' => 4133750], $trip->settlement()->transfers);
        $this->get("/viajes/{$trip->id}")->assertOk()->assertSee('Ajustado')->assertSee('Volver a automático');

        // Editing changes the same row, here who receives.
        $page()
            ->callAction(TestAction::make('adjustTransfer')->arguments(['transfer' => $planned->id]), ['to_participant_id' => $diana->id])
            ->assertHasNoActionErrors();
        $this->assertSame($diana->id, $trip->plannedTransfers()->sole()->to_participant_id);

        // An adjustment of another trip is out of reach.
        $other = Trip::create(['name' => 'Otro']);
        Livewire::test(TripSettlement::class, ['record' => $other->id])
            ->callAction(TestAction::make('resetTransfer')->arguments(['transfer' => $planned->id]));
        $this->assertSame(1, $trip->plannedTransfers()->count());

        $page()->callAction(TestAction::make('resetTransfer')->arguments(['transfer' => $planned->id]));
        $this->assertSame(0, $trip->plannedTransfers()->count());
        $this->assertCount(4, $trip->settlement()->transfers);
    }

    public function test_paying_an_adjusted_line_turns_it_into_a_payment(): void
    {
        $trip = $this->paipa();
        $this->login();
        $carol = $this->person($trip, 'Carol');
        $nelson = $this->person($trip, 'Nelson');
        $planned = $trip->plannedTransfers()->create(['from_participant_id' => $carol->id, 'to_participant_id' => $nelson->id, 'amount' => '600000']);

        Livewire::test(TripSettlement::class, ['record' => $trip->id])
            ->callAction(TestAction::make('registerPayment')->arguments(['from' => $carol->id, 'to' => $nelson->id, 'cents' => 60000000, 'transfer' => $planned->id]))
            ->assertHasNoActionErrors();

        $this->assertSame(0, $trip->plannedTransfers()->count());
        $this->assertSame('600000.00', $trip->payments()->sole()->amount);
        $this->assertSame(-4096875, $trip->settlement()->balance[$carol->id]);
    }

    public function test_the_read_only_page_shows_adjusted_lines_without_buttons(): void
    {
        $trip = $this->paipa();
        $trip->plannedTransfers()->create([
            'from_participant_id' => $this->person($trip, 'Carol')->id, 'to_participant_id' => $this->person($trip, 'Nelson')->id, 'amount' => '640968.75',
        ]);
        $trip->newShareToken();

        $this->get("/v/{$trip->share_token}")->assertOk()
            ->assertSeeInOrder(['Carol', 'Nelson', self::money('$ 640.968,75')])
            ->assertDontSee('Ajustar')->assertDontSee('Ajustado')->assertDontSee('Volver a automático');
    }

    public function test_paying_part_of_an_adjusted_line_leaves_the_rest_agreed(): void
    {
        $trip = $this->paipa();
        $carol = $this->person($trip, 'Carol');
        $nelson = $this->person($trip, 'Nelson');
        $trip->plannedTransfers()->create(['from_participant_id' => $carol->id, 'to_participant_id' => $nelson->id, 'amount' => '600000']);

        $trip->payments()->create(['from_participant_id' => $carol->id, 'to_participant_id' => $nelson->id, 'amount' => '250000', 'paid_on' => '2026-12-24']);

        $this->assertSame('350000.00', $trip->plannedTransfers()->sole()->amount);
    }

    // --- Instalment split among several ------------------------------------------------------

    public function test_an_instalment_is_proposed_from_the_settlement_and_saved_as_one_payment_each(): void
    {
        $trip = $this->paipa();
        $this->login();
        $id = fn (string $name): int => $this->person($trip, $name)->id;

        // Carol owes 41.337,50 to Diana and 599.631,25 to Nelson. She hands over 300.000.
        Livewire::test(TripSettlement::class, ['record' => $trip->id])
            ->mountAction('splitPayment')
            ->setActionData(['from_participant_id' => $id('Carol'), 'amount' => 300000])
            ->assertActionDataSet(fn (array $data): bool => (float) $data['split'][$id('Diana')] === 41337.5
                && (float) $data['split'][$id('Nelson')] === 258662.5
                && $data['split'][$id('Nicolás')] === null)
            // She prefers 100.000 for Diana: the sum no longer matches until Nelson's part is fixed too.
            ->setActionData(['split' => [$id('Diana') => 100000]])
            ->callMountedAction()
            ->assertHasActionErrors(['amount'])
            ->setActionData(['split' => [$id('Diana') => 100000, $id('Nelson') => 200000]])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame(
            [$id('Diana') => '100000.00', $id('Nelson') => '200000.00'],
            $trip->payments()->where('from_participant_id', $id('Carol'))->orderBy('to_participant_id')->pluck('amount', 'to_participant_id')->all(),
        );
        $this->assertSame(-64096875 + 30000000, $trip->settlement()->balance[$id('Carol')]);
    }

    public function test_an_instalment_never_pays_the_person_who_hands_it_over(): void
    {
        $trip = $this->paipa();
        $this->login();
        $carol = $this->person($trip, 'Carol');

        Livewire::test(TripSettlement::class, ['record' => $trip->id])
            ->callAction('splitPayment', [
                'from_participant_id' => $carol->id, 'amount' => 1000, 'split' => [$carol->id => 1000],
            ]);

        $this->assertSame(0, $trip->payments()->count());
    }

    // --- The whole table -------------------------------------------------------------------

    public function test_the_whole_table_can_be_edited_and_put_back_to_automatic(): void
    {
        $trip = $this->paipa();
        $this->login();
        $id = fn (string $name): int => $this->person($trip, $name)->id;
        $page = fn () => Livewire::test(TripSettlement::class, ['record' => $trip->id]);

        // Opens with the automatic lines; Eliana and Carol swap who they pay.
        $page()
            ->mountAction('editTable')
            ->assertActionDataSet(fn (array $data): bool => (float) $data['grid'][$id('Nicolás')][$id('Diana')] === 405250.0
                && (float) $data['grid'][$id('Carol')][$id('Nelson')] === 599631.25
                && $data['grid'][$id('Eliana')][$id('Nelson')] === null)
            ->setActionData(['grid' => [
                $id('Nicolás') => [$id('Diana') => 405250, $id('Nelson') => null],
                $id('Eliana') => [$id('Diana') => 41337.5, $id('Nelson') => 599631.25],
                $id('Carol') => [$id('Diana') => 640968.75, $id('Nelson') => null],
            ]])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        // Only the boxes that changed are fixed: Nicolás → Diana was left as proposed and stays automatic.
        $settlement = $trip->settlement();
        $fixed = array_map(fn (array $t): array => array_diff_key($t, ['id' => 0]), $settlement->fixed);
        $this->assertCount(3, $fixed);
        $this->assertContains(['from' => $id('Eliana'), 'to' => $id('Nelson'), 'cents' => 59963125], $fixed);
        $this->assertContains(['from' => $id('Carol'), 'to' => $id('Diana'), 'cents' => 64096875], $fixed);
        $this->assertSame([['from' => $id('Nicolás'), 'to' => $id('Diana'), 'cents' => 40525000]], $settlement->transfers);

        // Emptying a fixed box gives it back to the app.
        $page()->callAction('editTable', ['grid' => [
            $id('Nicolás') => [$id('Diana') => 405250, $id('Nelson') => null],
            $id('Eliana') => [$id('Diana') => null, $id('Nelson') => 599631.25],
            $id('Carol') => [$id('Diana') => 640968.75, $id('Nelson') => null],
        ]])->assertHasNoActionErrors();
        $this->assertCount(2, $trip->settlement()->fixed);
        $this->assertSame(0, array_sum($trip->settlement()->balance));

        $page()->callAction('resetAllTransfers');
        $this->assertSame(0, $trip->plannedTransfers()->count());
    }

    public function test_saving_the_table_untouched_fixes_nothing_so_it_keeps_following_new_expenses(): void
    {
        $trip = $this->paipa();
        $this->login();
        $nicolas = $this->person($trip, 'Nicolás');

        Livewire::test(TripSettlement::class, ['record' => $trip->id])->callAction('editTable')->assertHasNoActionErrors();
        $this->assertSame(0, $trip->plannedTransfers()->count());

        // Nicolás pays 2.000.000 more for everybody: he stops owing and nobody is left paying him back
        // through a stale line.
        (new Expense(['trip_id' => $trip->id]))->saveWithShares([
            'spent_on' => '2026-12-22', 'description' => 'Termales', 'category' => ExpenseCategory::Activities,
            'paid_by_id' => $nicolas->id, 'amount' => '2000000', 'currency' => 'COP',
        ]);
        $settlement = $trip->settlement();
        $this->assertSame([], $settlement->fixed);
        $this->assertNotContains($nicolas->id, array_column($settlement->transfers, 'from'));
    }

    public function test_the_table_counts_agreements_that_have_no_box_in_it(): void
    {
        $trip = $this->paipa();
        $this->login();
        $id = fn (string $name): int => $this->person($trip, $name)->id;
        // Eliana and Carol both owe: an agreement between them is outside "who owes → who is owed".
        $trip->plannedTransfers()->create(['from_participant_id' => $id('Eliana'), 'to_participant_id' => $id('Carol'), 'amount' => '100000']);

        $page = Livewire::test(TripSettlement::class, ['record' => $trip->id])->mountAction('editTable');
        $page->assertMountedActionModalSee(['Ya acordado fuera de esta tabla', 'Eliana → Carol'])
            // Eliana has 100.000 less to pay in the table, Carol 100.000 more.
            ->assertMountedActionModalSee([self::money('Eliana debe $ 540.968,75'), self::money('Carol debe $ 740.968,75')])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        // Saving the table as proposed keeps the outside agreement and fixes nothing else.
        $settlement = $trip->settlement();
        $this->assertSame(1, $trip->plannedTransfers()->count());
        $this->assertSame($id('Carol'), $trip->plannedTransfers()->sole()->to_participant_id);
        $this->assertSame(168718750 + 10000000, $settlement->pendingCents());
    }

    public function test_buttons_that_do_not_apply_are_not_shown(): void
    {
        $trip = $this->paipa();
        $this->login();

        $this->get("/viajes/{$trip->id}")->assertOk()
            ->assertSee('Editar tabla')->assertDontSee('Todo automático')->assertDontSee('Apagar enlace')
            ->assertSee('Crear fondo común')->assertDontSee('Aportar al fondo');
    }

    // --- Common fund -----------------------------------------------------------------------

    public function test_the_common_fund_collects_pays_and_says_what_to_give_back(): void
    {
        $this->login();
        $trip = Trip::create(['name' => 'Finca']);
        $ana = $trip->participants()->create(['name' => 'Ana', 'weight' => 1, 'is_me' => true]);
        $beto = $trip->participants()->create(['name' => 'Beto', 'weight' => 2]);
        $page = fn () => Livewire::test(TripSettlement::class, ['record' => $trip->id]);

        $page()->assertActionHidden('contribute')->callAction('openFund');
        $fund = $trip->fund();
        $this->assertNotNull($fund);
        $this->assertSame('0.00', $fund->weight);

        // 300.000 to collect: by people, Ana 100.000 and Beto 200.000.
        $page()
            ->mountAction('contribute')
            ->setActionData(['total' => 300000])
            ->assertActionDataSet(fn (array $data): bool => (float) $data['split'][$ana->id] === 100000.0 && (float) $data['split'][$beto->id] === 200000.0)
            ->callMountedAction()
            ->assertHasNoActionErrors();
        $this->assertSame(2, $trip->payments()->where('to_participant_id', $fund->id)->count());

        // The fund pays the market; nobody else paid anything.
        (new Expense(['trip_id' => $trip->id]))->saveWithShares([
            'spent_on' => '2026-12-05', 'description' => 'Mercado', 'category' => ExpenseCategory::Food,
            'paid_by_id' => $fund->id, 'amount' => '240000', 'currency' => 'COP',
        ]);

        $settlement = $trip->settlement();
        $this->assertSame(0, $settlement->share[$fund->id], 'The fund never has a share of an expense.');
        $this->assertSame(8000000, $settlement->share[$ana->id]);
        // 60.000 left in the fund: back to each one by what is theirs ("me" first).
        $this->assertSame([
            ['from' => $fund->id, 'to' => $ana->id, 'cents' => 2000000],
            ['from' => $fund->id, 'to' => $beto->id, 'cents' => 4000000],
        ], $settlement->transfers);

        $this->get("/viajes/{$trip->id}")->assertOk()
            ->assertSeeInOrder(['Fondo común', 'En caja', self::money('$ 60.000'), 'Aportó Ana', self::money('$ 100.000')])
            ->assertDontSee('Crear fondo común');
        $this->get("/viajes/{$trip->id}/datos")->assertOk();
        $this->get('/viajes')->assertOk();
    }

    public function test_the_fund_is_not_a_person_in_the_forms(): void
    {
        $this->login();
        $trip = $this->paipa();
        $fund = $trip->openFund();
        $this->assertSame($fund->id, $trip->openFund()->id, 'One fund per trip.');
        $this->assertSame(5, $trip->people()->count());
        $this->assertSame(800, $trip->totalWeight());

        // A custom split cannot give the fund a share, and the fund has no row.
        Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $trip, 'pageClass' => EditTrip::class])
            ->mountAction(TestAction::make('create')->table())
            ->setActionData(['split_mode' => 'weights'])
            ->assertActionDataSet(fn (array $data): bool => ! array_key_exists($fund->id, $data['split']));

        $expense = (new Expense(['trip_id' => $trip->id]))->saveWithShares([
            'spent_on' => '2026-12-21', 'description' => 'Peaje', 'category' => ExpenseCategory::Transport,
            'paid_by_id' => $fund->id, 'amount' => '20000', 'currency' => 'COP',
        ], [$fund->id => 1, $this->person($trip, 'Carol')->id => 1]);
        $this->assertSame([$this->person($trip, 'Carol')->id], $expense->shares()->pluck('participant_id')->all());

        // A contribution that does not add up to the total is refused.
        Livewire::test(TripSettlement::class, ['record' => $trip->id])
            ->callAction('contribute', ['total' => 100000, 'split' => [$this->person($trip, 'Carol')->id => 30000]])
            ->assertHasActionErrors(['total']);
    }

    // --- Typing a trip in -------------------------------------------------------------------

    public function test_participants_expenses_and_payments_are_added_from_the_trip(): void
    {
        $this->login();
        $trip = Trip::create(['name' => 'Fin de semana']);
        $manager = fn (string $class) => Livewire::test($class, ['ownerRecord' => $trip, 'pageClass' => EditTrip::class]);

        foreach ([['Ana', 1, true], ['Beto', 2, false]] as [$name, $weight, $isMe]) {
            $manager(ParticipantsRelationManager::class)
                ->callAction(TestAction::make('create')->table(), ['person_id' => Person::create(['name' => $name])->id, 'weight' => $weight, 'is_me' => $isMe])
                ->assertHasNoActionErrors();
        }
        $ana = $this->person($trip, 'Ana');
        $beto = $this->person($trip, 'Beto');

        $manager(ExpensesRelationManager::class)
            ->callAction(TestAction::make('create')->table(), [
                'description' => 'Mercado', 'spent_on' => '2026-12-05', 'category' => ExpenseCategory::Food->value,
                'amount' => 90000, 'currency' => 'COP', 'paid_by_id' => $ana->id, 'split_mode' => 'all',
            ])
            ->assertHasNoActionErrors();

        // Split by people: Ana 1, Beto 2 → Beto owes 60.000 of the 90.000 Ana paid.
        $this->assertSame([['from' => $beto->id, 'to' => $ana->id, 'cents' => 6000000]], $trip->settlement()->transfers);

        $manager(PaymentsRelationManager::class)
            ->callAction(TestAction::make('create')->table(), [
                'from_participant_id' => $beto->id, 'to_participant_id' => $ana->id, 'amount' => 60000, 'paid_on' => '2026-12-06',
            ])
            ->assertHasNoActionErrors();

        $this->assertSame([], $trip->settlement()->transfers);
    }

    public function test_an_expense_can_leave_someone_out(): void
    {
        $this->login();
        $trip = $this->paipa();
        $nicolas = $this->person($trip, 'Nicolás');
        $diana = $this->person($trip, 'Diana');
        $weights = $trip->participants()->pluck('id')->mapWithKeys(fn (int $id) => [$id => 0])->all();

        Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $trip, 'pageClass' => EditTrip::class])
            ->callAction(TestAction::make('create')->table(), [
                'description' => 'Cena de dos', 'spent_on' => '2026-12-21', 'category' => ExpenseCategory::Food->value,
                'amount' => 100000, 'currency' => 'COP', 'paid_by_id' => $diana->id, 'split_mode' => 'weights',
                'split' => [$nicolas->id => 1, $diana->id => 1] + $weights,
            ])
            ->assertHasNoActionErrors();

        $expense = Expense::where('description', 'Cena de dos')->sole();
        $this->assertEqualsCanonicalizing([$nicolas->id, $diana->id], $expense->shares()->pluck('participant_id')->all());
        // Nicolás owed 405.250 and now half of the dinner too.
        $this->assertSame(-40525000 - 5000000, $trip->settlement()->balance[$nicolas->id]);
    }

    public function test_editing_an_expense_keeps_its_split_until_it_is_changed(): void
    {
        $this->login();
        $trip = $this->paipa();
        $nicolas = $this->person($trip, 'Nicolás');
        $diana = $this->person($trip, 'Diana');
        $expense = (new Expense(['trip_id' => $trip->id]))->saveWithShares([
            'spent_on' => '2026-12-21', 'description' => 'Cena de dos', 'category' => ExpenseCategory::Food,
            'paid_by_id' => $diana->id, 'amount' => '100000', 'currency' => 'COP',
        ], [$nicolas->id => 1, $diana->id => 1.5]);
        $shares = fn (): array => $expense->shares()->orderBy('participant_id')->pluck('weight', 'participant_id')->all();
        $manager = fn () => Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $trip, 'pageClass' => EditTrip::class]);

        // The form opens with the split the expense has, so saving another field does not lose it.
        $manager()
            ->mountAction(TestAction::make('edit')->table($expense))
            ->assertActionDataSet(fn (array $data): bool => $data['split_mode'] === 'weights'
                && (float) $data['split'][$diana->id] === 1.5
                && $data['split'][$this->person($trip, 'Carol')->id] === null)
            ->setActionData(['description' => 'Cena de Nico y Diana'])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame('Cena de Nico y Diana', $expense->refresh()->description);
        $this->assertSame([$nicolas->id => '1.00', $diana->id => '1.50'], $shares());

        $manager()->callAction(TestAction::make('edit')->table($expense), ['split_mode' => 'all'])->assertHasNoActionErrors();

        $this->assertSame([], $shares());
    }

    public function test_switching_off_split_among_all_starts_from_the_trip_weights(): void
    {
        $this->login();
        $trip = $this->paipa();
        $diana = $this->person($trip, 'Diana');

        // Otherwise the fields would come up empty and the expense would silently go back to "everybody".
        Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $trip, 'pageClass' => EditTrip::class])
            ->mountAction(TestAction::make('create')->table())
            ->assertActionDataSet(['split_mode' => 'all', 'currency' => 'COP', 'paid_by_id' => $this->person($trip, 'Nicolás')->id])
            ->setActionData(['split_mode' => 'weights'])
            ->assertActionDataSet(fn (array $data): bool => (float) $data['split'][$diana->id] === 2.25)
            ->setActionData([
                'description' => 'Termales', 'spent_on' => '2026-12-22', 'category' => ExpenseCategory::Activities->value, 'amount' => 80000,
            ])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $this->assertSame(5, Expense::where('description', 'Termales')->sole()->shares()->count());
    }

    public function test_an_expense_can_be_split_by_exact_amounts_with_the_rest_handed_out(): void
    {
        $this->login();
        $trip = $this->paipa();
        $id = fn (string $name): int => $this->person($trip, $name)->id;

        Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $trip, 'pageClass' => EditTrip::class])
            ->mountAction(TestAction::make('create')->table())
            ->setActionData([
                'description' => 'Asado', 'spent_on' => '2026-12-22', 'category' => ExpenseCategory::Food->value,
                'amount' => 100000, 'paid_by_id' => $id('Diana'), 'split_mode' => 'amounts',
            ])
            ->assertActionDataSet(fn (array $data): bool => array_filter($data['split']) === [])
            ->setActionData(['split' => [$id('Nicolás') => 60000]])
            // Mismatch: 60.000 of 100.000.
            ->callMountedAction()
            ->assertHasActionErrors(['split_mode'])
            ->callAction(TestAction::make(SplitEditor::actionName('split'))->schemaComponent(SplitEditor::actionsKey('split')))
            ->assertActionDataSet(fn (array $data): bool => (float) $data['split'][$id('Diana')] === 15000.0
                && (float) $data['split'][$id('Nelson')] === 8333.34)
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $expense = Expense::where('description', 'Asado')->sole();
        $this->assertSame(SplitMode::Amounts, $expense->split_mode);
        $this->assertSame('60000.00', $expense->shares()->where('participant_id', $id('Nicolás'))->value('weight'));
        // Nicolás owed 405.250 and now 60.000 more; Diana paid 100.000 and 15.000 of it is hers.
        $settlement = $trip->settlement();
        $this->assertSame(-40525000 - 6000000, $settlement->balance[$id('Nicolás')]);
        $this->assertSame(108755625 + 10000000 - 1500000, $settlement->balance[$id('Diana')]);
        $this->assertSame(0, array_sum($settlement->balance));
    }

    public function test_an_expense_can_be_split_by_percentages_that_add_up_to_100(): void
    {
        $this->login();
        $trip = $this->paipa();
        $nicolas = $this->person($trip, 'Nicolás');
        $nelson = $this->person($trip, 'Nelson');
        $data = [
            'description' => 'Taxi', 'spent_on' => '2026-12-22', 'category' => ExpenseCategory::Transport->value,
            'amount' => 50000, 'paid_by_id' => $nelson->id, 'split_mode' => 'percent',
        ];
        $manager = fn () => Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $trip, 'pageClass' => EditTrip::class]);

        $manager()->callAction(TestAction::make('create')->table(), $data + ['split' => [$nicolas->id => 70, $nelson->id => 20]])
            ->assertHasActionErrors(['split_mode']);
        $manager()->callAction(TestAction::make('create')->table(), $data + ['split' => [$nicolas->id => 70, $nelson->id => 30]])
            ->assertHasNoActionErrors();

        $expense = Expense::where('description', 'Taxi')->sole();
        $this->assertSame(SplitMode::Percent, $expense->split_mode);
        $this->assertSame(-40525000 - 3500000, $trip->settlement()->balance[$nicolas->id]);

        // Opening it again shows the same percentages.
        $manager()->mountAction(TestAction::make('edit')->table($expense))
            ->assertActionDataSet(fn (array $data): bool => $data['split_mode'] === 'percent' && (float) $data['split'][$nicolas->id] === 70.0);
    }

    public function test_the_form_asks_for_the_rate_of_an_expense_in_another_currency(): void
    {
        $this->login();
        $trip = $this->paipa();
        $data = [
            'description' => 'Hotel Santander', 'spent_on' => '2026-06-11', 'category' => ExpenseCategory::Lodging->value,
            'amount' => 90, 'currency' => 'EUR', 'paid_by_id' => $this->person($trip, 'Nicolás')->id,
        ];
        $manager = fn () => Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $trip, 'pageClass' => EditTrip::class]);

        $manager()->callAction(TestAction::make('create')->table(), $data)->assertHasActionErrors(['exchange_rate']);
        $this->assertSame(0, Expense::where('description', 'Hotel Santander')->count());

        $manager()->callAction(TestAction::make('create')->table(), $data + ['exchange_rate' => 4350.5])->assertHasNoActionErrors();
        $this->assertSame('391545.00', Expense::where('description', 'Hotel Santander')->sole()->base_amount);
    }

    public function test_an_expense_in_another_currency_counts_at_its_rate(): void
    {
        $trip = Trip::create(['name' => 'España', 'base_currency' => 'COP']);
        $me = $trip->participants()->create(['name' => 'Nicolás']);

        $expense = (new Expense(['trip_id' => $trip->id]))->saveWithShares([
            'spent_on' => '2026-06-11', 'description' => 'Hotel Santander', 'category' => ExpenseCategory::Lodging,
            'paid_by_id' => $me->id, 'amount' => '90', 'currency' => 'EUR', 'exchange_rate' => '4350.5',
        ]);

        $this->assertSame('391545.00', $expense->base_amount);
        $this->assertSame(39154500, $trip->settlement()->total);
        $this->assertSame(self::money('$ 391.545'), Money::format($trip->settlement()->total));
    }

    public function test_a_participant_with_movements_cannot_be_deleted_but_the_trip_can(): void
    {
        $trip = $this->paipa();
        $carol = $this->person($trip, 'Carol');
        $this->assertFalse($carol->hasMovements());
        $this->assertTrue($this->person($trip, 'Diana')->hasMovements());

        $trip->delete();

        $this->assertSame(0, Participant::count());
        $this->assertSame(0, Expense::count());
    }

    // --- Read-only link ---------------------------------------------------------------------

    public function test_the_link_is_off_until_it_is_switched_on(): void
    {
        $trip = $this->paipa();
        $this->assertNull($trip->shareUrl());

        $this->login();
        Livewire::test(TripSettlement::class, ['record' => $trip->id])->callAction('share');

        $this->assertSame(40, strlen($trip->refresh()->share_token));
    }

    public function test_switching_the_link_on_asks_nothing_and_it_stays_there_to_copy(): void
    {
        $trip = $this->paipa();
        $this->login();

        // One click: no window warning about a link that does not exist yet.
        $page = Livewire::test(TripSettlement::class, ['record' => $trip->id])
            ->mountAction('share')->assertActionNotMounted();
        $url = $trip->refresh()->shareUrl();
        $this->assertNotNull($url);
        $page->assertSee($url)->assertSee('Copiar');

        // Coming back later shows the same link.
        $this->get("/viajes/{$trip->id}")->assertOk()->assertSee($url);
        $this->assertSame($url, $trip->refresh()->shareUrl());

        // Replacing it does ask, and changes nothing until confirmed.
        $page = Livewire::test(TripSettlement::class, ['record' => $trip->id])
            ->mountAction('share')->assertActionMounted('share')->assertMountedActionModalSee('El enlace actual deja de funcionar');
        $this->assertSame($url, $trip->refresh()->shareUrl());
        $page->callMountedAction();
        $this->assertNotSame($url, $trip->refresh()->shareUrl());
    }

    public function test_the_link_shows_the_trip_without_a_session_and_cannot_be_indexed(): void
    {
        $trip = $this->paipa();
        $trip->newShareToken();

        $this->get("/v/{$trip->share_token}")
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('Paipa 2026')
            ->assertSee(self::money('Le deben $ 1.087.556,25'))
            ->assertSee('Pago de la reservación del hotel Diani')
            ->assertDontSee('Registrar pago');
    }

    public function test_an_old_or_switched_off_link_stops_working(): void
    {
        $trip = $this->paipa();
        $trip->newShareToken();
        $old = $trip->share_token;

        $trip->newShareToken();
        $this->get("/v/{$old}")->assertNotFound();
        $this->get("/v/{$trip->share_token}")->assertOk();

        $trip->disableShare();
        $this->get("/v/{$trip->share_token}")->assertNotFound();
        $this->get('/v/'.str_repeat('a', 40))->assertNotFound();
    }

    // --- Personal links and what participants send ------------------------------------------

    /** @return array{0: Trip, 1: Participant, 2: string} the trip, Carol with her link on, and her page */
    private function carol(): array
    {
        $trip = $this->paipa();
        $carol = $this->person($trip, 'Carol');
        $carol->newAccessToken();

        return [$trip, $carol, "/p/{$carol->access_token}"];
    }

    private function expenseForm(Trip $trip, array $changes = []): array
    {
        return $changes + [
            'nonce' => Str::random(24),
            'description' => 'Almuerzo en Paipa',
            'amount' => '120.000',
            'happened_on' => '2026-01-05',
            'category' => 'food',
            'paid_by' => $this->person($trip, 'Carol')->id,
            'split' => $trip->people()->pluck('weight', 'id')->all(),
        ];
    }

    private function paymentForm(Participant $to, array $changes = []): array
    {
        return $changes + ['nonce' => Str::random(24), 'to' => $to->id, 'amount' => '599.631,25', 'happened_on' => '2026-01-06'];
    }

    public function test_a_participant_sees_their_own_account_from_their_link(): void
    {
        [$trip, $carol, $page] = $this->carol();
        $trip->expenses()->first()->update(['notes' => 'Nota privada del dueño']);

        $this->get($page)
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSeeInOrder(self::money(['Esta es la cuenta de', 'Carol', 'Carol, así va tu cuenta', 'Debes $ 640.968,75', 'Te corresponde', '$ 640.968,75']))
            // Their own row in the trip's summary is marked, and only theirs.
            ->assertSeeInOrder(['Saldo de cada uno', 'Eliana', 'Carol', 'Tú'])
            ->assertSeeInOrder(self::money(['Le pagas a', 'Diana', '$ 41.337,50', 'Registrar un pago', 'Le pagas a', 'Nelson', '$ 599.631,25']))
            ->assertSee('value="599.631,25"', false)
            ->assertSee('Registrar un gasto')
            ->assertSeeInOrder(self::money(['Resumen del viaje', 'Total del viaje', 'Le deben $ 1.087.556,25']))
            ->assertDontSee('Nota privada del dueño')
            ->assertDontSee('Registrar pago');

        $diana = $this->person($trip, 'Diana');
        $diana->newAccessToken();
        $this->get("/p/{$diana->access_token}")->assertOk()
            ->assertSee(self::money('Te deben $ 1.087.556,25'))
            ->assertSeeInOrder(['Carol', 'te paga'])
            ->assertDontSee('Registrar un pago');
    }

    public function test_an_old_or_switched_off_personal_link_stops_working_and_the_fund_has_none(): void
    {
        [$trip, $carol, $page] = $this->carol();

        $carol->newAccessToken();
        $this->get($page)->assertNotFound();
        $this->post("{$page}/gastos", $this->expenseForm($trip))->assertNotFound();
        $this->get("/p/{$carol->access_token}")->assertOk();

        $carol->disableAccess();
        $this->assertNull($carol->statementUrl());
        $this->assertSame(0, Proposal::count());

        $fund = $trip->openFund();
        $fund->newAccessToken();
        $this->assertNull($fund->fresh()->access_token);
        $fund->forceFill(['access_token' => str_repeat('f', 40)])->save();
        $this->get('/p/'.str_repeat('f', 40))->assertNotFound();
    }

    public function test_an_expense_sent_by_a_participant_waits_for_approval(): void
    {
        [$trip, $carol, $page] = $this->carol();
        $before = $trip->settlement();

        $this->post("{$page}/gastos", $this->expenseForm($trip))->assertRedirect($page)->assertSessionHas('status');

        $proposal = Proposal::sole();
        $this->assertTrue($proposal->isPending());
        $this->assertSame('120000.00', $proposal->amount, '"120.000" is 120 thousand, not 120.');
        $this->assertSame($carol->id, $proposal->participant_id);
        $this->assertNull($proposal->split, 'Nobody changed is stored as "everybody".');

        $this->assertSame(3, $trip->expenses()->count());
        $this->assertSame($before->total, $trip->settlement()->total);
        $this->assertSame($before->balance, $trip->settlement()->balance);

        $this->get($page)->assertSeeInOrder(self::money(['Lo que enviaste', 'Almuerzo en Paipa', '$ 120.000', 'Por aprobar', 'Retirar']))
            ->assertSee(self::money('Total del viaje'))->assertSee(self::money('$ 4.102.200'));

        $expense = $proposal->approve();
        $this->assertSame('Almuerzo en Paipa', $expense->description);
        $this->assertSame($carol->id, $expense->paid_by_id);
        $this->assertSame(ExpenseCategory::Food, $expense->category);
        $this->assertSame(0, $expense->shares()->count());
        $this->assertSame($before->total + 12000000, $trip->settlement()->total);
        // Carol pays 1.25 of 8 people: 120.000 − 18.750 comes off her debt.
        $this->assertSame(-64096875 + 12000000 - 1875000, $trip->settlement()->balance[$carol->id]);

        $this->assertNull($proposal->approve(), 'Approving twice does nothing.');
        $this->assertFalse($proposal->reject('tarde'));
        $this->assertSame(4, $trip->expenses()->count());
        $this->get($page)->assertDontSee('Lo que enviaste');
    }

    public function test_an_expense_can_name_another_payer_and_only_some_people(): void
    {
        [$trip, $carol, $page] = $this->carol();
        $nelson = $this->person($trip, 'Nelson');
        $eliana = $this->person($trip, 'Eliana');
        $fund = $trip->openFund();

        $this->post("{$page}/gastos", $this->expenseForm($trip, [
            'paid_by' => $nelson->id, 'amount' => '100000', 'split' => [$carol->id => '1,25', $eliana->id => '1.25', $this->person($trip, 'Diana')->id => '0', $nelson->id => '', $fund->id => '1', 999999 => '1'],
        ]))->assertSessionHasNoErrors();

        $proposal = Proposal::sole();
        $this->assertSame([$eliana->id => '1.25', $carol->id => '1.25'], $proposal->split, 'The fund, strangers, zeros and blanks never enter a split.');
        $this->assertSame($carol->id, $proposal->participant_id);

        $expense = $proposal->approve();
        $this->assertSame($nelson->id, $expense->paid_by_id);
        $this->assertSame(SplitMode::Weights, $expense->split_mode);
        $this->assertEqualsCanonicalizing([$carol->id, $eliana->id], $expense->shares()->pluck('participant_id')->all());
        $this->assertSame(-64096875 - 5000000, $trip->settlement()->balance[$carol->id]);
    }

    public function test_an_expense_can_say_how_many_people_each_one_pays_for(): void
    {
        [$trip, $carol, $page] = $this->carol();
        $nicolas = $this->person($trip, 'Nicolás');
        $diana = $this->person($trip, 'Diana');

        $this->get($page)->assertSee('name="split['.$diana->id.']"', false)->assertSee('value="2,25"', false);

        $this->post("{$page}/gastos", $this->expenseForm($trip, [
            'amount' => '110.000', 'split' => [$nicolas->id => '1,5', $diana->id => '1.25', $carol->id => '0'],
        ]))->assertSessionHasNoErrors();

        $proposal = Proposal::sole();
        $this->assertSame([$nicolas->id => '1.50', $diana->id => '1.25'], $proposal->split);
        $this->get($page)->assertSee('entre Nicolás (1,5), Diana (1,25)');

        $expense = $proposal->approve();
        $this->assertSame(SplitMode::Weights, $expense->split_mode);
        $this->assertEquals([$nicolas->id => '1.50', $diana->id => '1.25'], $expense->shares()->pluck('weight', 'participant_id')->all());

        // 110.000 over 2,75 people: 40.000 each. Carol paid it all and has no part in it.
        $settlement = $trip->settlement();
        $this->assertSame(-40525000 - 6000000, $settlement->balance[$nicolas->id]);
        $this->assertSame(108755625 - 5000000, $settlement->balance[$diana->id]);
        $this->assertSame(-64096875 + 11000000, $settlement->balance[$carol->id]);
    }

    public function test_a_bad_expense_form_is_refused_with_a_message(): void
    {
        [$trip, $carol, $page] = $this->carol();
        $stranger = Trip::create(['name' => 'Otro'])->participants()->create(['name' => 'Ajeno']);

        $bad = [
            'amount' => [['amount' => '0'], ['amount' => 'ciento veinte'], ['amount' => '12.34.56']],
            'paid_by' => [['paid_by' => $stranger->id]],
            'split' => [['split' => []], ['split' => [$stranger->id => '1']], ['split' => [$carol->id => '0']], ['split' => [$carol->id => 'dos']], ['split' => [$carol->id => '1.234']], ['split' => [$carol->id => '-1']]],
            'description' => [['description' => '']],
            'category' => [['category' => 'nope']],
            'happened_on' => [['happened_on' => 'ayer']],
        ];

        $this->withoutMiddleware(ThrottleRequests::class);
        foreach ($bad as $field => $cases) {
            foreach ($cases as $changes) {
                $this->post("{$page}/gastos", $this->expenseForm($trip, $changes))
                    ->assertRedirect($page)->assertSessionHasErrorsIn('expense', [$field]);
            }
        }
        $this->assertSame(0, Proposal::count());

        // The form comes back open, with what was typed.
        $this->followingRedirects()->post("{$page}/gastos", $this->expenseForm($trip, ['amount' => 'ciento veinte']))
            ->assertSee('No entendí el valor')->assertSee('value="Almuerzo en Paipa"', false);
    }

    public function test_the_same_form_sent_twice_creates_one_row_and_there_is_a_cap(): void
    {
        [$trip, $carol, $page] = $this->carol();

        $form = $this->expenseForm($trip);
        $this->post("{$page}/gastos", $form)->assertSessionHas('status');
        $this->post("{$page}/gastos", $form)->assertSessionHas('status')->assertSessionHasNoErrors();
        $this->assertSame(1, Proposal::count());

        $this->withoutMiddleware(ThrottleRequests::class);
        for ($i = 1; $i < Proposal::MAX_PENDING; $i++) {
            $this->post("{$page}/gastos", $this->expenseForm($trip))->assertSessionHasNoErrors();
        }
        $this->post("{$page}/gastos", $this->expenseForm($trip))->assertSessionHasErrorsIn('expense', ['nonce']);
        $this->assertSame(Proposal::MAX_PENDING, Proposal::count());
        $this->get($page)->assertSee('Tienes muchos envíos por aprobar')->assertDontSee('Enviar gasto');
    }

    public function test_sending_is_limited_per_link_and_needs_no_csrf_token(): void
    {
        [$trip, $carol, $page] = $this->carol();

        $this->assertContains('p/*', app(PreventRequestForgery::class)->getExcludedPaths());

        for ($i = 0; $i < 10; $i++) {
            $this->post("{$page}/gastos", $this->expenseForm($trip))->assertRedirect($page);
        }
        $this->post("{$page}/gastos", $this->expenseForm($trip))->assertTooManyRequests();

        // Another link from the same IP is not held back.
        $diana = $this->person($trip, 'Diana');
        $diana->newAccessToken();
        $this->post("/p/{$diana->access_token}/gastos", $this->expenseForm($trip))->assertRedirect();
    }

    public function test_a_payment_notice_waits_for_approval_and_is_one_per_line(): void
    {
        [$trip, $carol, $page] = $this->carol();
        $nelson = $this->person($trip, 'Nelson');
        $diana = $this->person($trip, 'Diana');
        $planned = $trip->plannedTransfers()->create(['from_participant_id' => $carol->id, 'to_participant_id' => $nelson->id, 'amount' => '599631.25']);

        // Whatever the form says, the payer is the owner of the link.
        $this->post("{$page}/pagos", $this->paymentForm($nelson, ['from' => $diana->id, 'from_participant_id' => $diana->id]))
            ->assertRedirect($page)->assertSessionHasNoErrors();

        $proposal = Proposal::sole();
        $this->assertSame([$carol->id, $nelson->id, '599631.25'], [$proposal->from_participant_id, $proposal->to_participant_id, $proposal->amount]);
        $this->assertSame(0, $trip->payments()->count());
        $this->assertSame(-64096875, $trip->settlement()->balance[$carol->id]);
        $this->assertSame(1, $trip->plannedTransfers()->count());

        // The line shows the notice instead of the button; the other line keeps its button.
        $this->get($page)->assertSeeInOrder(['Nelson', 'Aviso enviado · por aprobar', 'Diana', 'Registrar un pago']);
        $this->post("{$page}/pagos", $this->paymentForm($nelson))->assertSessionHasErrorsIn('payment', ['to']);
        $this->post("{$page}/pagos", $this->paymentForm($carol))->assertSessionHasErrorsIn('payment', ['to']);
        $this->post("{$page}/pagos", $this->paymentForm($nelson, ['to' => 999999]))->assertSessionHasErrorsIn('payment', ['to']);
        $this->assertSame(1, Proposal::count());

        $this->login();
        $this->get("/viajes/{$trip->id}")->assertOk()
            ->assertSee('Aviso de pago por aprobar')->assertSee('Hay 1 movimiento enviado por un participante');

        $payment = $proposal->approve();
        $this->assertSame('599631.25', $payment->amount);
        $this->assertSame(-64096875 + 59963125, $trip->settlement()->balance[$carol->id]);
        $this->assertSame(0, $trip->plannedTransfers()->count(), 'Paying an adjusted line uses it up.');
        $this->get("/viajes/{$trip->id}")->assertDontSee('Aviso de pago por aprobar')->assertDontSee('por aprobar. Todavía');
    }

    public function test_a_participant_can_withdraw_only_their_own_pending_items(): void
    {
        [$trip, $carol, $page] = $this->carol();
        $diana = $this->person($trip, 'Diana');
        $diana->newAccessToken();

        $this->post("{$page}/gastos", $this->expenseForm($trip));
        $this->post("{$page}/gastos", $this->expenseForm($trip, ['description' => 'Peajes']));
        [$lunch, $tolls] = Proposal::orderBy('id')->get()->all();

        $this->post("/p/{$diana->access_token}/retirar/{$lunch->id}")->assertRedirect();
        $this->assertSame(2, Proposal::count());

        $tolls->reject('Eso lo pagó el fondo');
        $this->post("{$page}/retirar/{$tolls->id}");
        $this->assertSame(2, Proposal::count(), 'Only what is still pending can be taken back.');
        $this->get($page)->assertSeeInOrder(['Peajes', 'Motivo: Eso lo pagó el fondo', 'No aprobado']);

        $this->post("{$page}/retirar/{$lunch->id}")->assertSessionHas('status', 'Retirado.');
        $this->assertSame([$tolls->id], Proposal::pluck('id')->all());
    }

    public function test_the_owner_approves_with_corrections_or_rejects_from_the_panel(): void
    {
        [$trip, $carol, $page] = $this->carol();
        $nelson = $this->person($trip, 'Nelson');
        $eliana = $this->person($trip, 'Eliana');
        $this->post("{$page}/gastos", $this->expenseForm($trip));
        $this->post("{$page}/gastos", $this->expenseForm($trip, ['description' => 'Peajes', 'amount' => '50000']));
        [$lunch, $tolls] = Proposal::orderBy('id')->get()->all();

        $this->login();
        $this->get('/viajes')->assertOk();
        $this->assertSame('2', TripResource::getNavigationBadge());
        $this->assertSame('2', ProposalsRelationManager::getBadge($trip, EditTrip::class));
        $this->get("/viajes/{$trip->id}/datos?relation=".EditTrip::PROPOSALS_TAB)->assertOk()->assertSee('Por aprobar');

        $tab = fn () => Livewire::test(ProposalsRelationManager::class, ['ownerRecord' => $trip, 'pageClass' => EditTrip::class]);

        $tab()->assertCanSeeTableRecords([$lunch, $tolls])
            ->mountAction(TestAction::make('approve')->table($lunch))
            ->assertActionDataSet(['description' => 'Almuerzo en Paipa', 'from_participant_id' => $carol->id])
            ->setActionData(['amount' => 90000, 'from_participant_id' => $nelson->id, 'split' => [$carol->id => 1.5, $eliana->id => 1.25]])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $expense = $trip->expenses()->where('description', 'Almuerzo en Paipa')->sole();
        $this->assertSame(['90000.00', $nelson->id], [$expense->amount, $expense->paid_by_id]);
        $this->assertEquals([$carol->id => '1.50', $eliana->id => '1.25'], $expense->shares()->pluck('weight', 'participant_id')->all());

        $tab()->assertCanNotSeeTableRecords([$lunch])
            ->callAction(TestAction::make('reject')->table($tolls), ['review_note' => 'Ya estaba registrado'])
            ->assertHasNoActionErrors();

        $this->assertSame('Ya estaba registrado', $tolls->fresh()->review_note);
        $this->assertSame(0, $trip->expenses()->where('description', 'Peajes')->count());
        $this->assertNull(ProposalsRelationManager::getBadge($trip, EditTrip::class));
    }

    public function test_approving_a_split_nobody_is_left_in_fails_without_creating_anything(): void
    {
        [$trip, $carol, $page] = $this->carol();
        $guest = $trip->participants()->create(['name' => 'Invitado']);
        $this->post("{$page}/gastos", $this->expenseForm($trip, ['split' => [$guest->id => '1']]))->assertSessionHasNoErrors();
        $proposal = Proposal::sole();

        $this->assertTrue($guest->hasMovements(), 'Somebody in a pending item cannot be deleted from the panel.');
        $proposal->update(['split' => [999999 => '1.00']]);

        try {
            $proposal->approve();
            $this->fail('It should not enter the accounts.');
        } catch (\DomainException $problem) {
            $this->assertStringContainsString('no queda nadie del viaje', $problem->getMessage());
        }

        $this->assertTrue($proposal->fresh()->isPending());
        $this->assertSame(3, $trip->expenses()->count());

        $trip->delete();
        $this->assertSame(0, Proposal::count());
    }

    public function test_the_owner_hands_out_personal_links_from_the_participants_tab(): void
    {
        $trip = $this->paipa();
        $trip->openFund();
        $carol = $this->person($trip, 'Carol');
        $this->login();

        $tab = fn () => Livewire::test(ParticipantsRelationManager::class, ['ownerRecord' => $trip, 'pageClass' => EditTrip::class]);

        $tab()->mountAction(TestAction::make('link')->table($carol))
            ->assertActionDataSet(fn (array $data): bool => $data['url'] === $carol->fresh()->statementUrl() && $data['url'] !== null);
        $first = $carol->fresh()->access_token;
        $this->assertSame(40, strlen($first));

        $tab()->callAction(TestAction::make('rotateLink')->table($carol));
        $this->assertNotSame($first, $carol->fresh()->access_token);

        $tab()->callAction(TestAction::make('stopLink')->table($carol));
        $this->assertNull($carol->fresh()->access_token);

        $tab()->callAction(TestAction::make('openLinks')->table());
        $this->assertSame(0, $trip->people()->whereNull('access_token')->count());
        $this->assertNull($trip->fund()->access_token);
        $this->assertSame(5, $trip->people()->distinct()->count('access_token'));
    }

    public function test_the_owner_approves_a_payment_notice_seeing_what_the_line_owes(): void
    {
        [$trip, $carol, $page] = $this->carol();
        $nelson = $this->person($trip, 'Nelson');
        $diana = $this->person($trip, 'Diana');
        $this->post("{$page}/pagos", $this->paymentForm($nelson));
        $this->post("{$page}/pagos", $this->paymentForm($diana, ['amount' => '41.337,50']));
        [$toNelson, $toDiana] = Proposal::orderBy('id')->get()->all();

        $this->login();
        $tab = fn () => Livewire::test(ProposalsRelationManager::class, ['ownerRecord' => $trip, 'pageClass' => EditTrip::class]);

        $tab()->mountAction(TestAction::make('approve')->table($toNelson))
            ->assertActionDataSet(['from_participant_id' => $carol->id, 'to_participant_id' => $nelson->id])
            ->assertMountedActionModalSee(self::money('Hoy la liquidación dice que Carol le debe $ 599.631,25 a Nelson.'))
            ->setActionData(['amount' => 500000])
            ->callMountedAction()
            ->assertHasNoActionErrors();

        $payment = $trip->payments()->sole();
        $this->assertSame([$carol->id, $nelson->id, '500000.00'], [$payment->from_participant_id, $payment->to_participant_id, $payment->amount]);

        // The owner had already typed Carol's payment to Diana by hand: the form warns before counting it twice.
        $trip->payments()->create(['paid_on' => '2026-01-06', 'from_participant_id' => $carol->id, 'to_participant_id' => $diana->id, 'amount' => '41337.50']);
        $tab()->mountAction(TestAction::make('approve')->table($toDiana))
            ->assertMountedActionModalSee('no tiene nada pendiente entre los dos');
    }

    public function test_approving_several_at_once_skips_the_one_that_cannot_enter(): void
    {
        [$trip, $carol, $page] = $this->carol();
        $this->post("{$page}/gastos", $this->expenseForm($trip));
        $this->post("{$page}/gastos", $this->expenseForm($trip, ['description' => 'Peajes', 'amount' => '50000']));
        [$lunch, $tolls] = Proposal::orderBy('id')->get()->all();
        $lunch->update(['split' => [999999 => '1.00']]);

        $this->login();
        Livewire::test(ProposalsRelationManager::class, ['ownerRecord' => $trip, 'pageClass' => EditTrip::class])
            ->selectTableRecords([$lunch->id, $tolls->id])
            ->callAction(TestAction::make('approveSelected')->table()->bulk())
            ->assertHasNoActionErrors()
            ->assertNotified('No se pudo aprobar');

        $this->assertTrue($lunch->fresh()->isPending());
        $this->assertFalse($tolls->fresh()->isPending());
        $this->assertSame(['Peajes'], $trip->expenses()->where('category', 'food')->pluck('description')->all());
    }

    // --- Expenses paid by several people ----------------------------------------------------

    private function expensesTab(Trip $trip)
    {
        return Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $trip, 'pageClass' => EditTrip::class]);
    }

    /** @param  array<int, string>  $payers  participant id => amount as typed */
    private function sharedExpense(array $payers, array $changes = []): array
    {
        return $changes + [
            'description' => 'Asado', 'spent_on' => '2026-12-22', 'category' => ExpenseCategory::Food->value,
            'amount' => '100.000', 'currency' => 'COP', 'split_mode' => 'all', 'several_payers' => true,
            'payers' => collect($payers)->map(fn (string $amount, int $id): array => ['participant_id' => $id, 'amount' => $amount])->values()->all(),
        ];
    }

    /** @return array<int, string> */
    private function paidRows(Expense $expense): array
    {
        return $expense->payers()->pluck('amount', 'participant_id')->all();
    }

    public function test_an_expense_can_be_paid_by_several_people(): void
    {
        $this->login();
        $trip = $this->paipa();
        [$diana, $carol, $nelson] = [$this->person($trip, 'Diana'), $this->person($trip, 'Carol'), $this->person($trip, 'Nelson')];
        $before = $trip->settlement();
        $create = TestAction::make('create')->table();

        // Does not add up, somebody twice, only one row.
        $page = $this->expensesTab($trip)->callAction($create, $this->sharedExpense([$carol->id => '40.000', $diana->id => '50.000']))->assertHasActionErrors(['payers']);
        $this->assertSame([self::money('Lo que puso cada uno suma $ 90.000 y el gasto es de $ 100.000.')], $page->errors()->all());
        $twice = ['payers' => [['participant_id' => $diana->id, 'amount' => '60.000'], ['participant_id' => $diana->id, 'amount' => '40.000']]];
        $this->expensesTab($trip)->callAction($create, $this->sharedExpense([], $twice))->assertHasActionErrors();
        $this->expensesTab($trip)->callAction($create, $this->sharedExpense([$diana->id => '100.000']))->assertHasActionErrors(['payers']);
        $this->assertSame(0, ExpensePayer::count());

        $this->expensesTab($trip)->callAction($create, $this->sharedExpense([$carol->id => '40.000', $diana->id => '60.000']))->assertHasNoActionErrors();

        $expense = Expense::where('description', 'Asado')->sole();
        $this->assertSame([$carol->id => '40000.00', $diana->id => '60000.00'], $this->paidRows($expense));
        $this->assertSame($diana->id, $expense->paid_by_id, 'Whoever put in the most.');

        $after = $trip->settlement();
        $this->assertSame($before->total + 10000000, $after->total);
        $this->assertSame($before->paid[$carol->id] + 4000000, $after->paid[$carol->id]);
        $this->assertSame($before->paid[$diana->id] + 6000000, $after->paid[$diana->id]);
        $this->assertSame(0, array_sum($after->balance));

        // The list says it, and its filter finds both of them.
        $this->expensesTab($trip)->assertSee(self::money('Carol $ 40.000, Diana $ 60.000'))
            ->filterTable('paid_by_id', $carol->id)->assertCanSeeTableRecords([$expense])
            ->filterTable('paid_by_id', $nelson->id)->assertCanNotSeeTableRecords([$expense]);

        $trip->newShareToken();
        $this->get("/v/{$trip->share_token}")->assertOk()->assertSee(self::money('pagó Carol $ 40.000, Diana $ 60.000'));

        $this->assertTrue($carol->hasMovements(), 'Somebody who paid a part cannot be deleted.');
        $trip->delete();
        $this->assertSame([0, 0], [ExpensePayer::count(), Participant::count()]);
    }

    public function test_editing_keeps_the_payers_and_can_go_back_to_one(): void
    {
        $this->login();
        $trip = $this->paipa();
        [$diana, $carol] = [$this->person($trip, 'Diana'), $this->person($trip, 'Carol')];
        $expense = (new Expense(['trip_id' => $trip->id]))->saveWithShares([
            'spent_on' => '2026-12-22', 'description' => 'Asado', 'category' => ExpenseCategory::Food, 'amount' => '100000',
        ], null, SplitMode::Weights, [$carol->id => '40000.50', $diana->id => '59999.50']);
        $edit = TestAction::make('edit')->table($expense);

        $page = $this->expensesTab($trip)->mountAction($edit);
        $this->assertSame(['40.000,50', '59.999,50'], array_column($page->get('mountedActions.0.data.payers'), 'amount'));
        $page->setActionData(['description' => 'Asado del sábado'])->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame('Asado del sábado', $expense->refresh()->description);
        $this->assertSame([$carol->id => '40000.50', $diana->id => '59999.50'], $this->paidRows($expense));

        // A new amount asks for the payers again.
        $this->expensesTab($trip)->callAction($edit, ['amount' => '120.000'])->assertHasActionErrors(['payers']);

        $this->expensesTab($trip)->callAction($edit, ['several_payers' => false, 'paid_by_id' => $carol->id])->assertHasNoActionErrors();
        $this->assertSame([], $this->paidRows($expense));
        $this->assertSame([$carol->id => 10000000], $expense->fresh()->paidCents());

        // Switching it on starts from whoever was the only payer.
        $page = $this->expensesTab($trip)->mountAction($edit)->set('mountedActions.0.data.several_payers', true);
        $this->assertSame([$carol->id, null], array_column($page->get('mountedActions.0.data.payers'), 'participant_id'));
    }

    public function test_several_payers_in_another_currency_add_up_exactly_and_the_fund_can_be_one(): void
    {
        $this->login();
        $trip = $this->paipa();
        $carol = $this->person($trip, 'Carol');
        $fund = $trip->openFund();

        $this->expensesTab($trip)->callAction(TestAction::make('create')->table(), $this->sharedExpense(
            [$fund->id => '33,33', $carol->id => '66,68'],
            ['amount' => '100,01', 'currency' => 'EUR', 'exchange_rate' => 4350.123457],
        ))->assertHasNoActionErrors();

        $expense = Expense::where('description', 'Asado')->sole();
        $this->assertSame([$fund->id => '33.33', $carol->id => '66.68'], $this->paidRows($expense));
        $this->assertSame(Money::toCents($expense->base_amount), array_sum($expense->paidCents()));
        $this->assertSame(0, array_sum($trip->settlement()->balance));
        $this->assertSame("Fondo común €\u{a0}33,33, Carol €\u{a0}66,68", $expense->payersLabel());
    }

    public function test_a_participant_can_send_an_expense_paid_by_several(): void
    {
        [$trip, $carol, $page] = $this->carol();
        $diana = $this->person($trip, 'Diana');
        $before = $trip->settlement();
        $this->get($page)->assertSee('¿Pagaron entre varios?')->assertSee('name="payers['.$diana->id.']"', false);

        $send = fn (array $payers, array $changes = []) => $this->post("{$page}/gastos", $this->expenseForm($trip, ['payers' => $payers] + $changes));
        $send([$carol->id => '60.000', $diana->id => '50.000'])->assertSessionHasErrorsIn('expense', ['payers']);
        $send([$carol->id => 'la mitad', $diana->id => '60.000'])->assertSessionHasErrorsIn('expense', ['payers']);
        $send([$carol->id => ['x'], $diana->id => '120.000'])->assertSessionHasErrorsIn('expense', ['payers']);
        $send([$carol->id => '60.000', 999999 => '60.000'])->assertSessionHasErrorsIn('expense', ['payers']);
        $this->assertSame(0, Proposal::count());

        $send([$carol->id => '50.000', $diana->id => '70.000', 999999 => '5'])->assertSessionHasNoErrors();
        $proposal = Proposal::sole();
        $this->assertEquals([$carol->id => '50000.00', $diana->id => '70000.00'], $proposal->payers);
        $this->assertSame([$diana->id, $carol->id], [$proposal->from_participant_id, $proposal->participant_id]);
        $this->assertSame($before->balance, $trip->settlement()->balance);
        $this->get($page)->assertSee(self::money('Carol $ 50.000'))->assertSee(self::money('Diana $ 70.000'));

        $expense = $proposal->approve();
        $this->assertEquals([$carol->id => '50000.00', $diana->id => '70000.00'], $this->paidRows($expense));
        $this->assertSame($before->paid[$carol->id] + 5000000, $trip->settlement()->paid[$carol->id]);
        // Each one sees their own part, not the whole expense.
        $this->get($page)->assertSee(self::money('pusiste $ 50.000 de $ 120.000'));

        // One box with the whole amount is a single payer, whatever the select says.
        $send([$diana->id => '120.000'], ['description' => 'Peajes'])->assertSessionHasNoErrors();
        $tolls = Proposal::where('description', 'Peajes')->sole();
        $this->assertSame([null, $diana->id], [$tolls->payers, $tolls->from_participant_id]);
    }

    public function test_the_owner_corrects_the_payers_of_what_was_sent(): void
    {
        [$trip, $carol, $page] = $this->carol();
        [$diana, $nelson] = [$this->person($trip, 'Diana'), $this->person($trip, 'Nelson')];
        $guest = $trip->participants()->create(['name' => 'Invitado']);
        $this->login();
        $tab = fn () => Livewire::test(ProposalsRelationManager::class, ['ownerRecord' => $trip, 'pageClass' => EditTrip::class]);
        $rows = fn (array $payers): array => $this->sharedExpense($payers)['payers'];
        $send = fn (string $name, array $payers) => $this->post("{$page}/gastos", $this->expenseForm($trip, ['description' => $name, 'payers' => $payers]))->assertSessionHasNoErrors();

        $send('Uno', [$carol->id => '50.000', $guest->id => '70.000']);
        $send('Dos', [$carol->id => '50.000', $diana->id => '70.000']);
        $send('Tres', []);
        [$one, $two, $three] = Proposal::orderBy('id')->get()->all();
        $this->assertTrue($guest->hasMovements());
        $tab()->assertSee(self::money('Carol $ 50.000'));

        $tab()->callAction(TestAction::make('approve')->table($one), ['payers' => $rows([$carol->id => '50.000', $nelson->id => '60.000'])])->assertHasActionErrors(['payers']);
        $tab()->callAction(TestAction::make('approve')->table($one), ['payers' => $rows([$carol->id => '50.000', $nelson->id => '70.000'])])->assertHasNoActionErrors();
        $this->assertEquals([$carol->id => '50000.00', $nelson->id => '70000.00'], $this->paidRows(Expense::where('description', 'Uno')->sole()));

        $tab()->callAction(TestAction::make('approve')->table($two), ['several_payers' => false, 'from_participant_id' => $carol->id])->assertHasNoActionErrors();
        $this->assertSame([$carol->id => 12000000], Expense::where('description', 'Dos')->sole()->paidCents());

        $tab()->callAction(TestAction::make('approve')->table($three), ['several_payers' => true, 'payers' => $rows([$carol->id => '20.000', $diana->id => '100.000'])])->assertHasNoActionErrors();
        $this->assertEquals([$carol->id => '20000.00', $diana->id => '100000.00'], $this->paidRows(Expense::where('description', 'Tres')->sole()));

        // A payer who is gone stops it, without leaving anything behind.
        $send('Cuatro', [$carol->id => '50.000', $guest->id => '70.000']);
        $four = Proposal::where('description', 'Cuatro')->sole();
        $four->update(['from_participant_id' => $carol->id, 'payers' => [$carol->id => '50000.00', 999999 => '70000.00']]);
        try {
            $four->approve();
            $this->fail('It should not enter the accounts.');
        } catch (\DomainException $problem) {
            $this->assertStringContainsString('participante del viaje', $problem->getMessage());
        }
        $this->assertTrue($four->fresh()->isPending());
        $this->assertSame(0, Expense::where('description', 'Cuatro')->count());
    }

    // --- Accounts at a date -----------------------------------------------------------------

    public function test_the_accounts_at_a_date_only_count_what_was_dated_up_to_that_day(): void
    {
        $trip = $this->paipa();
        [$carol, $nelson, $diana] = [$this->person($trip, 'Carol'), $this->person($trip, 'Nelson'), $this->person($trip, 'Diana')];
        $today = $trip->settlement();
        $trip->payments()->create(['paid_on' => '2026-12-22', 'from_participant_id' => $carol->id, 'to_participant_id' => $nelson->id, 'amount' => '599631.25']);
        $trip->payments()->create(['paid_on' => '2026-12-22', 'from_participant_id' => $carol->id, 'to_participant_id' => $diana->id, 'amount' => '41337.50']);

        // Paid on the 22nd: on the 20th and 21st the debt was still there.
        foreach (['2026-12-20', '2026-12-21'] as $day) {
            $this->assertSame(-64096875, AccountAsOf::for($trip, $day)->people[$carol->id]['cents']);
        }
        $this->assertSame($today->transfers, $trip->settlement(CarbonImmutable::parse('2026-12-20'))->transfers);
        $asOf = AccountAsOf::for($trip, '2026-12-22');
        $this->assertSame(0, $asOf->people[$carol->id]['cents']);
        $this->assertSame([], $asOf->transfersOf($carol->id));
        $this->assertSame(2, $asOf->debtors);

        // An expense of the 21st is not in the 20th; what is agreed by hand today does not change the past.
        (new Expense(['trip_id' => $trip->id]))->saveWithShares([
            'spent_on' => '2026-12-21', 'description' => 'Cena', 'category' => ExpenseCategory::Food, 'paid_by_id' => $diana->id, 'amount' => '800000',
        ]);
        $trip->plannedTransfers()->create(['from_participant_id' => $carol->id, 'to_participant_id' => $diana->id, 'amount' => '1000']);
        $this->assertSame($today->balance, $trip->settlement(CarbonImmutable::parse('2026-12-20'))->balance);
        $this->assertSame($today->transfers, $trip->settlement(CarbonImmutable::parse('2026-12-20'))->transfers);
        $this->assertSame(-12500000, AccountAsOf::for($trip, '2026-12-22')->people[$carol->id]['cents']);

        // Only the first expense (the 22nd of November); before it there was nothing.
        $this->assertSame(124060000, $trip->settlement(CarbonImmutable::parse('2026-11-22'))->total);
        $this->assertTrue(AccountAsOf::for($trip, '2026-11-21')->empty);
        $this->assertFalse(AccountAsOf::for($trip, '2026-11-22')->empty);
    }

    public function test_the_settlement_page_shows_the_accounts_at_the_date_typed(): void
    {
        $this->login();
        $trip = $this->paipa();
        $page = Livewire::test(TripSettlement::class, ['record' => $trip->id])
            ->assertSet('asOf', '2026-12-20')
            ->assertSeeInOrder(self::money(['Estado de cuenta por fecha', 'Al 20 dic. 2026 debían 3 personas: $ 1.687.187,50', 'Carol', 'Debía $ 640.968,75']));

        $page->set('asOf', '2026-11-21')->assertSee('No había gastos ni pagos registrados hasta el 21 nov. 2026.')->assertDontSee('estaban al día');
        // Half typed or cleared: back to the first day of the trip.
        $page->set('asOf', '')->assertSee('Al 20 dic. 2026 debían');
        Livewire::withQueryParams(['corte' => ['x']])->test(TripSettlement::class, ['record' => $trip->id])->assertSet('asOf', '2026-12-20');

        foreach ($trip->settlement()->transfers as $t) {
            $trip->payments()->create(['paid_on' => '2026-12-19', 'from_participant_id' => $t['from'], 'to_participant_id' => $t['to'], 'amount' => Money::fromCents($t['cents'])]);
        }
        $page->set('asOf', '2026-12-19')->assertSee('Al 19 dic. 2026 todos estaban al día.');

        $trip->update(['start_date' => null, 'end_date' => null]);
        Livewire::test(TripSettlement::class, ['record' => $trip->id])->assertSet('asOf', today()->toDateString());
    }

    public function test_a_participant_checks_their_own_account_at_a_date(): void
    {
        [$trip, $carol, $page] = $this->carol();
        $trip->payments()->create(['paid_on' => '2026-12-22', 'from_participant_id' => $carol->id, 'to_participant_id' => $this->person($trip, 'Nelson')->id, 'amount' => '640968.75']);

        $this->get($page)->assertOk()->assertSeeInOrder(self::money(['Tu cuenta por fecha', 'value="2026-12-20"', 'Al 20 dic. 2026 debías $ 640.968,75', 'Le debías a', 'Nelson']), false)
            ->assertDontSee('Estado de cuenta por fecha');
        $this->get("{$page}?corte=2026-12-22")->assertOk()->assertSee('Al 22 dic. 2026 estabas al día');
        $this->get("{$page}?corte=2026-11-01")->assertOk()->assertSee('No había gastos ni pagos registrados hasta el 1 nov. 2026.');
        foreach (['corte=ayer', 'corte=2026-02-31', 'corte[]=2026-12-22', 'corte='] as $bad) {
            $this->get("{$page}?{$bad}")->assertOk()->assertSee('Al 20 dic. 2026 debías');
        }

        $trip->newShareToken();
        $this->get("/v/{$trip->share_token}?corte=2026-12-20")->assertOk()->assertDontSee('por fecha');
    }

    // --- Events -----------------------------------------------------------------------------

    /** Ana paid the dinner, Luis the drinks, Marta the dessert and Pedro nothing. */
    private function dinner(): Trip
    {
        $event = Trip::create(['name' => 'Cena de Navidad', 'kind' => TripKind::Event, 'start_date' => '2026-12-24', 'end_date' => '2026-12-24']);
        $ids = collect(['Ana', 'Luis', 'Marta', 'Pedro'])->mapWithKeys(fn (string $name): array => [$name => $event->participants()->create(['name' => $name])->id]);
        foreach ([['Ana', 'Cena', 'food', '200000'], ['Luis', 'Vino', 'drinks', '80000'], ['Marta', 'Postre', 'food', '40000']] as [$who, $what, $category, $amount]) {
            $event->expenses()->make()->saveWithShares([
                'spent_on' => '2026-12-24', 'description' => $what, 'category' => $category, 'paid_by_id' => $ids[$who], 'amount' => $amount, 'currency' => 'COP',
            ], null, SplitMode::Weights);
        }

        return $event;
    }

    public function test_an_event_is_created_from_the_panel_with_a_single_date(): void
    {
        $this->login();
        $this->get('/viajes')->assertOk()->assertSee('Viajes y eventos')->assertSee('Nuevo viaje o evento');
        $this->get('/viajes/nuevo')->assertOk();

        Livewire::test(CreateTrip::class)
            ->assertFormFieldVisible('end_date')
            ->fillForm(['kind' => 'event', 'name' => 'Cena de Navidad', 'start_date' => '2026-12-24'])
            ->assertFormFieldHidden('end_date')
            ->call('create')->assertHasNoFormErrors();
        $event = Trip::sole();
        $this->assertSame([TripKind::Event, '2026-12-24', null], [$event->kind, $event->start_date->toDateString(), $event->end_date]);

        // Left alone, it is a trip, as always.
        Livewire::test(CreateTrip::class)->fillForm(['name' => 'Paseo'])->call('create')->assertHasNoFormErrors();
        $trip = Trip::where('name', 'Paseo')->firstOrFail();
        $this->assertSame(TripKind::Trip, $trip->kind);

        Livewire::test(ListTrips::class)->assertCanSeeTableRecords([$event, $trip])
            ->filterTable('kind', 'event')->assertCanSeeTableRecords([$event])->assertCanNotSeeTableRecords([$trip]);
    }

    public function test_what_each_one_paid_for_an_event_is_added_up_and_split(): void
    {
        $event = $this->dinner();
        $names = $event->participants()->pluck('name', 'id');

        $this->assertSame(
            [['Pedro', 'Ana', 8000000], ['Marta', 'Ana', 4000000]],
            collect($event->settlement()->transfers)->map(fn (array $t): array => [$names[$t['from']], $names[$t['to']], $t['cents']])->sortByDesc(2)->values()->all(),
        );
    }

    public function test_an_event_never_calls_itself_a_trip(): void
    {
        $event = $this->dinner();
        $event->newShareToken();
        $ana = $this->person($event, 'Ana');
        $ana->newAccessToken();

        $this->get("/v/{$event->share_token}")->assertOk()
            ->assertSee('Total del evento')->assertSee('Comida')->assertSee('Bebidas')->assertDontSee('viaje')->assertDontSee('Alimentación');
        $this->get("/p/{$ana->access_token}")->assertOk()
            ->assertSee('Resumen del evento')->assertSee('Decoración')->assertDontSee('del viaje')->assertDontSee('Hospedaje');

        $this->login();
        $this->get("/viajes/{$event->id}")->assertOk()->assertSee('Total del evento')->assertDontSee('del viaje');
        $this->get("/viajes/{$event->id}/datos")->assertOk()->assertSee('Datos del evento')->assertDontSee('del viaje');
    }

    public function test_a_participant_link_only_takes_the_categories_of_its_kind(): void
    {
        $event = $this->dinner();
        $ana = $this->person($event, 'Ana');
        $ana->newAccessToken();
        $send = fn (string $category) => $this->post("/p/{$ana->access_token}/gastos", [
            'description' => 'Luces', 'amount' => '30.000', 'happened_on' => '2026-12-24', 'category' => $category,
            'paid_by' => $ana->id, 'split' => $event->people()->pluck('id')->mapWithKeys(fn (int $id): array => [$id => '1'])->all(), 'nonce' => Str::random(24),
        ]);

        $send('lodging')->assertSessionHasErrorsIn('expense', 'category');
        $send('decoration')->assertSessionHasNoErrors();
        $this->assertSame(ExpenseCategory::Decoration, Proposal::sole()->category);
    }

    public function test_a_trip_can_become_an_event_without_losing_its_expenses(): void
    {
        $trip = $this->paipa();
        $this->login();
        $before = $trip->settlement()->balance;
        $lodging = $trip->expenses()->where('category', 'lodging')->firstOrFail();

        Livewire::test(EditTrip::class, ['record' => $trip->id])->fillForm(['kind' => 'event'])->call('save')->assertHasNoFormErrors();
        $trip->refresh();

        $this->assertSame([TripKind::Event, null], [$trip->kind, $trip->end_date]);
        $this->assertSame($before, $trip->settlement()->balance);
        // An old expense keeps its category and can still be saved.
        Livewire::test(ExpensesRelationManager::class, ['ownerRecord' => $trip, 'pageClass' => EditTrip::class])
            ->callAction(TestAction::make('edit')->table($lodging))->assertHasNoActionErrors();
        $this->assertSame(ExpenseCategory::Lodging, $lodging->fresh()->category);
    }

    // --- One participant pays for others -----------------------------------------------------

    private function participantsTab(Trip $trip)
    {
        return Livewire::test(ParticipantsRelationManager::class, ['ownerRecord' => $trip, 'pageClass' => EditTrip::class]);
    }

    public function test_a_participant_is_linked_to_whoever_pays_for_them(): void
    {
        $trip = $this->paipa();
        $this->login();
        [$nico, $diana, $carol] = [$this->person($trip, 'Nicolás'), $this->person($trip, 'Diana'), $this->person($trip, 'Carol')];

        $this->participantsTab($trip)->callAction(TestAction::make('edit')->table($diana), ['paid_by_id' => $nico->id])->assertHasNoActionErrors();
        $this->assertSame([$diana->id => $nico->id], $trip->payerLinks());

        // No chains: Diana cannot pay for Carol, and Nicolás's own field is locked.
        $this->participantsTab($trip)->callAction(TestAction::make('edit')->table($carol), ['paid_by_id' => $diana->id])->assertHasActionErrors(['paid_by_id']);
        $this->participantsTab($trip)->mountAction(TestAction::make('edit')->table($nico))->assertMountedActionModalSee('Ya paga por Diana.');

        // The shares are 1.025.550,00 and 1.153.743,75.
        $this->get("/viajes/{$trip->id}")->assertOk()
            ->assertSee(self::money('Responde por $ 2.179.293,75: lo suyo y lo de Diana'))
            ->assertSee('Lo paga Nicolás');

        $trip->fresh()->delete();
        $this->assertSame(0, Participant::count());
    }

    public function test_the_table_answers_for_the_linked_and_can_still_be_edited(): void
    {
        $trip = $this->paipa();
        $this->login();
        [$nico, $diana, $carol, $eliana] = array_map(fn (string $name): Participant => $this->person($trip, $name), ['Nicolás', 'Diana', 'Carol', 'Eliana']);
        $diana->update(['paid_by_id' => $nico->id]);

        $page = Livewire::test(TripSettlement::class, ['record' => $trip->id])->mountAction('editTable')
            ->assertMountedActionModalSee(self::money('Nicolás → Diana $ 1.087.556,25'));
        $grid = $page->get('mountedActions.0.data.grid');
        $this->assertEqualsCanonicalizing([$carol->id, $eliana->id], array_keys($grid));
        $this->assertArrayHasKey($nico->id, $grid[$carol->id]);
        $this->assertArrayNotHasKey($diana->id, $grid[$carol->id]);

        $page->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame(0, $trip->plannedTransfers()->count(), 'Saved untouched, nothing is fixed.');

        // Only the two of them left to settle: there is no table to edit.
        $alone = Trip::create(['name' => 'Cena', 'start_date' => '2026-12-20']);
        $a = $alone->participants()->create(['name' => 'Ana']);
        $b = $alone->participants()->create(['name' => 'Beto', 'paid_by_id' => $a->id]);
        $alone->payments()->create(['from_participant_id' => $a->id, 'to_participant_id' => $b->id, 'amount' => 100, 'paid_on' => '2026-12-20']);
        $this->get("/viajes/{$alone->id}")->assertOk()->assertDontSee('Editar tabla')->assertSee('Registrar pago');
    }

    public function test_the_personal_links_say_who_pays_and_let_the_linked_report_their_payment(): void
    {
        $trip = $this->paipa();
        [$nico, $diana, $carol] = [$this->person($trip, 'Nicolás'), $this->person($trip, 'Diana'), $this->person($trip, 'Carol')];
        $carol->update(['paid_by_id' => $nico->id]);

        $this->get($carol->openAccess())->assertOk()->assertSee('Lo paga Nicolás')
            ->assertSeeInOrder(['Le pagas a', 'Nicolás', self::money('$ 640.968,75')]);
        $this->get($nico->openAccess())->assertOk()->assertSee('lo tuyo y lo de Carol');

        $this->post(route('trips.statement.payment', $carol->access_token), $this->paymentForm($nico))->assertSessionHasNoErrors();
        $this->assertSame(1, $trip->proposals()->pending()->count());

        // The accounts at a date follow the same links.
        $lines = AccountAsOf::for($trip, '2026-12-31')->transfersOf($carol->id);
        $this->assertSame([$nico->id], array_column($lines, 'to_id'));
    }

    public function test_the_fund_is_never_linked(): void
    {
        $trip = $this->paipa();
        $fund = $trip->openFund();
        $this->person($trip, 'Carol')->update(['paid_by_id' => $fund->id]);

        $this->assertSame([], $trip->payerLinks());
    }
}
