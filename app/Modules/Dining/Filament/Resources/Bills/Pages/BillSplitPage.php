<?php

namespace App\Modules\Dining\Filament\Resources\Bills\Pages;

use App\Filament\Support\MoneyInput;
use App\Filament\Support\ReviewsPayments;
use App\Models\Person;
use App\Modules\Dining\Filament\Resources\Bills\BillResource;
use App\Modules\Dining\Models\Bill;
use App\Modules\Dining\Models\Cover;
use App\Modules\Dining\Models\Diner;
use App\Modules\Dining\Support\BillSummary;
use App\Modules\Dining\Support\DiningEvents;
use App\Support\Accounts\GeneralAccounts;
use App\Support\Allocation;
use App\Support\Money;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;

/**
 * First screen of a bill: what is each diner's part, the money that moved and who still owes whom.
 * Covers and payments are stored; every amount and balance is computed on every load.
 */
class BillSplitPage extends Page
{
    use InteractsWithRecord;
    use ReviewsPayments;

    protected static string $resource = BillResource::class;

    protected string $view = 'dining.split';

    protected static ?string $navigationLabel = 'Reparto';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
    }

    public function getTitle(): string
    {
        return $this->bill()->name;
    }

    public function getBreadcrumb(): ?string
    {
        return 'Reparto';
    }

    public function getSubheading(): ?string
    {
        return $this->bill()->eaten_on->translatedFormat('j M Y').' · '.$this->bill()->kind->getLabel();
    }

    private function bill(): Bill
    {
        return $this->getRecord();
    }

    protected function getViewData(): array
    {
        return [
            'summary' => BillSummary::for($this->bill()),
            'itemsUrl' => BillResource::getUrl('edit', ['record' => $this->bill()]),
            'crossing' => app(GeneralAccounts::class)->openCrossing(DiningEvents::KEY, $this->bill()->id),
        ] + $this->paymentProposalsData();
    }

    protected function reviewTarget(): array
    {
        return [DiningEvents::KEY, $this->bill()->id];
    }

    protected function reviewPeople(): array
    {
        return $this->diners();
    }

    protected function reviewCurrency(): string
    {
        return 'COP';
    }

    protected function enterPayment(array $payment): void
    {
        $this->bill()->payments()->create(['diner_id' => $payment['from'], 'to_diner_id' => $payment['to']] + $payment);
        Notification::make()->title('Pago aprobado')->success()->send();
    }

    /** id => name of the diners who pay: the only ones who can take over somebody else's part. */
    private function payers(): array
    {
        return $this->bill()->diners()->where('pays', true)->pluck('name', 'id')->all();
    }

    /**
     * "X pays a percentage of Y's part", on top of X's own. Y may be somebody who does not pay: then it
     * says who pays for them. Several payers share the percentage in equal parts. One line per pair:
     * saving again replaces it.
     */
    public function coverAction(): Action
    {
        // Drawn twice: as the button of its card, and small next to somebody who does not pay ("diner").
        $line = fn (array $arguments): bool => ! empty($arguments['diner']);

        return Action::make('cover')
            ->label(fn (array $arguments): string => $line($arguments) ? 'Quién paga su cuenta' : 'Cubrir la cuenta de otro')
            ->icon(Heroicon::OutlinedGift)
            ->color(fn (array $arguments): string => $line($arguments) ? 'gray' : 'primary')
            ->size(fn (array $arguments): string => $line($arguments) ? 'sm' : 'md')
            ->modalHeading('Cubrir la cuenta de otro')
            ->modalDescription('Quien cubre paga lo suyo y, además, el porcentaje que indiques de la cuenta de otro comensal. Si eliges a varios, se lo reparten en partes iguales. Sirve también para decir quién paga lo de alguien que no paga.')
            ->modalSubmitActionLabel('Guardar')
            ->modalWidth('lg')
            ->fillForm(fn (array $arguments): array => ['diner_id' => $arguments['diner'] ?? null, 'percent' => 100])
            ->schema([
                Select::make('diner_id')->label('A quién le cubren')->options(fn (): array => $this->diners())->required(),
                Select::make('payer_ids')->label('Quién o quiénes cubren')->multiple()->options(fn (): array => $this->payers())->required()
                    ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                        $chosen = array_map('intval', (array) $value);

                        if (in_array((int) $get('diner_id'), $chosen, true)) {
                            $fail('Nadie se cubre a sí mismo: quita a esa persona de quienes cubren.');
                        } elseif (array_diff($chosen, array_keys($this->payers()))) {
                            $fail('Solo puede cubrir alguien de esta cuenta que pague.');
                        }
                    }),
                TextInput::make('percent')->label('Qué porcentaje de su cuenta, entre todos')->suffix('%')
                    ->numeric()->required()->minValue(0.01)->maxValue(100)->step(0.01)
                    ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                        $others = $this->bill()->covers()
                            ->where('diner_id', (int) $get('diner_id'))
                            ->whereNotIn('payer_id', array_map('intval', (array) $get('payer_ids')))
                            ->get()->sum(fn (Cover $cover): int => Money::scale($cover->percent, 2));

                        if (is_numeric($value) && $others + Money::scale($value, 2) > 10000) {
                            $fail('A esa persona ya le cubren el '.Money::formatWeight($others).' %: queda máximo el '.Money::formatWeight(10000 - $others).' %.');
                        }
                    }),
            ])
            ->action(function (array $data): void {
                $payers = array_values(array_unique(array_map('intval', $data['payer_ids'])));
                // 100 % among three is 33,34 + 33,33 + 33,33: it always adds up to what was typed.
                $percents = Allocation::byWeight(Money::scale($data['percent'], 2), array_fill_keys($payers, 1), array_flip($payers));

                DB::transaction(function () use ($percents, $data): void {
                    foreach ($percents as $payerId => $percent) {
                        Cover::updateOrCreate(
                            ['bill_id' => $this->bill()->id, 'payer_id' => $payerId, 'diner_id' => $data['diner_id']],
                            ['percent' => Money::fromCents($percent)],
                        );
                    }
                });

                Notification::make()->title('Guardado')->success()->send();
            });
    }

    /**
     * "X puts up the money for Y": what is Y's stays theirs, and they owe it to X instead of to the
     * restaurant. Not a cover, which takes Y's part away from them.
     */
    public function linkPayerAction(): Action
    {
        return Action::make('linkPayer')
            ->label('Enlazar')
            ->icon(Heroicon::OutlinedLink)
            ->modalHeading('Una persona paga por otras')
            ->modalDescription('Quien paga pone la plata de todos los que elijas. A cada uno le sigue tocando lo suyo, y se lo debe a quien pagó por él.')
            ->modalSubmitActionLabel('Guardar')
            ->modalWidth('lg')
            ->schema([
                Select::make('payer_id')->label('Quién paga')->required()
                    // No chains: whoever has somebody paying for them cannot pay for others.
                    ->options(fn (): array => $this->bill()->diners()->where('pays', true)->whereNull('paid_by_id')->pluck('name', 'id')->all()),
                Select::make('diner_ids')->label('Por quién o quiénes')->multiple()->options(fn (): array => $this->payers())->required()
                    ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                        $chosen = array_map('intval', (array) $value);

                        if (in_array((int) $get('payer_id'), $chosen, true)) {
                            $fail('Quien paga ya pone lo suyo: quita a esa persona de la lista.');
                        } elseif (array_diff($chosen, array_keys($this->payers()))) {
                            $fail('Solo se puede enlazar a alguien de esta cuenta que pague.');
                        } elseif ($busy = $this->bill()->diners()->whereIn('id', $this->bill()->diners()->whereIn('paid_by_id', $chosen)->pluck('paid_by_id'))->pluck('name')->all()) {
                            $fail(implode(', ', $busy).' ya paga por alguien más: quita primero ese enlace.');
                        }
                    }),
            ])
            ->action(function (array $data): void {
                $this->bill()->diners()->whereKey($data['diner_ids'])->update(['paid_by_id' => $data['payer_id']]);
                Notification::make()->title('Guardado')->success()->send();
            });
    }

    public function unlinkPayerAction(): Action
    {
        return Action::make('unlinkPayer')
            ->label('Quitar')
            ->icon(Heroicon::OutlinedXMark)
            ->size('sm')
            ->color('gray')
            ->action(fn (array $arguments) => $this->diner($arguments)?->update(['paid_by_id' => null]));
    }

    /** One diner, edited in place: whether they pay and how, without leaving the split. */
    public function editDinerAction(): Action
    {
        return Action::make('editDiner')
            ->label('Editar')
            ->icon(Heroicon::OutlinedPencil)
            ->size('sm')
            ->color('gray')
            ->modalHeading(fn (array $arguments): string => 'Editar a '.($this->diner($arguments)?->name ?? 'comensal'))
            ->modalSubmitActionLabel('Guardar')
            ->modalWidth('lg')
            ->fillForm(function (array $arguments): array {
                $diner = $this->diner($arguments);

                return $diner ? ['person_id' => $diner->person_id ?? Person::byName($diner->name)] + $diner->only(['pays', 'seats', 'fixed_amount']) : [];
            })
            ->schema(fn (Schema $schema, array $arguments): Schema => $schema->columns(['default' => 2, 'sm' => 4])
                ->components(BillResource::dinerFields(
                    fn (): bool => $this->bill()->isItemized(),
                    fn (): array => $this->bill()->diners()->whereNotNull('person_id')->whereKeyNot($arguments['diner'] ?? null)->pluck('person_id')->all(),
                )))
            ->action(function (array $data, array $arguments): void {
                $this->diner($arguments)?->update(BillResource::dinerData($data));
            });
    }

    /** The diner an action is about, only if they are at this table. */
    private function diner(array $arguments): ?Diner
    {
        return $this->bill()->diners()->whereKey($arguments['diner'] ?? null)->first();
    }

    public function removeCoverAction(): Action
    {
        return Action::make('removeCover')
            ->label('Quitar')
            ->icon(Heroicon::OutlinedXMark)
            ->size('sm')
            ->color('gray')
            ->action(fn (array $arguments) => $this->bill()->covers()->whereKey($arguments['cover'] ?? null)->delete());
    }

    /** Money paid to the restaurant: the deposit to book, the bill at the table. */
    public function payRestaurantAction(): Action
    {
        return self::asLineButton(Action::make('payRestaurant'), 'Pago al restaurante', Heroicon::OutlinedBanknotes, 'primary')
            ->modalHeading('Registrar un pago al restaurante')
            ->modalDescription('Quién puso la plata y cuánto: el abono de la reserva, el resto de la cuenta… Uno por cada persona que pagó.')
            ->modalSubmitActionLabel('Guardar')
            ->modalWidth('lg')
            ->fillForm(fn (array $arguments): array => [
                'diner_id' => $arguments['from'] ?? null,
                'amount' => isset($arguments['cents']) ? (float) Money::fromCents((int) $arguments['cents']) : null,
                'paid_on' => today()->toDateString(),
            ])
            ->schema([
                Select::make('diner_id')->label('Quién pagó')->options(fn (): array => $this->diners())->required(),
                MoneyInput::make('amount')->label('Cuánto')->required()->minValue(0.01),
                DatePicker::make('paid_on')->label('Fecha')->required(),
                TextInput::make('note')->label('Concepto')->placeholder('Reserva, resto de la cuenta…')->maxLength(255),
            ])
            ->action(function (array $data): void {
                $this->bill()->payments()->create($data);
                Notification::make()->title('Pago registrado')->success()->send();
            });
    }

    /** Money one diner hands to another: giving back what somebody else put up. */
    public function payDinerAction(): Action
    {
        return self::asLineButton(Action::make('payDiner'), 'Pago entre comensales', Heroicon::OutlinedArrowsRightLeft, 'gray')
            ->modalHeading('Registrar un pago entre comensales')
            ->modalDescription('Para cuando alguien le devuelve plata a quien pagó de más. No cambia lo que le toca a cada uno, solo quién le debe a quién.')
            ->modalSubmitActionLabel('Guardar')
            ->modalWidth('lg')
            ->fillForm(fn (array $arguments): array => [
                'diner_id' => $arguments['from'] ?? null,
                'to_diner_id' => $arguments['to'] ?? null,
                'amount' => isset($arguments['cents']) ? (float) Money::fromCents((int) $arguments['cents']) : null,
                'paid_on' => today()->toDateString(),
            ])
            ->schema([
                Select::make('diner_id')->label('Quién entrega la plata')->options(fn (): array => $this->diners())->required(),
                Select::make('to_diner_id')->label('Quién la recibe')->options(fn (): array => $this->diners())->required()
                    ->different('diner_id')
                    ->validationMessages(['different' => 'Elige a otra persona: nadie se paga a sí mismo.']),
                MoneyInput::make('amount')->label('Cuánto')->required()->minValue(0.01),
                DatePicker::make('paid_on')->label('Fecha')->required(),
                TextInput::make('note')->label('Concepto')->maxLength(255),
            ])
            ->action(function (array $data): void {
                $this->bill()->payments()->create($data);
                Notification::make()->title('Pago registrado')->success()->send();
            });
    }

    /**
     * The two payment forms are drawn twice: as buttons of the "Pagos" card, and next to each suggested
     * payment ("line" argument), small and already filled in.
     */
    private static function asLineButton(Action $action, string $label, Heroicon $icon, string $color): Action
    {
        $line = fn (array $arguments): bool => ! empty($arguments['line']);

        return $action
            ->label(fn (array $arguments): string => $line($arguments) ? 'Registrar pago' : $label)
            ->icon(fn (array $arguments): Heroicon => $line($arguments) ? Heroicon::OutlinedCheck : $icon)
            ->color(fn (array $arguments): string => $line($arguments) ? 'gray' : $color)
            ->size(fn (array $arguments): string => $line($arguments) ? 'sm' : 'md');
    }

    public function removePaymentAction(): Action
    {
        return Action::make('removePayment')
            ->label('Quitar')
            ->icon(Heroicon::OutlinedXMark)
            ->size('sm')
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading('Quitar este pago')
            ->modalDescription('Las cuentas vuelven a quedar como si esa plata no se hubiera movido.')
            ->modalSubmitActionLabel('Quitar')
            ->action(fn (array $arguments) => $this->bill()->payments()->whereNull('crossing_id')->whereKey($arguments['payment'] ?? null)->delete());
    }

    /** id => name of everybody at the table: anybody can put money up, even who does not pay a part. */
    private function diners(): array
    {
        return $this->bill()->diners()->pluck('name', 'id')->all();
    }
}
