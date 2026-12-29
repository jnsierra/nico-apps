<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\User;
use App\Modules\Crossings\Filament\Pages\MappingPage;
use App\Modules\Crossings\Filament\Resources\Crossings\Pages\ListCrossings;
use App\Modules\Crossings\Filament\Resources\Crossings\Pages\ViewCrossing;
use App\Modules\Crossings\Filament\Resources\People\Pages\ManagePeople;
use App\Modules\Crossings\Models\Crossing;
use App\Modules\Crossings\Support\CrossingAccounts;
use App\Modules\Crossings\Support\Mapping;
use App\Modules\Crossings\Support\PersonAccounts;
use App\Modules\Dining\Models\Bill;
use App\Modules\Trips\Enums\ExpenseCategory;
use App\Modules\Trips\Filament\Resources\Trips\Pages\CreateTrip;
use App\Modules\Trips\Filament\Resources\Trips\Pages\EditTrip;
use App\Modules\Trips\Filament\Resources\Trips\RelationManagers\ParticipantsRelationManager;
use App\Modules\Trips\Models\Expense;
use App\Modules\Trips\Models\Trip;
use App\Support\Accounts\EventSources;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class CrossingsTest extends TestCase
{
    use RefreshDatabase;

    /** Nelson paid 300.000 for Nelson, Eliana and Carol: each owes him 100.000. */
    private function trip(string $name = 'Paseo', string $payer = 'Nelson', string $amount = '300000', string $currency = 'COP'): Trip
    {
        $trip = Trip::create(['name' => $name, 'start_date' => '2026-12-01', 'base_currency' => $currency]);
        foreach (['Nelson', 'Eliana', 'Carol'] as $person) {
            $trip->participants()->create(['name' => $person]);
        }
        (new Expense(['trip_id' => $trip->id]))->saveWithShares([
            'spent_on' => '2026-12-01', 'description' => 'Hotel', 'category' => ExpenseCategory::Lodging,
            'paid_by_id' => $trip->participants()->where('name', $payer)->value('id'), 'amount' => $amount, 'currency' => $currency,
        ]);

        return $trip;
    }

    /** Eliana paid the restaurant 120.000 for herself and "carol", typed in lower case. */
    private function bill(bool $paid = true): Bill
    {
        $bill = Bill::create(['name' => 'La Fogata', 'eaten_on' => '2026-12-05', 'amount' => '120000', 'tip' => '0']);
        foreach (['Eliana', 'carol'] as $position => $name) {
            $bill->diners()->create(['name' => $name, 'sort_order' => $position]);
        }
        if ($paid) {
            $bill->payments()->create(['diner_id' => $bill->diners()->first()->id, 'amount' => '120000', 'paid_on' => '2026-12-05']);
        }

        return $bill;
    }

    private function crossing(Trip|Bill ...$events): Crossing
    {
        Mapping::byNames();
        $crossing = Crossing::create(['name' => 'Fin de año', 'currency' => 'COP']);
        $crossing->setEvents(array_map(fn ($e): string => ($e instanceof Trip ? 'trip:' : 'dining:').$e->id, $events));

        return $crossing;
    }

    private function person(string $name): int
    {
        return Person::where('name', $name)->firstOrFail()->id;
    }

    private function settled(string $source, int $id): bool
    {
        return app(EventSources::class)->find($source, $id)->isSettled();
    }

    private static function money(string $text): string
    {
        return str_replace('$ ', "$\u{a0}", $text);
    }

    public function test_the_pages_need_a_session(): void
    {
        $crossing = $this->crossing($this->trip());

        foreach (['/cruces', '/personas', '/cruces/participantes', "/cruces/{$crossing->id}/cuentas"] as $path) {
            $this->get($path)->assertRedirect('/login');
        }

        $this->actingAs(User::factory()->create());
        foreach (['/cruces', '/personas', '/cruces/participantes', "/cruces/{$crossing->id}/cuentas"] as $path) {
            $this->get($path)->assertOk();
        }
        $this->get('/cruces/participantes')->assertSee('Paseo')->assertSee(self::money('Debe $ 100.000'));
    }

    public function test_the_same_name_is_the_same_person_whatever_the_capitals(): void
    {
        $this->trip();
        $this->bill();

        $this->assertSame(5, Mapping::byNames());
        $this->assertSame(3, Person::count());
        $this->assertSame(0, Mapping::byNames());
    }

    public function test_the_participants_of_an_event_are_mapped_by_hand(): void
    {
        $this->actingAs(User::factory()->create());
        $trip = $this->trip();
        $ids = $trip->participants()->pluck('id', 'name');
        $nena = Person::create(['name' => 'La Nena']);

        Livewire::test(MappingPage::class)
            ->mountAction('map', ['source' => 'trip', 'event' => $trip->id])
            ->assertActionDataSet(["members.{$ids['Nelson']}" => Mapping::NEW])
            ->setActionData(['members' => [$ids['Nelson'] => Mapping::NEW, $ids['Eliana'] => $nena->id, $ids['Carol'] => null]])
            ->callMountedAction()->assertHasNoActionErrors();

        $this->assertSame(['Nelson' => $this->person('Nelson'), 'La Nena' => $nena->id, 'Carol' => null], $trip->participants()->pluck('person_id', 'name')->all());
    }

    public function test_a_crossing_is_created_with_events_that_are_not_at_zero(): void
    {
        $this->actingAs(User::factory()->create());
        $trip = $this->trip();
        $euros = $this->trip('Madrid', currency: 'EUR');
        $unpaid = $this->bill(paid: false);

        Livewire::test(ListCrossings::class)
            ->callAction('newCrossing', ['name' => 'Todo', 'events' => ["trip:{$trip->id}", "trip:{$euros->id}"]])->assertHasActionErrors(['events']);
        Livewire::test(ListCrossings::class)
            ->callAction('newCrossing', ['name' => 'Todo', 'events' => ["dining:{$unpaid->id}"]])->assertHasActionErrors();
        $this->assertSame(0, Crossing::count());

        Livewire::test(ListCrossings::class)
            ->callAction('newCrossing', ['name' => 'Todo', 'events' => ["trip:{$euros->id}"]])->assertHasNoActionErrors();
        $this->assertSame('EUR', Crossing::firstOrFail()->currency);

        // It cannot be in two open crossings at once.
        Livewire::test(ListCrossings::class)
            ->callAction('newCrossing', ['name' => 'Otro', 'events' => ["trip:{$euros->id}"]])->assertHasActionErrors();
    }

    public function test_balances_add_up_across_a_trip_and_a_bill(): void
    {
        $crossing = $this->crossing($this->trip(), $this->bill());

        // Eliana owes 100.000 of the trip and is owed 60.000 of the dinner; Carol owes both.
        $this->assertEqualsCanonicalizing([
            ['from' => $this->person('Carol'), 'to' => $this->person('Nelson'), 'cents' => 16000000, 'chosen' => false],
            ['from' => $this->person('Eliana'), 'to' => $this->person('Nelson'), 'cents' => 4000000, 'chosen' => false],
        ], CrossingAccounts::for($crossing)->transfers);
    }

    public function test_the_events_reach_zero_only_when_everybody_has_paid_and_go_back_when_reopened(): void
    {
        $this->actingAs(User::factory()->create());
        $trip = $this->trip();
        $bill = $this->bill();
        $crossing = $this->crossing($trip, $bill);
        $pay = fn (string $from, int $amount) => Livewire::test(ViewCrossing::class, ['record' => $crossing->id])
            ->callAction('registerPayment', ['from_person_id' => $this->person($from), 'to_person_id' => $this->person('Nelson'), 'amount' => $amount, 'paid_on' => '2026-12-20'])
            ->assertHasNoActionErrors();

        $pay('Carol', 160000);
        $this->assertTrue($crossing->refresh()->isOpen());
        $this->assertFalse($this->settled('trip', $trip->id));
        $this->assertFalse($this->settled('dining', $bill->id));

        $pay('Eliana', 40000);
        $this->assertFalse($crossing->refresh()->isOpen());
        $this->assertTrue($this->settled('trip', $trip->id));
        $this->assertTrue($this->settled('dining', $bill->id));
        $this->assertSame('2026-12-20', $trip->payments()->firstOrFail()->paid_on->toDateString());
        $this->assertSame(['A paz y salvo'], collect(app(PersonAccounts::class)->balances())->flatten()->map(fn (int $c): string => $c === 0 ? 'A paz y salvo' : "$c")->unique()->all());

        // What happens later in an event does not change what was crossed.
        $before = CrossingAccounts::for($crossing)->parts;
        $this->assertSame(-10000000, $before[$this->person('Carol')]["trip:{$trip->id}"]);
        (new Expense(['trip_id' => $trip->id]))->saveWithShares(['spent_on' => '2026-12-21', 'description' => 'Taxi', 'category' => ExpenseCategory::Lodging,
            'paid_by_id' => $trip->participants()->first()->id, 'amount' => '30000', 'currency' => 'COP']);
        $this->assertSame($before, CrossingAccounts::for($crossing)->parts);
        $this->get("/cruces/{$crossing->id}/cuentas")->assertOk()->assertSee('Cerrado el');
        $trip->expenses()->where('description', 'Taxi')->firstOrFail()->delete();

        Livewire::test(ViewCrossing::class, ['record' => $crossing->id])->callAction('reopen');
        $this->assertTrue($crossing->refresh()->isOpen());
        $this->assertFalse($this->settled('trip', $trip->id));
        $this->assertSame(0, $trip->payments()->count());
        $this->assertSame(1, $bill->payments()->count()); // the restaurant's stays
        $this->assertSame(2, $crossing->payments()->count());
    }

    public function test_events_that_cancel_out_close_without_anybody_paying(): void
    {
        $this->actingAs(User::factory()->create());
        $trips = [$this->trip('Uno', 'Nelson'), $this->trip('Dos', 'Eliana'), $this->trip('Tres', 'Carol')];
        $crossing = $this->crossing(...$trips);

        Livewire::test(ViewCrossing::class, ['record' => $crossing->id])
            ->assertSee('los saldos se cancelan entre sí')
            ->callAction('closeCrossing');

        $this->assertFalse($crossing->refresh()->isOpen());
        foreach ($trips as $trip) {
            $this->assertTrue($this->settled('trip', $trip->id));
        }
    }

    public function test_whom_somebody_pays_is_chosen_by_hand(): void
    {
        $this->actingAs(User::factory()->create());
        $crossing = $this->crossing($this->trip(), $this->bill());
        $carol = $this->person('Carol');
        $page = Livewire::test(ViewCrossing::class, ['record' => $crossing->id])
            ->callAction('choose', ['to_person_id' => $this->person('Eliana')], ['from' => $carol])->assertHasNoActionErrors();

        $this->assertSame([
            ['from' => $carol, 'to' => $this->person('Eliana'), 'cents' => 16000000, 'chosen' => true],
            ['from' => $this->person('Eliana'), 'to' => $this->person('Nelson'), 'cents' => 20000000, 'chosen' => false],
        ], CrossingAccounts::for($crossing)->transfers);

        $page->callAction('choose', ['to_person_id' => null], ['from' => $carol]);
        $this->assertSame(0, $crossing->choices()->count());
    }

    public function test_nobody_pays_while_somebody_is_not_mapped(): void
    {
        $this->actingAs(User::factory()->create());
        $trip = $this->trip();
        $crossing = $this->crossing($trip);
        $trip->participants()->where('name', 'Carol')->update(['person_id' => null]);

        $accounts = CrossingAccounts::for($crossing);
        $this->assertSame([], $accounts->transfers);
        $this->assertFalse($accounts->isSettled());
        $this->get("/cruces/{$crossing->id}/cuentas")->assertOk()->assertSee('falta decir quién es Carol');
    }

    public function test_the_common_fund_counts_for_whoever_keeps_it(): void
    {
        $trip = $this->trip();
        $fund = $trip->openFund();
        $trip->payments()->create(['paid_on' => '2026-12-01', 'from_participant_id' => $trip->participants()->where('name', 'Carol')->value('id'), 'to_participant_id' => $fund->id, 'amount' => '50000']);
        $crossing = $this->crossing($trip);
        $this->assertStringContainsString('Fondo común', CrossingAccounts::for($crossing)->problems[0]);

        $fund->update(['person_id' => $this->person('Eliana')]);
        $this->assertSame('Fondo común', $fund->fresh()->name);
        $this->assertSame(-15000000, CrossingAccounts::for($crossing)->balance[$this->person('Eliana')]);
    }

    public function test_a_trip_link_also_shows_the_other_events_and_whom_to_pay(): void
    {
        $trip = $this->trip();
        $this->bill();
        $carol = $trip->participants()->where('name', 'Carol')->firstOrFail();
        $path = '/p/'.basename($carol->openAccess());

        // Nobody has said who she is: only this trip, as before.
        $this->get($path)->assertOk()->assertDontSee('Tu cuenta general')->assertSee('Ya pagué');

        Mapping::byNames();
        $this->get($path)->assertOk()->assertSee('Tu cuenta general')->assertSee(self::money('Debes $ 160.000'))
            ->assertSee('La Fogata')->assertSee(self::money('Debes $ 60.000'))->assertSee('Ya pagué');

        $this->crossing($trip, Bill::firstOrFail());
        $this->get($path)->assertOk()->assertSee('Para quedar en ceros en todo')->assertSee('No pagues estas líneas')->assertDontSee('Ya pagué');
    }

    public function test_a_person_has_a_link_with_every_event(): void
    {
        $this->actingAs(User::factory()->create());
        $trip = $this->trip();
        $crossing = $this->crossing($trip, $this->bill());
        $carol = Person::where('name', 'Carol')->firstOrFail();
        Livewire::test(ManagePeople::class)->assertSee(self::money('Debe $ 160.000'));
        $path = '/g/'.basename($carol->openAccess());
        auth()->logout();

        $this->get($path)->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('Paseo')->assertSee('La Fogata')->assertSee(self::money('Debes $ 160.000'))
            ->assertDontSee('Eliana'); // not part of what Carol pays

        // Money already handed over counts, although the events still show the debt.
        $crossing->payments()->create(['from_person_id' => $carol->id, 'to_person_id' => $this->person('Nelson'), 'amount' => '160000', 'paid_on' => '2026-12-20']);
        $this->get($path)->assertOk()->assertSee('Estás a paz y salvo')->assertSee('Le pagaste a Nelson');

        $carol->disableAccess();
        $this->get($path)->assertNotFound();
        $this->get('/g/'.str_repeat('a', 40))->assertNotFound();
    }

    public function test_a_trip_is_created_picking_from_the_list_of_people(): void
    {
        $this->actingAs(User::factory()->create());
        $ids = array_map(fn (string $name): int => Person::create(['name' => $name])->id, ['Nicolás', 'Eliana', 'Carol']);
        Trip::create(['name' => 'Viejo'])->participants()->create(['person_id' => $ids[0], 'is_me' => true]);

        Livewire::test(CreateTrip::class)->fillForm(['name' => 'Cena', 'people' => [$ids[0], $ids[1]]])->call('create')->assertHasNoFormErrors();
        $trip = Trip::where('name', 'Cena')->firstOrFail();
        $this->assertSame(['Nicolás' => $ids[0], 'Eliana' => $ids[1]], $trip->participants()->pluck('person_id', 'name')->all());
        $this->assertTrue($trip->participants()->first()->is_me);

        // Nobody is twice in the same event.
        $tab = fn () => Livewire::test(ParticipantsRelationManager::class, ['ownerRecord' => $trip, 'pageClass' => EditTrip::class]);
        $tab()->callAction(TestAction::make('create')->table(), ['person_id' => $ids[1], 'weight' => 1])->assertHasActionErrors(['person_id']);
        $tab()->callAction(TestAction::make('create')->table(), ['person_id' => $ids[2], 'weight' => 1])->assertHasNoActionErrors();
        $this->assertSame(3, $trip->people()->count());
    }

    public function test_a_new_name_in_the_list_reaches_every_event_and_whoever_is_in_one_stays(): void
    {
        $this->actingAs(User::factory()->create());
        $trip = $this->trip();
        $bill = $this->bill();
        Mapping::byNames();
        $carol = Person::where('name', 'Carol')->firstOrFail();
        $this->assertSame('Carol', $bill->diners()->get()->last()->name); // it was "carol"

        Livewire::test(ManagePeople::class)->callAction(TestAction::make('edit')->table($carol), ['name' => 'Carolina'])->assertHasNoActionErrors()
            ->assertActionHidden(TestAction::make('delete')->table($carol));
        $this->assertTrue($trip->participants()->where('name', 'Carolina')->exists());
        $this->assertTrue($bill->diners()->where('name', 'Carolina')->exists());
    }

    public function test_two_participants_with_one_name_are_not_taken_for_the_same_person(): void
    {
        $trip = $this->trip();
        $trip->participants()->create(['name' => 'Carol']);

        $this->assertSame(3, Mapping::byNames());
        $this->assertSame(1, $trip->people()->whereNull('person_id')->count());
    }
}
