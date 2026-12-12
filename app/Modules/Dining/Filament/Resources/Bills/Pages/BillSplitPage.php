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
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Icons\Heroicon;

/**
 * First screen of a bill: what each diner hands over. Nothing here is stored but the covers and the
 * "already paid" ticks; the amounts are computed on every load.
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

    /** Ticks a diner as "already handed the money over", or unticks them. */
    public function togglePaidAction(): Action
    {
        return Action::make('togglePaid')
            ->label(fn (array $arguments): string => empty($arguments['paid']) ? 'Ya pagó' : 'Deshacer')
            ->icon(fn (array $arguments): Heroicon => empty($arguments['paid']) ? Heroicon::OutlinedCheck : Heroicon::OutlinedArrowUturnLeft)
            ->size('sm')
            ->color('gray')
            ->action(function (array $arguments): void {
                $diner = $this->bill()->diners()->whereKey($arguments['diner'] ?? null)->first();
                $diner?->update(['has_paid' => ! $diner->has_paid]);
            });
    }
}
