<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Dining\Filament\Resources\Bills\BillResource;
use App\Modules\Dining\Filament\Resources\Bills\Pages\BillSplitPage;
use App\Modules\Dining\Filament\Resources\Bills\Pages\CreateBill;
use App\Modules\Dining\Filament\Resources\Bills\Pages\EditBill;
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
                    ['name' => 'Ana', 'pays' => true, 'seats' => 2],
                    ['name' => 'Beto', 'pays' => true, 'seats' => 1],
                    ['name' => 'Caro', 'pays' => false],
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
            ->fillForm(['name' => 'Asadero', 'eaten_on' => '2026-12-10', 'amount' => 200000, 'diners' => [['name' => '', 'pays' => true, 'seats' => 1]]])
            ->call('create')
            ->assertHasFormErrors(['diners.0.name']);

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
            ->callAction('cover', ['payer_id' => $ana->id, 'diner_id' => $beto->id, 'percent' => 50])
            ->assertHasNoActionErrors()
            ->assertSee('Ana paga el 50 % de la cuenta de Beto')
            ->assertSee(self::money('+ 50 % de la cuenta de Beto · $ 55.000'))
            ->assertSee(self::money('− Ana le cubre el 50 % · $ 55.000'));

        $due = array_map(fn (array $row): int => $row['due'], $bill->fresh()->split()->rows);
        $this->assertSame([$ana->id => 16500000, $beto->id => 5500000, $caro->id => 11000000, $dani->id => 0], $due);

        // Saving the same pair again replaces the line instead of adding another.
        Livewire::test(BillSplitPage::class, ['record' => $bill->id])
            ->callAction('cover', ['payer_id' => $ana->id, 'diner_id' => $beto->id, 'percent' => 100])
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

        $cover = fn (Diner $payer, Diner $diner, int $percent) => Livewire::test(BillSplitPage::class, ['record' => $bill->id])
            ->callAction('cover', ['payer_id' => $payer->id, 'diner_id' => $diner->id, 'percent' => $percent]);

        // Nobody covers themselves; whoever does not pay neither covers nor has a part to cover;
        // and a diner is never covered beyond 100 %.
        $cover($ana, $ana, 50)->assertHasActionErrors(['diner_id']);
        $cover($dani, $ana, 50)->assertHasActionErrors(['payer_id']);
        $cover($ana, $dani, 50)->assertHasActionErrors(['diner_id']);
        $cover($caro, $beto, 40)->assertHasActionErrors(['percent']);
        $cover($caro, $beto, 120)->assertHasActionErrors(['percent']);

        $this->assertSame(1, $bill->covers()->count());

        $cover($caro, $beto, 30)->assertHasNoActionErrors();
        $this->assertSame(0, $bill->fresh()->split()->rows[$beto->id]['due']);
    }

    public function test_a_cover_stops_counting_when_one_of_the_two_no_longer_pays(): void
    {
        $bill = $this->bill();
        [$ana, $beto] = $bill->diners->all();
        $bill->covers()->create(['payer_id' => $ana->id, 'diner_id' => $beto->id, 'percent' => 50]);
        $beto->update(['pays' => false]);
        $this->actingAs(User::factory()->create());

        $this->get("/cuentas/{$bill->id}")->assertOk()->assertSee('Sin efecto');
        $this->assertSame(16500000, $bill->fresh()->split()->rows[$ana->id]['due']);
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
}
