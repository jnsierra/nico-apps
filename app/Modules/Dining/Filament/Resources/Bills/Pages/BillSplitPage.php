<?php

namespace App\Modules\Dining\Filament\Resources\Bills\Pages;

use App\Modules\Dining\Filament\Resources\Bills\BillResource;
use App\Modules\Dining\Models\Bill;
use App\Modules\Dining\Models\Cover;
use App\Modules\Dining\Models\Diner;
use App\Modules\Dining\Support\BillSummary;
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
use Filament\Support\Icons\Heroicon;

/**
 * First screen of a bill: what is each diner's part, the money that moved and who still owes whom.
 * Covers and payments are stored; every amount and balance is computed on every load.
 */
class BillSplitPage extends Page
{
    use InteractsWithRecord;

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
        return $this->bill()->eaten_on->translatedFormat('j M Y');
    }

    private function bill(): Bill
    {
        return $this->getRecord();
    }

    protected function getViewData(): array
    {
        return ['summary' => BillSummary::for($this->bill())];
    }

    /** id => name of the diners who pay: the only ones who can cover or be covered. */
    private function payers(bool $withSeats = false): array
    {
        return $this->bill()->diners()->where('pays', true)
            ->when($withSeats, fn ($query) => $query->where('seats', '>', 0))
            ->pluck('name', 'id')->all();
    }

    /** "X pays a percentage of Y's part", on top of X's own seats. One line per pair: saving again replaces it. */
    public function coverAction(): Action
    {
        return Action::make('cover')
            ->label('Cubrir la cuenta de otro')
            ->icon(Heroicon::OutlinedGift)
            ->modalHeading('Cubrir la cuenta de otro')
            ->modalDescription('Quien cubre paga su propio cupo y, además, el porcentaje que indiques de la cuenta de otro comensal.')
            ->modalSubmitActionLabel('Guardar')
            ->modalWidth('lg')
            ->fillForm(['percent' => 100])
            ->schema([
                Select::make('payer_id')->label('Quién cubre')->options(fn (): array => $this->payers())->required(),
                Select::make('diner_id')->label('A quién le cubre')->options(fn (): array => $this->payers(withSeats: true))->required()
                    ->different('payer_id')
                    ->validationMessages(['different' => 'Nadie se cubre a sí mismo: elige a otro comensal.']),
                TextInput::make('percent')->label('Qué porcentaje de su cuenta')->suffix('%')
                    ->numeric()->required()->minValue(0.01)->maxValue(100)->step(0.01)
                    ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                        $others = $this->bill()->covers()
                            ->where('diner_id', (int) $get('diner_id'))
                            ->where('payer_id', '!=', (int) $get('payer_id'))
                            ->get()->sum(fn (Cover $cover): int => Money::scale($cover->percent, 2));

                        if (is_numeric($value) && $others + Money::scale($value, 2) > 10000) {
                            $fail('A esa persona ya le cubren el '.Money::formatWeight($others).' %: queda máximo el '.Money::formatWeight(10000 - $others).' %.');
                        }
                    }),
            ])
            ->action(function (array $data): void {
                Cover::updateOrCreate(
                    ['bill_id' => $this->bill()->id, 'payer_id' => $data['payer_id'], 'diner_id' => $data['diner_id']],
                    ['percent' => $data['percent']],
                );
                Notification::make()->title('Guardado')->success()->send();
            });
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
                TextInput::make('amount')->label('Cuánto')->numeric()->required()->minValue(0.01)->step(0.01),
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
                TextInput::make('amount')->label('Cuánto')->numeric()->required()->minValue(0.01)->step(0.01),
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
            ->action(fn (array $arguments) => $this->bill()->payments()->whereKey($arguments['payment'] ?? null)->delete());
    }

    /** id => name of everybody at the table: anybody can put money up, even who does not pay a part. */
    private function diners(): array
    {
        return $this->bill()->diners()->pluck('name', 'id')->all();
    }
}
