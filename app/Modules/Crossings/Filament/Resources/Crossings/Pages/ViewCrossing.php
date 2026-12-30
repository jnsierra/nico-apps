<?php

namespace App\Modules\Crossings\Filament\Resources\Crossings\Pages;

use App\Filament\Support\MoneyInput;
use App\Filament\Support\ReviewsPayments;
use App\Models\Person;
use App\Modules\Crossings\Filament\Pages\MappingPage;
use App\Modules\Crossings\Filament\Resources\Crossings\CrossingResource;
use App\Modules\Crossings\Models\Crossing;
use App\Modules\Crossings\Support\CrossingAccounts;
use App\Support\Money;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Support\Icons\Heroicon;

/** One crossing: who pays whom, what has been paid and where each balance comes from. */
class ViewCrossing extends Page
{
    use InteractsWithRecord;
    use ReviewsPayments;

    protected static string $resource = CrossingResource::class;

    protected string $view = 'crossings.crossing';

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
    }

    public function getTitle(): string
    {
        return $this->crossing()->name;
    }

    public function getBreadcrumb(): ?string
    {
        return 'Cuentas';
    }

    public function getSubheading(): ?string
    {
        return $this->crossing()->isOpen()
            ? 'Por pagar: los eventos quedan en ceros cuando todos hayan pagado'
            : 'Cerrado el '.$this->crossing()->closed_at->translatedFormat('j M Y').': todos los eventos quedaron en ceros';
    }

    private function crossing(): Crossing
    {
        return $this->getRecord();
    }

    protected function getViewData(): array
    {
        $crossing = $this->crossing();

        return [
            'crossing' => $crossing,
            'accounts' => CrossingAccounts::for($crossing),
            'payments' => $crossing->payments()->get(),
            'names' => Person::pluck('name', 'id')->all(),
            'money' => fn (int $cents): string => Money::format($cents, $crossing->currency),
            'mappingUrl' => MappingPage::getUrl(),
        ] + $this->paymentProposalsData();
    }

    protected function reviewTarget(): array
    {
        return [Crossing::KEY, $this->crossing()->id];
    }

    protected function reviewPeople(): array
    {
        return $this->people();
    }

    protected function reviewCurrency(): string
    {
        return $this->crossing()->currency;
    }

    protected function enterPayment(array $payment): void
    {
        if (! $this->crossing()->refresh()->isOpen()) {
            throw new DomainException('Este cruce ya está cerrado: todos quedaron a paz y salvo. Rechaza el aviso, o reabre el cruce si ese pago falta.');
        }
        $this->crossing()->payments()->create(['from_person_id' => $payment['from'], 'to_person_id' => $payment['to']] + $payment);
        $this->close('Pago aprobado');
    }

    /** @return array<int, string> the people of this crossing */
    private function people(): array
    {
        return Person::whereKey(array_keys(CrossingAccounts::for($this->crossing())->balance))->orderBy('name')->pluck('name', 'id')->all();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('changeEvents')
                ->label('Cambiar eventos')->icon(Heroicon::OutlinedPencilSquare)->color('gray')
                ->visible(fn (): bool => $this->crossing()->isOpen())
                ->modalHeading('Cambiar el cruce')
                ->modalSubmitActionLabel('Guardar')
                ->modalWidth('xl')
                ->fillForm(fn (): array => ['name' => $this->crossing()->name, 'events' => CrossingResource::keys($this->crossing())])
                ->schema(fn (): array => CrossingResource::fields($this->crossing()))
                ->action(fn (array $data) => CrossingResource::save($this->crossing(), $data)),
            Action::make('reopen')
                ->label('Reabrir')->icon(Heroicon::OutlinedArrowUturnLeft)->color('gray')
                ->visible(fn (): bool => ! $this->crossing()->isOpen())
                ->requiresConfirmation()
                ->modalHeading('Reabrir el cruce')
                ->modalDescription('Los eventos vuelven a mostrar lo que se debía antes de cerrarlo. Los pagos de este cruce se conservan.')
                ->modalSubmitActionLabel('Reabrir')
                ->action(function (): void {
                    if (array_intersect(CrossingResource::keys($this->crossing()), Crossing::busyEvents($this->crossing()->id))) {
                        Notification::make()->title('No se puede reabrir')->body('Alguno de sus eventos ya está en otro cruce abierto.')->danger()->send();

                        return;
                    }
                    $this->crossing()->reopen();
                }),
            Action::make('deleteCrossing')
                ->label('Borrar')->icon(Heroicon::OutlinedTrash)->color('danger')
                ->visible(fn (): bool => $this->crossing()->isOpen())
                ->requiresConfirmation()
                ->modalHeading('Borrar el cruce')
                ->modalDescription(fn (): string => $this->crossing()->payments()->exists()
                    ? 'Se borran también los pagos registrados en este cruce, y nadie sabrá que esa plata se movió. Los eventos siguen como están.'
                    : 'Los eventos siguen como están.')
                ->modalSubmitActionLabel('Borrar')
                ->action(function (): void {
                    $this->crossing()->delete();
                    $this->redirect(CrossingResource::getUrl('index'));
                }),
        ];
    }

    /** The money moved: the last payment is the one that leaves every event at zero. */
    public function registerPaymentAction(): Action
    {
        return Action::make('registerPayment')
            ->label('Registrar pago')
            ->icon(Heroicon::OutlinedCheck)
            ->size('sm')
            ->color('gray')
            ->modalHeading('Registrar pago')
            ->modalDescription('Cuando todos hayan pagado, los eventos de este cruce quedan en ceros.')
            ->modalSubmitActionLabel('Guardar')
            ->modalWidth('lg')
            ->fillForm(fn (array $arguments): array => [
                'from_person_id' => $arguments['from'] ?? null,
                'to_person_id' => $arguments['to'] ?? null,
                'amount' => isset($arguments['cents']) ? Money::fromCents((int) $arguments['cents']) : null,
                'paid_on' => today()->toDateString(),
            ])
            ->schema(fn (): array => [
                Select::make('from_person_id')->label('Quién paga')->options($this->people())->required()
                    ->different('to_person_id')
                    ->validationMessages(['different' => 'Quien paga y quien recibe no pueden ser la misma persona.']),
                Select::make('to_person_id')->label('Quién recibe')->options($this->people())->required(),
                MoneyInput::make('amount', $this->crossing()->currency)->label('Valor')->required()->minValue(0.01),
                DatePicker::make('paid_on')->label('Fecha')->required(),
                TextInput::make('note')->label('Nota')->maxLength(255),
            ])
            ->action(function (array $data): void {
                if (! $this->crossing()->isOpen()) {
                    return;
                }
                $this->crossing()->payments()->create($data);
                $this->close('Pago registrado');
            });
    }

    /** Whom somebody pays: that person gets everything they owe. */
    public function chooseAction(): Action
    {
        return Action::make('choose')
            ->label('Cambiar a quién')
            ->icon(Heroicon::OutlinedPencil)
            ->size('sm')
            ->color('gray')
            ->modalHeading(fn (array $arguments): string => '¿A quién le paga '.(Person::find($arguments['from'] ?? null)?->name ?? '—').'?')
            ->modalDescription('Le hace una sola transferencia con todo lo que debe. Si es más de lo que le debían a esa persona, ella le pasa el resto a quien falte.')
            ->modalSubmitActionLabel('Guardar')
            ->modalWidth('lg')
            ->fillForm(fn (array $arguments): array => ['to_person_id' => $this->crossing()->choices()->where('person_id', $arguments['from'] ?? null)->value('to_person_id')])
            ->schema(fn (array $arguments): array => [
                Select::make('to_person_id')->label('Le paga a')
                    ->options(array_diff_key($this->people(), [(int) ($arguments['from'] ?? 0) => 0]))
                    ->placeholder('Lo que proponga la app'),
            ])
            ->action(function (array $data, array $arguments): void {
                $from = (int) ($arguments['from'] ?? 0);
                if (! $this->crossing()->isOpen() || ! isset($this->people()[$from])) {
                    return;
                }
                if (blank($data['to_person_id'])) {
                    $this->crossing()->choices()->where('person_id', $from)->delete();
                } else {
                    $this->crossing()->choices()->updateOrCreate(['person_id' => $from], ['to_person_id' => $data['to_person_id']]);
                }
            });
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
            ->action(function (array $arguments): void {
                if ($this->crossing()->isOpen()) {
                    $this->crossing()->payments()->whereKey($arguments['payment'] ?? null)->delete();
                }
            });
    }

    /** Nobody has to pay anything: the events cancel each other out, or what was left changed. */
    public function closeCrossingAction(): Action
    {
        return Action::make('closeCrossing')
            ->label('Dejar los eventos en ceros')
            ->icon(Heroicon::OutlinedCheck)
            ->action(fn () => $this->close('Falta plata por pagar'));
    }

    private function close(string $otherwise): void
    {
        $this->crossing()->closeIfSettled()
            ? Notification::make()->title('Todos a paz y salvo')->body('Los eventos de este cruce quedaron en ceros.')->success()->send()
            : Notification::make()->title($otherwise)->success()->send();
    }
}
