<?php

namespace Tests\Feature;

use App\Models\Person;
use App\Models\User;
use App\Modules\Dining\Enums\BillKind;
use App\Modules\Dining\Filament\Resources\Bills\BillResource;
use App\Modules\Dining\Filament\Resources\Bills\Pages\BillSplitPage;
use App\Modules\Dining\Filament\Resources\Bills\Pages\CreateBill;
use App\Modules\Dining\Filament\Resources\Bills\Pages\EditBill;
use App\Modules\Dining\Filament\Resources\Bills\RelationManagers\ItemsRelationManager;
use App\Modules\Dining\Models\Bill;
use App\Modules\Dining\Models\Diner;
use App\Modules\Dining\Models\Payment;
use Filament\Actions\Testing\TestAction;
use Filament\Forms\Components\Repeater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DiningTest extends TestCase
{
    use RefreshDatabase;

    /** Invented bill: $ 300.000 + $ 30.000 of tip; Ana, Beto and Caro pay, Dani is invited. */
    private function bill(): Bill
    {
        $bill = Bill::create(['name' => 'La Fogata', 'eaten_on' => '2026-12-05', 'amount' => '300000', 'tip' => '30000']);

        foreach ([['Ana', true, 1], ['Beto', true, 1], ['Caro', true, 1], ['Dani', false, 1]] as $position => [$name, $pays, $seats]) {
            $bill->diners()->create(['name' => $name, 'pays' => $pays, 'seats' => $seats, 'sort_order' => $position]);
        }

        return $bill;
    }

    private function diner(Bill $bill, string $name): Diner
    {
        return $bill->diners()->where('name', $name)->firstOrFail();
    }

    /** Somebody of the app's list of people. */
    private static function person(string $name): int
    {
        return Person::firstOrCreate(['name' => $name])->id;
    }

    private static function money(string|array $text): string|array
    {
        return str_replace('$ ', "$\u{a0}", $text);
    }

    public function test_the_bills_need_a_session(): void
    {
        $bill = $this->bill();

        foreach (['/cuentas', '/cuentas/nueva', "/cuentas/{$bill->id}", "/cuentas/{$bill->id}/datos"] as $path) {
            $this->get($path)->assertRedirect('/login');
        }
    }

    public function test_the_split_page_shows_what_each_one_pays(): void
    {
        $bill = $this->bill();
        $this->actingAs(User::factory()->create());

        $this->get('/cuentas')->assertOk()->assertSee('La Fogata');
        $this->get("/cuentas/{$bill->id}/datos")->assertOk();
        $this->get("/cuentas/{$bill->id}")->assertOk()
            ->assertSee(self::money('$ 330.000'))
            ->assertSee(self::money('1 cupo · $ 110.000'))
            ->assertSee('No paga')
            ->assertSee('Ana: $ 110.000')
            ->assertSee(self::money('Debe $ 110.000'))
            ->assertSee('Todavía no hay pagos registrados.');
    }

    public function test_a_bill_is_created_with_its_diners_and_opens_on_the_split(): void
    {
        $this->actingAs(User::factory()->create());
        $undo = Repeater::fake();

        Livewire::test(CreateBill::class)
            ->fillForm([
                'name' => 'Asadero',
                'eaten_on' => '2026-12-10',
                'amount' => 200000,
                'tip' => 0,
                'diners' => [
                    ['person_id' => self::person('Ana'), 'pays' => true, 'seats' => 2],
                    ['person_id' => self::person('Beto'), 'pays' => true, 'seats' => 1],
                    ['person_id' => self::person('Caro'), 'pays' => false],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertRedirect(BillResource::getUrl('split', ['record' => Bill::firstOrFail()]));

        $undo();

        $bill = Bill::firstOrFail();
        $this->assertSame(['Ana', 'Beto', 'Caro'], $bill->diners->pluck('name')->all());
        $this->assertFalse($this->diner($bill, 'Caro')->pays);

        $due = array_map(fn (array $row): int => $row['due'], $bill->split()->rows);
        $this->assertSame([13333300, 6666700, 0], array_values($due));
    }

    public function test_the_bill_needs_at_least_one_diner_with_a_name(): void
    {
        $this->actingAs(User::factory()->create());
        $undo = Repeater::fake();

        Livewire::test(CreateBill::class)
            ->fillForm(['name' => 'Asadero', 'eaten_on' => '2026-12-10', 'amount' => 200000, 'diners' => [['person_id' => null, 'pays' => true, 'seats' => 1]]])
            ->call('create')
            ->assertHasFormErrors(['diners.0.person_id']);

        $undo();
        $this->assertSame(0, Bill::count());
    }

    public function test_the_ten_percent_button_fills_the_tip(): void
    {
        $this->actingAs(User::factory()->create());

        Livewire::test(CreateBill::class)
            ->fillForm(['amount' => 185500])
            ->callAction(TestAction::make('tipTenPercent')->schemaComponent('tip'))
            ->assertSchemaStateSet(['tip' => 18550.0]);
    }

    public function test_a_payer_covers_a_percentage_of_somebody_elses_part(): void
    {
        $bill = $this->bill();
        [$ana, $beto, $caro, $dani] = $bill->diners->all();
        $this->actingAs(User::factory()->create());

        Livewire::test(BillSplitPage::class, ['record' => $bill->id])
            ->callAction('cover', ['payer_ids' => [$ana->id], 'diner_id' => $beto->id, 'percent' => 50])
            ->assertHasNoActionErrors()
            ->assertSee('Ana paga el 50 % de la cuenta de Beto')
            ->assertSee(self::money('+ 50 % de la cuenta de Beto · $ 55.000'))
            ->assertSee(self::money('− Ana le cubre el 50 % · $ 55.000'));

        $due = array_map(fn (array $row): int => $row['due'], $bill->fresh()->split()->rows);
        $this->assertSame([$ana->id => 16500000, $beto->id => 5500000, $caro->id => 11000000, $dani->id => 0], $due);

        // Saving the same pair again replaces the line instead of adding another.
        Livewire::test(BillSplitPage::class, ['record' => $bill->id])
            ->callAction('cover', ['payer_ids' => [$ana->id], 'diner_id' => $beto->id, 'percent' => 100])
            ->assertHasNoActionErrors();

        $this->assertSame(1, $bill->covers()->count());
        $this->assertSame(0, $bill->fresh()->split()->rows[$beto->id]['due']);

        Livewire::test(BillSplitPage::class, ['record' => $bill->id])
            ->callAction(TestAction::make('removeCover')->arguments(['cover' => $bill->covers()->value('id')]));

        $this->assertSame(0, $bill->covers()->count());
    }

    public function test_a_cover_must_make_sense(): void
    {
        $bill = $this->bill();
        [$ana, $beto, $caro, $dani] = $bill->diners->all();
        $bill->covers()->create(['payer_id' => $ana->id, 'diner_id' => $beto->id, 'percent' => 70]);
        $this->actingAs(User::factory()->create());
        $cover = fn (array $payers, Diner $diner, int $percent) => Livewire::test(BillSplitPage::class, ['record' => $bill->id])
            ->callAction('cover', ['payer_ids' => array_map(fn (Diner $payer): int => $payer->id, $payers), 'diner_id' => $diner->id, 'percent' => $percent]);

        // Nobody covers themselves; whoever does not pay covers nobody; and a diner is never covered beyond 100 %.
        $cover([$ana], $ana, 50)->assertHasActionErrors(['payer_ids']);
        $cover([$caro, $ana], $ana, 50)->assertHasActionErrors(['payer_ids']);
        $cover([$dani], $ana, 50)->assertHasActionErrors(['payer_ids']);
        $cover([], $ana, 50)->assertHasActionErrors(['payer_ids']);
        $cover([$caro], $beto, 40)->assertHasActionErrors(['percent']);
        $cover([$caro], $beto, 120)->assertHasActionErrors(['percent']);

        $this->assertSame(1, $bill->covers()->count());

        $cover([$caro], $beto, 30)->assertHasNoActionErrors();
        $this->assertSame(0, $bill->fresh()->split()->rows[$beto->id]['due']);
    }

    public function test_a_cover_stops_counting_when_whoever_covers_no_longer_pays(): void
    {
        $bill = $this->bill();
        [$ana, $beto, $caro] = $bill->diners->all();
        $bill->covers()->create(['payer_id' => $ana->id, 'diner_id' => $beto->id, 'percent' => 50]);
        $ana->update(['pays' => false]);
        $this->actingAs(User::factory()->create());

        $this->get("/cuentas/{$bill->id}")->assertOk()->assertSee('Sin efecto');
        $this->assertSame([0, 16500000, 16500000], array_map(fn (Diner $d): int => $bill->fresh()->split()->rows[$d->id]['due'], [$ana, $beto, $caro]));
    }

    // --- Somebody who does not pay ----------------------------------------------------------

    public function test_the_bill_of_somebody_who_does_not_pay_goes_to_one_several_or_everybody(): void
    {
        $bill = $this->bill();
        [$ana, $beto, $caro, $dani] = $bill->diners->all();
        $this->actingAs(User::factory()->create());
        $due = fn (): array => array_values(array_map(fn (array $row): int => $row['due'], $bill->fresh()->split()->rows));

        // Nobody chosen: Dani is everybody's guest, the bill is divided among the three who pay.
        $this->assertSame([11000000, 11000000, 11000000, 0], $due());
        $this->get("/cuentas/{$bill->id}")->assertOk()->assertSee('No paga: la cuenta se divide entre los demás.');

        // Ana and Beto pay for Dani, half each: Dani now counts as one more seat ($ 82.500).
        Livewire::test(BillSplitPage::class, ['record' => $bill->id])
            ->mountAction('cover', ['diner' => $dani->id])
            ->assertSchemaStateSet(['diner_id' => $dani->id, 'percent' => 100])
            ->fillForm(['payer_ids' => [$ana->id, $beto->id]])
            ->callMountedAction()->assertHasNoActionErrors();

        $this->assertSame(['50.00', '50.00'], $bill->covers()->pluck('percent')->all());
        $this->assertSame([12375000, 12375000, 8250000, 0], $due());
        $this->get("/cuentas/{$bill->id}")->assertOk()
            ->assertSee('No paga. Su cuenta la pagan: Ana (50 %), Beto (50 %).')
            ->assertSee(self::money('+ 50 % de la cuenta de Dani · $ 41.250'));

        // Only Ana, and only 40 %: the rest is everybody's again.
        $bill->covers()->delete();
        Livewire::test(BillSplitPage::class, ['record' => $bill->id])
            ->callAction('cover', ['payer_ids' => [$ana->id], 'diner_id' => $dani->id, 'percent' => 40])->assertHasNoActionErrors();

        $this->assertSame([13200000, 9900000, 9900000, 0], $due());
        $this->get("/cuentas/{$bill->id}")->assertOk()
            ->assertSee('No paga. Su cuenta la pagan: Ana (40 %), el resto, todos los que pagan.')
            ->assertSee(self::money('+ su parte de la cuenta de Dani, que no paga · $ 16.500'));

        // Three share a third each: the percentages add up to the 100 typed.
        $bill->covers()->delete();
        Livewire::test(BillSplitPage::class, ['record' => $bill->id])
            ->callAction('cover', ['payer_ids' => [$ana->id, $beto->id, $caro->id], 'diner_id' => $dani->id, 'percent' => 100])->assertHasNoActionErrors();

        $this->assertSame(['33.34', '33.33', '33.33'], $bill->covers()->orderBy('id')->pluck('percent')->all());
        $this->assertSame(33000000, array_sum($due()));
    }

    // --- Fixed amounts, editing a diner, a bill that does not add up -------------------------

    /** The real case: $ 705.000 among five, four pay the same and one puts $ 125.000. */
    private function five(): Bill
    {
        $bill = Bill::create(['name' => 'Cumpleaños', 'eaten_on' => '2026-12-10', 'amount' => '705000']);
        foreach (['Ana', 'Beto', 'Caro', 'Dani', 'Eva'] as $position => $name) {
            $bill->diners()->create(['name' => $name, 'sort_order' => $position]);
        }

        return $bill;
    }

    public function test_a_diner_is_edited_on_the_split_and_can_pay_a_fixed_amount(): void
    {
        $bill = $this->five();
        $eva = $this->diner($bill, 'Eva');
        $this->actingAs(User::factory()->create());

        $this->get("/cuentas/{$bill->id}")->assertOk()->assertSee('Americano')->assertSee(self::money('1 cupo · $ 141.000'));

        self::person('Eva'); // in the list, and proposed by name
        Livewire::test(BillSplitPage::class, ['record' => $bill->id])
            ->mountAction('editDiner', ['diner' => $eva->id])
            ->assertSchemaStateSet(['person_id' => self::person('Eva'), 'pays' => true, 'share_mode' => 'seats'])
            ->fillForm(['share_mode' => 'fixed'])
            ->fillForm(['fixed_amount' => 125000])
            ->callMountedAction()->assertHasNoActionErrors();

        $this->assertSame('125000.00', $eva->fresh()->fixed_amount);
        $this->assertSame([14500000, 14500000, 14500000, 14500000, 12500000], array_column($bill->fresh()->split()->rows, 'due'));
        $this->get("/cuentas/{$bill->id}")->assertOk()
            ->assertSee(self::money('Valor fijo · $ 125.000'))
            ->assertSee(self::money('1 cupo · $ 145.000'))
            ->assertSeeInOrder(['Valor de un cupo', self::money('$ 145.000'), 'Repartido', self::money('$ 705.000 de $ 705.000')])
            ->assertDontSee('La cuenta no cuadra');

        // Back to seats: the fixed amount is gone, and the form opens on what the diner has.
        Livewire::test(BillSplitPage::class, ['record' => $bill->id])
            ->mountAction('editDiner', ['diner' => $eva->id])
            ->assertSchemaStateSet(['share_mode' => 'fixed', 'fixed_amount' => '125000.00'])
            ->fillForm(['share_mode' => 'seats'])
            ->fillForm(['seats' => 0.5, 'person_id' => self::person('Evita')])
            ->callMountedAction()->assertHasNoActionErrors();

        $this->assertSame([null, '0.50', 'Evita'], [$eva->fresh()->fixed_amount, $eva->fresh()->seats, $eva->fresh()->name]);

        // A diner of another bill is not edited from here.
        $other = $this->bill()->diners()->firstOrFail();
        Livewire::test(BillSplitPage::class, ['record' => $bill->id])
            ->callAction(TestAction::make('editDiner')->arguments(['diner' => $other->id]), ['person_id' => self::person('Intruso'), 'pays' => true]);
        $this->assertSame('Ana', $other->fresh()->name);
    }

    public function test_a_bill_that_does_not_add_up_says_so_and_by_how_much(): void
    {
        $bill = $this->five();
        $bill->diners()->update(['fixed_amount' => '145000']);
        $eva = $this->diner($bill, 'Eva');
        $this->actingAs(User::factory()->create());

        $eva->update(['fixed_amount' => '125000']);
        $this->get("/cuentas/{$bill->id}")->assertOk()->assertDontSee('La cuenta no cuadra')->assertSee(self::money('$ 705.000 de $ 705.000'));

        $eva->update(['fixed_amount' => '120000']);
        $this->get("/cuentas/{$bill->id}")->assertOk()
            ->assertSee(self::money('La cuenta no cuadra: faltan $ 5.000 por repartir.'))
            ->assertSee(self::money('$ 700.000 de $ 705.000'))
            ->assertSee('Ojo: la cuenta no cuadra: faltan $ 5.000 por repartir.');

        $eva->update(['fixed_amount' => '130000']);
        $this->get("/cuentas/{$bill->id}")->assertOk()
            ->assertSee(self::money('La cuenta no cuadra: sobran $ 5.000.'))
            ->assertSee(self::money('$ 710.000 de $ 705.000'));

        // What each one owes follows what was handed out, so the restaurant is the one left short.
        $this->assertSame(71000000, $bill->fresh()->accounts()->total);
    }

    public function test_a_bill_is_created_with_a_diner_on_a_fixed_amount(): void
    {
        $this->actingAs(User::factory()->create());
        $undo = Repeater::fake();

        Livewire::test(CreateBill::class)
            ->fillForm([
                'name' => 'Asadero', 'eaten_on' => '2026-12-10', 'amount' => 300000,
                'diners' => [
                    ['person_id' => self::person('Ana'), 'pays' => true, 'share_mode' => 'seats', 'seats' => 1],
                    ['person_id' => self::person('Beto'), 'pays' => true, 'share_mode' => 'seats', 'seats' => 1],
                    ['person_id' => self::person('Caro'), 'pays' => true, 'share_mode' => 'fixed', 'fixed_amount' => 80000],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $undo();

        $bill = Bill::firstOrFail();
        $this->assertSame(BillKind::Even, $bill->kind);
        $this->assertSame([null, null, '80000.00'], $bill->diners->pluck('fixed_amount')->all());
        $this->assertSame([11000000, 11000000, 8000000], array_column($bill->split()->rows, 'due'));
    }

    public function test_saving_the_bills_data_keeps_how_each_diner_pays(): void
    {
        $bill = $this->five();
        $this->diner($bill, 'Eva')->update(['fixed_amount' => '125000']);
        $this->diner($bill, 'Ana')->update(['seats' => 2]);
        $this->actingAs(User::factory()->create());

        // Only the tip changes; nobody touches the diners.
        $page = Livewire::test(EditBill::class, ['record' => $bill->id]);
        // The fixed amount reaches its row already formatted: the field's mask would misread "125000.00".
        $this->assertSame([null, null, null, null, '125.000'], array_column($page->get('data.diners'), 'fixed_amount'));
        $page->fillForm(['tip' => 20000])->call('save')->assertHasNoFormErrors();

        $this->assertSame('20000.00', $bill->fresh()->tip);
        $this->assertSame(['125000.00', '1.00'], [$this->diner($bill, 'Eva')->fixed_amount, $this->diner($bill, 'Eva')->seats]);
        $this->assertSame([null, '2.00'], [$this->diner($bill, 'Ana')->fixed_amount, $this->diner($bill, 'Ana')->seats]);
    }

    // --- Money fields -----------------------------------------------------------------------

    public function test_amounts_are_typed_and_shown_with_thousands_separators(): void
    {
        $this->actingAs(User::factory()->create());
        $undo = Repeater::fake();

        // Typed the way the field's mask writes it; the 10 % button reads it and answers in kind.
        $page = Livewire::test(CreateBill::class)
            ->fillForm(['name' => 'Asadero', 'eaten_on' => '2026-12-10', 'amount' => '1.250.500,50', 'diners' => [['person_id' => self::person('Ana'), 'pays' => true]]])
            ->callAction(TestAction::make('tipTenPercent')->schemaComponent('tip'));

        $this->assertSame('125.050,05', $page->get('data.tip'));
        $page->call('create')->assertHasNoFormErrors();
        $undo();

        $bill = Bill::firstOrFail();
        $this->assertSame(['1250500.50', '125050.05'], [$bill->amount, $bill->tip]);

        // An amount from the database opens formatted, and saving it untouched does not change it.
        $edit = Livewire::test(EditBill::class, ['record' => $bill->id]);
        $this->assertSame(['1.250.500,50', '125.050,05'], [$edit->get('data.amount'), $edit->get('data.tip')]);
        $edit->call('save')->assertHasNoFormErrors();
        $this->assertSame(['1250500.50', '125050.05'], [$bill->fresh()->amount, $bill->fresh()->tip]);

        // A form filled in from code shows the amount formatted too, cents included.
        $pay = Livewire::test(BillSplitPage::class, ['record' => $bill->id])->mountAction('payRestaurant', ['cents' => 64096875]);
        $this->assertSame('640.968,75', $pay->get('mountedActions.0.data.amount'));
        $pay->fillForm(['diner_id' => $bill->diners[0]->id])->callMountedAction()->assertHasNoActionErrors();
        $this->assertSame('640968.75', $bill->payments()->value('amount'));
    }

    public function test_an_amount_that_is_not_a_number_is_refused(): void
    {
        $bill = $this->bill();
        $this->actingAs(User::factory()->create());
        $pay = fn (mixed $amount) => Livewire::test(BillSplitPage::class, ['record' => $bill->id])
            ->callAction('payRestaurant', ['diner_id' => $bill->diners[0]->id, 'amount' => $amount, 'paid_on' => '2026-12-05']);

        $pay('mucho')->assertHasActionErrors(['amount']);
        $pay('1.2.3')->assertHasActionErrors(['amount']);
        $pay('0')->assertHasActionErrors(['amount']);
        $pay('')->assertHasActionErrors(['amount']);
        $this->assertSame(0, $bill->payments()->count());

        $pay('50.000')->assertHasNoActionErrors();
        $this->assertSame('50000.00', $bill->payments()->value('amount'));
    }

    // --- Itemized bills ---------------------------------------------------------------------

    /** Invoice of $ 204.000 + $ 30.000 of tip. Ana, Beto and Caro pay; Dani does not. */
    private function invoice(bool $withItems = true): Bill
    {
        $bill = Bill::create(['name' => 'Trattoria', 'kind' => BillKind::Itemized, 'eaten_on' => '2026-12-08', 'amount' => '204000', 'tip' => '30000']);
        $diners = [];
        foreach ([['Ana', true], ['Beto', true], ['Caro', true], ['Dani', false]] as $position => [$name, $pays]) {
            $diners[$name] = $bill->diners()->create(['name' => $name, 'pays' => $pays, 'sort_order' => $position])->id;
        }

        $lines = [['Pasta', '50000', ['Ana']], ['Pizza', '40000', ['Beto']], ['Risotto', '60000', ['Caro']], ['Entrada', '30000', ['Ana', 'Beto']], ['Impoconsumo', '24000', null]];
        foreach ($withItems ? $lines : [] as $position => [$description, $amount, $owners]) {
            $item = $bill->items()->create(['description' => $description, 'amount' => $amount, 'is_common' => $owners === null, 'sort_order' => $position]);
            $item->diners()->sync(array_map(fn (string $name): int => $diners[$name], $owners ?? []));
        }

        return $bill;
    }

    public function test_an_itemized_bill_charges_each_one_their_items_and_an_equal_part_of_what_is_common(): void
    {
        $bill = $this->invoice();
        $this->actingAs(User::factory()->create());

        // Common: 24.000 + 30.000 = 54.000 → 18.000 each of the three who pay.
        $this->assertSame([8300000, 7300000, 7800000, 0], array_column($bill->split()->rows, 'due'));

        $this->get("/cuentas/{$bill->id}")->assertOk()
            ->assertSee('Factura por ítems')
            ->assertSeeInOrder(['Ana', self::money('Sus ítems · $ 65.000'), self::money('Su parte de lo común · $ 18.000'), self::money('$ 83.000')])
            ->assertSeeInOrder(['Ítems de la factura', 'Entrada', 'Ana, Beto', 'Impoconsumo', 'Común: entre los que pagan', 'Propina'])
            ->assertSee(self::money('$ 234.000 de $ 234.000'))
            ->assertDontSee('Valor de un cupo')
            ->assertDontSee('La cuenta no cuadra')
            ->assertSee('No paga y no tiene ítems.');

        // The rest works the same: Ana pays the whole invoice and the others owe her.
        $bill->payments()->create(['diner_id' => $bill->diners[0]->id, 'amount' => '234000', 'paid_on' => '2026-12-08']);
        $this->assertSame([15100000, -7300000, -7800000, 0], array_column($bill->fresh()->accounts()->rows, 'balance'));
    }

    public function test_the_items_of_somebody_who_does_not_pay_go_to_everybody_or_to_whoever_is_chosen(): void
    {
        $bill = $this->invoice();
        [$ana, $beto, $caro, $dani] = $bill->diners->all();
        $bill->update(['amount' => '234000']);
        $bill->items()->create(['description' => 'Menú infantil', 'amount' => '30000'])->diners()->sync([$dani->id]);
        $this->actingAs(User::factory()->create());

        // Nobody chosen: $ 10.000 more each.
        $this->assertSame([9300000, 8300000, 8800000, 0], array_column($bill->fresh()->split()->rows, 'due'));
        $this->get("/cuentas/{$bill->id}")->assertOk()->assertSee('No paga. Su cuenta la pagan: todos los que pagan.');

        Livewire::test(BillSplitPage::class, ['record' => $bill->id])
            ->callAction('cover', ['payer_ids' => [$caro->id], 'diner_id' => $dani->id, 'percent' => 100])->assertHasNoActionErrors();

        $this->assertSame([8300000, 7300000, 10800000, 0], array_column($bill->fresh()->split()->rows, 'due'));
    }

    public function test_an_itemized_bill_says_what_is_missing(): void
    {
        $bill = $this->invoice(withItems: false);
        $this->actingAs(User::factory()->create());

        $this->get("/cuentas/{$bill->id}")->assertOk()
            ->assertSee('Todavía no hay ítems: regístralos en «Datos de la cuenta».')
            ->assertDontSee('La cuenta no cuadra');

        $pasta = $bill->items()->create(['description' => 'Pasta', 'amount' => '50000']);
        $pasta->diners()->sync([$bill->diners[0]->id]);
        $this->get("/cuentas/{$bill->id}")->assertOk()
            ->assertSee(self::money('La cuenta no cuadra: faltan $ 154.000 por registrar. Los ítems suman $ 50.000 y la factura dice $ 204.000.'));

        $bill->items()->create(['description' => 'Vino', 'amount' => '154000']);
        $this->get("/cuentas/{$bill->id}")->assertOk()
            ->assertSee(self::money('La cuenta no cuadra: faltan $ 154.000 por repartir. Hay 1 ítem sin dueño.'))
            ->assertSee('Sin dueño');

        $bill->items()->create(['description' => 'Postre', 'amount' => '10000', 'is_common' => true]);
        $this->get("/cuentas/{$bill->id}")->assertOk()
            ->assertSee(self::money('La cuenta no cuadra: sobran $ 10.000. Los ítems suman $ 214.000 y la factura dice $ 204.000.'));
    }

    public function test_an_itemized_bill_is_created_and_its_invoice_typed_line_by_line(): void
    {
        $this->actingAs(User::factory()->create());
        $undo = Repeater::fake();

        Livewire::test(CreateBill::class)
            ->fillForm([
                'name' => 'Trattoria', 'kind' => 'itemized', 'eaten_on' => '2026-12-08', 'amount' => 90000, 'tip' => 0,
                'diners' => [['person_id' => self::person('Ana'), 'pays' => true], ['person_id' => self::person('Beto'), 'pays' => true]],
            ])
            ->call('create')
            ->assertHasNoFormErrors()
            // Straight to where the invoice is typed in.
            ->assertRedirect(BillResource::getUrl('edit', ['record' => Bill::firstOrFail()]));

        $undo();

        $bill = Bill::firstOrFail();
        [$ana, $beto] = $bill->diners->all();
        $this->assertSame(BillKind::Itemized, $bill->kind);
        $this->get("/cuentas/{$bill->id}/datos")->assertOk()->assertSee('Ítems de la factura')->assertSee('Cuenta y comensales');

        $items = fn () => Livewire::test(ItemsRelationManager::class, ['ownerRecord' => $bill, 'pageClass' => EditBill::class]);

        $items()->callAction(TestAction::make('create')->table(), ['description' => 'Pasta', 'amount' => 50000, 'diners' => [$ana->id]])->assertHasNoActionErrors();
        $items()->callAction(TestAction::make('create')->table(), ['description' => 'Entrada', 'amount' => 30000, 'diners' => [$ana->id, $beto->id]])->assertHasNoActionErrors();
        $items()->callAction(TestAction::make('create')->table(), ['description' => 'Servicio', 'amount' => 10000, 'is_common' => true])->assertHasNoActionErrors();
        // A line is somebody's or common; and only of somebody at this table.
        $items()->callAction(TestAction::make('create')->table(), ['description' => 'Vino', 'amount' => 20000, 'diners' => []])->assertHasActionErrors(['diners']);
        $stranger = $this->bill()->diners()->firstOrFail();
        $items()->callAction(TestAction::make('create')->table(), ['description' => 'Vino', 'amount' => 20000, 'diners' => [$stranger->id]])->assertHasActionErrors();

        $this->assertSame(['Pasta', 'Entrada', 'Servicio'], $bill->items()->pluck('description')->all());
        $this->assertSame([1, 2, 3], $bill->items()->pluck('sort_order')->all());
        $this->assertSame([7000000, 2000000], array_column($bill->fresh()->split()->rows, 'due'));

        $items()->assertSee('Ana, Beto')->assertSee('Común: entre los que pagan');

        // An even bill has no invoice to type.
        $this->assertFalse(ItemsRelationManager::canViewForRecord($this->bill(), EditBill::class));
    }

    // --- Money that moved -------------------------------------------------------------------

    /** Balances by name, in cents. */
    private function balances(Bill $bill): array
    {
        $bill = $bill->fresh();
        $names = $bill->diners->pluck('name', 'id');
        $balances = [];
        foreach ($bill->accounts()->rows as $id => $row) {
            $balances[$names[$id]] = $row['balance'];
        }

        return $balances;
    }

    public function test_a_deposit_the_rest_and_a_refund_leave_the_accounts_clear(): void
    {
        $bill = $this->bill();
        [$ana, $beto, $caro] = $bill->diners->all();
        $this->actingAs(User::factory()->create());
        $page = fn () => Livewire::test(BillSplitPage::class, ['record' => $bill->id]);

        // Nothing paid yet: everybody owes their part, and it goes to the restaurant.
        $this->assertSame(['Ana' => -11000000, 'Beto' => -11000000, 'Caro' => -11000000, 'Dani' => 0], $this->balances($bill));
        $this->get("/cuentas/{$bill->id}")->assertOk()
            ->assertSee('Falta pagarle al restaurante')
            ->assertSeeInOrder(['Quién le paga a quién', 'Ana', 'el restaurante', self::money('$ 110.000')]);

        // Ana books with a deposit; Beto pays the rest at the table.
        $page()->callAction('payRestaurant', ['diner_id' => $ana->id, 'amount' => 100000, 'paid_on' => '2026-12-01', 'note' => 'Reserva'])->assertHasNoActionErrors();
        $page()->mountAction('payRestaurant', ['cents' => 23000000])
            ->assertSchemaStateSet(['amount' => 230000.0])
            ->fillForm(['diner_id' => $beto->id])
            ->callMountedAction()->assertHasNoActionErrors();

        $this->assertSame(['Ana' => -1000000, 'Beto' => 12000000, 'Caro' => -11000000, 'Dani' => 0], $this->balances($bill));
        $this->assertSame(
            [['from' => $caro->id, 'to' => $beto->id, 'cents' => 11000000], ['from' => $ana->id, 'to' => $beto->id, 'cents' => 1000000]],
            $bill->fresh()->accounts()->transfers,
        );

        $this->get("/cuentas/{$bill->id}")->assertOk()
            ->assertSeeInOrder(['Pagado al restaurante', self::money('$ 330.000'), 'Falta pagarle al restaurante', self::money('$ 0')])
            ->assertSeeInOrder(['Ana', self::money('Pagó al restaurante $ 100.000'), self::money('Debe $ 10.000')])
            ->assertSeeInOrder(['Beto', self::money('Pagó al restaurante $ 230.000'), self::money('Le deben $ 120.000')])
            ->assertSeeInOrder(['Caro', self::money('Debe $ 110.000')])
            ->assertSeeInOrder(['Ana pagó al restaurante', '1 dic. 2026 · Reserva', self::money('$ 100.000')])
            ->assertSee('Ana: le toca $ 110.000, pagó al restaurante $ 100.000 → debe $ 10.000')
            ->assertSee('Caro → Beto: $ 110.000');

        // Caro gives Beto his money back, from the suggested line: the form comes filled in.
        $page()->mountAction('payDiner', ['line' => true, 'from' => $caro->id, 'to' => $beto->id, 'cents' => 11000000])
            ->assertSchemaStateSet(['diner_id' => $caro->id, 'to_diner_id' => $beto->id, 'amount' => 110000.0])
            ->callMountedAction()->assertHasNoActionErrors();

        $this->assertSame(['Ana' => -1000000, 'Beto' => 1000000, 'Caro' => 0, 'Dani' => 0], $this->balances($bill));
        $this->assertSame([['from' => $ana->id, 'to' => $beto->id, 'cents' => 1000000]], $bill->fresh()->accounts()->transfers);
        $this->get("/cuentas/{$bill->id}")->assertOk()
            ->assertSee('Caro le dio a Beto')
            // The text for the group adds up line by line: 230.000 − 110.000 − 110.000 = 10.000.
            ->assertSee('Beto: le toca $ 110.000, pagó al restaurante $ 230.000, recibió de otros $ 110.000 → le deben $ 10.000')
            ->assertSee('Caro: le toca $ 110.000, les dio a otros $ 110.000 → a paz y salvo')
            ->assertSeeInOrder(['Caro', self::money('Les dio a otros $ 110.000'), 'A paz y salvo']);

        // Ana settles: nobody owes anybody.
        $page()->callAction('payDiner', ['diner_id' => $ana->id, 'to_diner_id' => $beto->id, 'amount' => 10000, 'paid_on' => '2026-12-06'])->assertHasNoActionErrors();

        $this->assertSame(['Ana' => 0, 'Beto' => 0, 'Caro' => 0, 'Dani' => 0], $this->balances($bill));
        $this->get("/cuentas/{$bill->id}")->assertOk()
            ->assertSee('Nadie le debe a nadie: todos a paz y salvo.')
            ->assertSee('Todos a paz y salvo.');

        // Taking a payment out puts the accounts back.
        $refund = $bill->payments()->where('diner_id', $caro->id)->firstOrFail();
        $page()->callAction(TestAction::make('removePayment')->arguments(['payment' => $refund->id]));

        $this->assertSame(['Ana' => 0, 'Beto' => 11000000, 'Caro' => -11000000, 'Dani' => 0], $this->balances($bill));
    }

    public function test_somebody_who_does_not_pay_a_part_can_still_put_the_money_up(): void
    {
        $bill = $this->bill();
        [$ana, $beto, $caro, $dani] = $bill->diners->all();
        $bill->payments()->create(['diner_id' => $dani->id, 'amount' => '330000', 'paid_on' => '2026-12-05']);

        $this->assertSame(['Ana' => -11000000, 'Beto' => -11000000, 'Caro' => -11000000, 'Dani' => 33000000], $this->balances($bill));
        $this->assertSame([$dani->id, $dani->id, $dani->id], array_column($bill->fresh()->accounts()->transfers, 'to'));
    }

    public function test_paying_the_restaurant_more_than_the_bill_is_flagged(): void
    {
        $bill = $this->bill();
        $bill->payments()->create(['diner_id' => $bill->diners[0]->id, 'amount' => '350000', 'paid_on' => '2026-12-05']);
        $this->actingAs(User::factory()->create());

        $this->get("/cuentas/{$bill->id}")->assertOk()
            ->assertSee('Pagado de más al restaurante')
            ->assertSee(self::money('Los pagos al restaurante suman $ 20.000 más que la cuenta.'));
    }

    public function test_a_payment_must_make_sense(): void
    {
        $bill = $this->bill();
        [$ana, $beto] = $bill->diners->all();
        $stranger = Bill::create(['name' => 'Otra', 'eaten_on' => '2026-12-06', 'amount' => '1000'])->diners()->create(['name' => 'Eva']);
        $this->actingAs(User::factory()->create());
        $page = fn () => Livewire::test(BillSplitPage::class, ['record' => $bill->id]);

        $page()->callAction('payRestaurant', ['diner_id' => null, 'amount' => 0, 'paid_on' => null])->assertHasActionErrors(['diner_id', 'amount', 'paid_on']);
        $page()->callAction('payRestaurant', ['diner_id' => $stranger->id, 'amount' => 5000, 'paid_on' => '2026-12-05'])->assertHasActionErrors(['diner_id']);
        $page()->callAction('payDiner', ['diner_id' => $ana->id, 'to_diner_id' => $ana->id, 'amount' => 5000, 'paid_on' => '2026-12-05'])->assertHasActionErrors(['to_diner_id']);
        $page()->callAction('payDiner', ['diner_id' => $ana->id, 'to_diner_id' => $stranger->id, 'amount' => 5000, 'paid_on' => '2026-12-05'])->assertHasActionErrors(['to_diner_id']);

        $this->assertSame(0, $bill->payments()->count());

        // A payment of another bill is not removed from here.
        $other = $stranger->bill->payments()->create(['diner_id' => $stranger->id, 'amount' => '1000', 'paid_on' => '2026-12-06']);
        $page()->callAction(TestAction::make('removePayment')->arguments(['payment' => $other->id]));
        $this->assertNotNull($other->fresh());
    }

    public function test_a_diner_with_payments_cannot_be_taken_off_the_bill(): void
    {
        $bill = $this->bill();
        [$ana, $beto, $caro, $dani] = $bill->diners->all();
        $bill->payments()->create(['diner_id' => $ana->id, 'amount' => '100000', 'paid_on' => '2026-12-01']);
        $bill->payments()->create(['diner_id' => $beto->id, 'to_diner_id' => $caro->id, 'amount' => '5000', 'paid_on' => '2026-12-01']);
        $this->actingAs(User::factory()->create());

        $without = function (string $name) use ($bill) {
            $page = Livewire::test(EditBill::class, ['record' => $bill->id]);
            $state = array_filter($page->get('data.diners'), fn (array $row): bool => $row['name'] !== $name);

            return $page->set('data.diners', $state)->call('save');
        };

        // Who paid, and who received, stay. Somebody with no money on record can go.
        $without('Ana')->assertNotified('No se puede quitar a Ana');
        $without('Caro')->assertNotified('No se puede quitar a Caro');
        $this->assertSame(['Ana', 'Beto', 'Caro', 'Dani'], $bill->fresh()->diners->pluck('name')->all());

        $without('Dani')->assertHasNoFormErrors();
        $this->assertSame(['Ana', 'Beto', 'Caro'], $bill->fresh()->diners->pluck('name')->all());
    }

    public function test_deleting_a_bill_takes_its_payments_with_it(): void
    {
        $bill = $this->bill();
        $bill->payments()->create(['diner_id' => $bill->diners[0]->id, 'to_diner_id' => $bill->diners[1]->id, 'amount' => '5000', 'paid_on' => '2026-12-01']);
        $this->actingAs(User::factory()->create());

        Livewire::test(EditBill::class, ['record' => $bill->id])->callAction('delete');

        $this->assertSame([0, 0, 0], [Bill::count(), Diner::count(), Payment::count()]);
    }

    public function test_a_bill_without_payers_says_so(): void
    {
        $bill = Bill::create(['name' => 'Vacía', 'eaten_on' => '2026-12-06', 'amount' => '50000']);
        $bill->diners()->create(['name' => 'Eva', 'pays' => false]);
        $this->actingAs(User::factory()->create());

        $this->get("/cuentas/{$bill->id}")->assertOk()->assertSee('Nadie paga todavía');
    }

    public function test_editing_the_diners_keeps_the_ones_that_stay(): void
    {
        $bill = $this->bill();
        $ana = $this->diner($bill, 'Ana');
        $this->actingAs(User::factory()->create());

        $page = Livewire::test(EditBill::class, ['record' => $bill->id]);
        $state = $page->get('data.diners');
        $key = array_key_first(array_filter($state, fn (array $row): bool => $row['name'] === 'Dani'));
        unset($state[$key]);

        $page->set('data.diners', $state)->set('data.amount', 600000)->call('save')->assertHasNoFormErrors();

        $this->assertSame(['Ana', 'Beto', 'Caro'], $bill->fresh()->diners->pluck('name')->all());
        $this->assertSame($ana->id, $this->diner($bill, 'Ana')->id);
        $this->assertSame(21000000, $bill->fresh()->split()->rows[$ana->id]['due']);
    }

    // --- One diner pays for others -----------------------------------------------------------

    /** Links through the form, as the owner does. */
    private function link(Bill $bill, string $payer, array $diners)
    {
        return Livewire::test(BillSplitPage::class, ['record' => $bill->id])->callAction('linkPayer', [
            'payer_id' => $this->diner($bill, $payer)->id,
            'diner_ids' => array_map(fn (string $name): int => $this->diner($bill, $name)->id, $diners),
        ]);
    }

    public function test_a_diner_puts_up_the_money_of_another_who_still_sees_their_part(): void
    {
        $bill = $this->bill();
        $this->actingAs(User::factory()->create());

        $this->link($bill, 'Ana', ['Beto'])->assertHasNoActionErrors()
            ->assertSee('Ana paga por Beto')
            ->assertSee(self::money('Pone $ 220.000: lo suyo y lo de Beto'))
            ->assertSee('Lo paga Ana')
            ->assertSee('Beto: $ 110.000 (lo paga Ana)');

        [$ana, $beto, $caro] = [$this->diner($bill, 'Ana'), $this->diner($bill, 'Beto'), $this->diner($bill, 'Caro')];
        $this->assertSame([
            ['from' => $ana->id, 'to' => 0, 'cents' => 22000000],
            ['from' => $caro->id, 'to' => 0, 'cents' => 11000000],
            ['from' => $beto->id, 'to' => $ana->id, 'cents' => 11000000],
        ], $bill->fresh()->accounts()->transfers);

        // Saving the bill's data keeps the link; taking it off is one click.
        Livewire::test(EditBill::class, ['record' => $bill->id])->call('save')->assertHasNoFormErrors();
        $this->assertSame($ana->id, $beto->fresh()->paid_by_id);

        Livewire::test(BillSplitPage::class, ['record' => $bill->id])
            ->callAction(TestAction::make('unlinkPayer')->arguments(['diner' => $beto->id]))->assertDontSee('Ana paga por Beto');
        $this->assertNull($beto->fresh()->paid_by_id);
    }

    public function test_a_link_must_make_sense(): void
    {
        $bill = $this->bill();
        $this->actingAs(User::factory()->create());

        $this->link($bill, 'Ana', ['Ana'])->assertHasActionErrors(['diner_ids']);
        $this->link($bill, 'Ana', ['Dani'])->assertHasActionErrors(['diner_ids']);
        $this->link($bill, 'Dani', ['Ana'])->assertHasActionErrors(['payer_id']);

        $this->link($bill, 'Ana', ['Beto'])->assertHasNoActionErrors();
        // No chains, either way round.
        $this->link($bill, 'Beto', ['Caro'])->assertHasActionErrors(['payer_id']);
        $this->link($bill, 'Caro', ['Ana'])->assertHasActionErrors(['diner_ids']);
    }

    public function test_a_link_without_effect_is_said_and_goes_with_whoever_paid(): void
    {
        $bill = $this->bill();
        $this->actingAs(User::factory()->create());
        $this->link($bill, 'Ana', ['Beto']);

        $this->diner($bill, 'Ana')->update(['pays' => false]);
        $this->assertSame([], $bill->fresh()->payerLinks());
        $this->get("/cuentas/{$bill->id}")->assertSee('Ana paga por Beto')->assertSee('Sin efecto');

        $this->diner($bill, 'Ana')->delete();
        $this->assertNull($this->diner($bill, 'Beto')->paid_by_id);

        $this->link($bill, 'Beto', ['Caro']);
        $bill->fresh()->delete();
        $this->assertSame(0, Diner::count());
    }

    public function test_an_invited_diner_who_is_also_linked_owes_nothing(): void
    {
        $bill = $this->bill();
        $this->actingAs(User::factory()->create());
        $this->link($bill, 'Ana', ['Beto']);
        $bill->covers()->create(['payer_id' => $this->diner($bill, 'Ana')->id, 'diner_id' => $this->diner($bill, 'Beto')->id, 'percent' => 100]);

        $this->assertSame([
            ['from' => $this->diner($bill, 'Ana')->id, 'to' => 0, 'cents' => 22000000],
            ['from' => $this->diner($bill, 'Caro')->id, 'to' => 0, 'cents' => 11000000],
        ], $bill->fresh()->accounts()->transfers);
    }
}
