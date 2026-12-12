<?php

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Dining\Filament\Resources\Bills\BillResource;
use App\Modules\Dining\Filament\Resources\Bills\Pages\BillSplitPage;
use App\Modules\Dining\Filament\Resources\Bills\Pages\CreateBill;
use App\Modules\Dining\Filament\Resources\Bills\Pages\EditBill;
use App\Modules\Dining\Models\Bill;
use App\Modules\Dining\Models\Diner;
use App\Modules\Dining\Support\BillSummary;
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
            ->assertSee('Ana: $ 110.000');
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

    public function test_diners_are_ticked_as_paid_and_the_rest_is_what_is_left_to_collect(): void
    {
        $bill = $this->bill();
        $ana = $this->diner($bill, 'Ana');
        $this->actingAs(User::factory()->create());

        Livewire::test(BillSplitPage::class, ['record' => $bill->id])
            ->callAction(TestAction::make('togglePaid')->arguments(['diner' => $ana->id]))
            ->assertSee('Ya pagó');

        $this->assertTrue($ana->fresh()->has_paid);
        $this->assertContains(['label' => 'Falta por recoger', 'value' => self::money('$ 220.000')], BillSummary::for($bill->fresh())->totals);

        // A diner of another bill is not touched.
        $other = Bill::create(['name' => 'Otra', 'eaten_on' => '2026-12-06', 'amount' => '1000'])->diners()->create(['name' => 'Eva']);
        Livewire::test(BillSplitPage::class, ['record' => $bill->id])
            ->callAction(TestAction::make('togglePaid')->arguments(['diner' => $other->id]));

        $this->assertFalse($other->fresh()->has_paid);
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
