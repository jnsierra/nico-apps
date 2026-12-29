<?php

namespace App\Modules\Trips\Filament\Resources\Trips\Pages;

use App\Filament\Support\MoneyInput;
use App\Modules\Trips\Filament\Resources\Trips\RelationManagers\PaymentsRelationManager;
use App\Modules\Trips\Filament\Resources\Trips\TripResource;
use App\Modules\Trips\Filament\Support\SplitEditor;
use App\Modules\Trips\Models\Participant;
use App\Modules\Trips\Models\Payment;
use App\Modules\Trips\Models\PlannedTransfer;
use App\Modules\Trips\Models\Trip;
use App\Modules\Trips\Support\AccountAsOf;
use App\Modules\Trips\Support\Split;
use App\Modules\Trips\Support\TripEvents;
use App\Modules\Trips\Support\TripSummary;
use App\Support\Accounts\GeneralAccounts;
use App\Support\Money;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;

/**
 * First screen of a trip: totals, each participant's balance, who pays whom, and the read-only link.
 * Nothing here is stored: it is computed from expenses and payments on every load.
 */
class TripSettlement extends Page
{
    use InteractsWithRecord;

    protected static string $resource = TripResource::class;

    protected string $view = 'trips.settlement';

    protected static ?string $navigationLabel = 'Liquidación';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedScale;

    /** Day of the "Estado de cuenta por fecha" card. Whatever arrives here is read by AccountAsOf::date(). */
    #[Url(as: 'corte')]
    public mixed $asOf = null;

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);
        $this->asOf = AccountAsOf::date($this->asOf, $this->trip())->toDateString();
    }

    public function getTitle(): string
    {
        return $this->trip()->name;
    }

    public function getBreadcrumb(): ?string
    {
        return 'Liquidación';
    }

    public function getSubheading(): ?string
    {
        return TripResource::dates($this->trip());
    }

    private function trip(): Trip
    {
        return $this->getRecord();
    }

    protected function getViewData(): array
    {
        return [
            'summary' => TripSummary::for($this->trip()),
            'accountAsOf' => AccountAsOf::for($this->trip(), $this->asOf),
            'crossing' => app(GeneralAccounts::class)->openCrossing(TripEvents::KEY, $this->trip()->id),
        ];
    }

    /** Button next to each suggested transfer; opens with payer, receiver and amount already filled in. */
    public function registerPaymentAction(): Action
    {
        return Action::make('registerPayment')
            ->label('Registrar pago')
            ->icon(Heroicon::OutlinedCheck)
            ->size('sm')
            ->color('gray')
            ->modalHeading('Registrar pago')
            ->modalSubmitActionLabel('Guardar')
            ->modalWidth('lg')
            ->fillForm(fn (array $arguments): array => [
                'from_participant_id' => $arguments['from'] ?? null,
                'to_participant_id' => $arguments['to'] ?? null,
                'amount' => isset($arguments['cents']) ? Money::fromCents((int) $arguments['cents']) : null,
                'paid_on' => today()->toDateString(),
            ])
            ->schema(fn (): array => PaymentsRelationManager::fields($this->trip()))
            ->action(function (array $data): void {
                // The selects only offer this trip's participants, and Filament validates against them.
                // If the line was adjusted by hand, Payment itself uses the agreement up.
                Payment::create(['trip_id' => $this->trip()->id] + $data);
                Notification::make()->title('Pago registrado')->success()->send();
            });
    }

    /**
     * Changes who pays whom, or how much, in one line of the settlement. The line stays as written
     * ("Ajustado") and the automatic ones are recalculated around it.
     */
    public function adjustTransferAction(): Action
    {
        return Action::make('adjustTransfer')
            ->label(fn (array $arguments): string => isset($arguments['transfer']) ? 'Editar' : 'Ajustar')
            ->icon(Heroicon::OutlinedPencil)
            ->size('sm')
            ->color('gray')
            ->modalHeading('Ajustar quién le paga a quién')
            ->modalDescription('Cambia quién paga, quién recibe o el valor. Esta línea queda fija y las demás se recalculan solas con lo que falte.')
            ->modalSubmitActionLabel('Guardar')
            ->modalWidth('lg')
            ->fillForm(function (array $arguments): array {
                $transfer = $this->plannedTransfer($arguments);

                return [
                    'from_participant_id' => $transfer?->from_participant_id ?? $arguments['from'] ?? null,
                    'to_participant_id' => $transfer?->to_participant_id ?? $arguments['to'] ?? null,
                    'amount' => $transfer?->amount ?? (isset($arguments['cents']) ? Money::fromCents((int) $arguments['cents']) : null),
                ];
            })
            ->schema(fn (): array => PaymentsRelationManager::transferFields($this->trip()))
            ->action(function (array $data, array $arguments): void {
                ($this->plannedTransfer($arguments) ?? new PlannedTransfer(['trip_id' => $this->trip()->id]))->fill($data)->save();
                Notification::make()->title('Ajuste guardado')->success()->send();
            });
    }

    /** Drops a manual adjustment: that line goes back to being calculated. */
    public function resetTransferAction(): Action
    {
        return Action::make('resetTransfer')
            ->label('Volver a automático')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->size('sm')
            ->color('gray')
            ->action(fn (array $arguments) => $this->plannedTransfer($arguments)?->delete());
    }

    protected function getHeaderActions(): array
    {
        return [$this->splitPaymentAction(), $this->contributeAction(), $this->openFundAction()];
    }

    private function money(int $cents): string
    {
        return Money::format($cents, $this->trip()->base_currency);
    }

    /**
     * "Abono": one person hands over a sum and it is split among several. The split is proposed from
     * the settlement (whoever that person owes, in order) and every part can be changed before saving.
     * Saves one payment per receiver.
     */
    public function splitPaymentAction(): Action
    {
        $trip = $this->trip();
        $names = $trip->participants()->pluck('name', 'id')->all();
        $total = fn (Get $get): ?int => is_numeric($get('amount')) ? Money::toCents($get('amount')) : null;
        $propose = function (Get $get, Set $set) use ($trip, $names, $total): void {
            $from = (int) $get('from_participant_id');
            $set('split', SplitEditor::state($names, $from && $total($get) ? Split::amongCreditors($total($get), $from, $trip->settlement()) : []));
        };

        return Action::make('splitPayment')
            ->label('Registrar abono')
            ->icon(Heroicon::OutlinedBanknotes)
            ->visible(fn (): bool => count($names) >= 2)
            ->modalHeading('Registrar un abono')
            ->modalDescription('Alguien entrega una suma y se reparte entre varios. La app propone el reparto según la liquidación; cambia lo que necesites.')
            ->modalSubmitActionLabel('Guardar')
            ->modalWidth('2xl')
            ->fillForm(['paid_on' => today()->toDateString(), 'split' => SplitEditor::state($names, [])])
            ->schema([
                Select::make('from_participant_id')->label('Quién entrega la plata')->options($names)->required()
                    ->live()->afterStateUpdated($propose),
                MoneyInput::make('amount', $trip->base_currency)->label("Cuánto entrega ({$trip->base_currency})")->required()->minValue(0.01)
                    ->live(onBlur: true)->afterStateUpdated($propose)
                    ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $total): void {
                        $given = array_sum(Split::parse($get('split')));
                        if ($given !== $total($get)) {
                            $fail('El reparto suma '.$this->money($given).' y se entregan '.$this->money((int) $total($get)).'.');
                        }
                    }),
                Section::make('Para quién es')
                    ->compact()
                    ->schema(SplitEditor::make(
                        'split',
                        $names,
                        $total,
                        fn (int $value): string => $this->money($value),
                        // The rest goes in equal parts to the rows left empty, never back to who pays.
                        fn (Get $get): array => array_fill_keys(array_keys(array_diff_key($names, [(int) $get('from_participant_id') => true])), 1),
                        fn (Get $get, int $id): bool => (int) $get('from_participant_id') === $id,
                    )),
                DatePicker::make('paid_on')->label('Fecha')->required(),
                Textarea::make('notes')->label('Notas')->rows(2)->maxLength(2000),
            ])
            ->action(function (array $data) use ($trip, $names): void {
                $from = (int) $data['from_participant_id'];
                $parts = array_intersect_key(Split::parse($data['split'] ?? []), array_diff_key($names, [$from => true]));

                DB::transaction(function () use ($parts, $trip, $from, $data): void {
                    foreach ($parts as $to => $cents) {
                        Payment::create([
                            'trip_id' => $trip->id, 'from_participant_id' => $from, 'to_participant_id' => $to,
                            'amount' => Money::fromCents($cents), 'paid_on' => $data['paid_on'], 'notes' => $data['notes'] ?? null,
                        ]);
                    }
                });

                Notification::make()->title(count($parts) === 1 ? 'Pago registrado' : count($parts).' pagos registrados')->success()->send();
            });
    }

    /**
     * The whole "who pays whom" as a table: one block per person who owes, one box per person who is
     * owed. Saving fixes every box that has a value; what the table leaves open is still calculated.
     */
    public function editTableAction(): Action
    {
        return Action::make('editTable')
            ->label('Editar tabla')
            ->icon(Heroicon::OutlinedTableCells)
            ->size('sm')
            ->color('gray')
            ->modalHeading('Quién le paga a quién')
            ->modalDescription('Escribe cuánto le paga cada uno a cada quien. Solo quedan fijas las casillas que cambies; las demás las sigue calculando la app.')
            ->modalSubmitActionLabel('Guardar')
            ->modalWidth('3xl')
            ->fillForm(fn (): array => ['grid' => $this->grid()['values']])
            ->schema(function (): array {
                $grid = $this->grid();

                return [
                    ...($grid['outside'] ? [Text::make('Ya acordado fuera de esta tabla (se mantiene y está descontado de los valores): '.implode(' · ', $grid['outside']).'.')] : []),
                    ...($grid['linked'] ? [Text::make('Entre quien paga y las personas por las que paga (se calcula solo): '.implode(' · ', $grid['linked']).'.')] : []),
                    ...collect($grid['debtors'])->map(fn (array $debtor, int $from) => Section::make($debtor['name'].' debe '.$this->money($debtor['cents']))
                        ->compact()
                        ->columns(['default' => 2, 'sm' => 3])
                        ->schema([
                            ...collect($grid['creditors'])->map(fn (array $creditor, int $to) => TextInput::make("grid.{$from}.{$to}")
                                ->label('A '.$creditor['name'])->numeric()->minValue(0)->step(0.01)->live(onBlur: true))->values()->all(),
                            Text::make(fn (Get $get): string => SplitEditor::status($debtor['cents'], Split::parse($get("grid.{$from}")), fn (int $v): string => $this->money($v)))
                                ->columnSpanFull(),
                        ]))->values()->all(),
                    Section::make('Lo que recibe cada uno')
                        ->compact()
                        ->schema(collect($grid['creditors'])->map(fn (array $creditor, int $to) => Text::make(fn (Get $get): string => $creditor['name'].' · '.SplitEditor::status(
                            $creditor['cents'],
                            [array_sum(array_map(fn (array $row): int => Split::parse($row)[$to] ?? 0, (array) $get('grid')))],
                            fn (int $v): string => $this->money($v),
                            'Recibe',
                        )))->values()->all()),
                ];
            })
            ->action(function (array $data): void {
                $grid = $this->grid();
                $trip = $this->trip();

                // Only the boxes that were changed are fixed. One left as the app proposed stays
                // automatic, so it keeps following new expenses instead of going stale.
                DB::transaction(function () use ($data, $grid, $trip): void {
                    foreach ($grid['debtors'] as $from => $debtor) {
                        $typed = Split::parse($data['grid'][$from] ?? []);
                        $opened = Split::parse($grid['values'][$from]);

                        foreach (array_keys($grid['creditors']) as $to) {
                            if (($typed[$to] ?? 0) === ($opened[$to] ?? 0)) {
                                continue;
                            }

                            $trip->plannedTransfers()->where('from_participant_id', $from)->where('to_participant_id', $to)->delete();

                            if (($typed[$to] ?? 0) > 0) {
                                $trip->plannedTransfers()->create(['from_participant_id' => $from, 'to_participant_id' => $to, 'amount' => Money::fromCents($typed[$to])]);
                            }
                        }
                    }
                });

                Notification::make()->title('Tabla guardada')->success()->send();
            });
    }

    public function resetAllTransfersAction(): Action
    {
        return Action::make('resetAllTransfers')
            ->label('Todo automático')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->size('sm')
            ->color('gray')
            ->visible(fn (): bool => $this->trip()->plannedTransfers()->exists())
            ->requiresConfirmation()
            ->modalHeading('Volver todo a automático')
            ->modalDescription('Se quitan todos los ajustes hechos a mano y la app vuelve a calcular quién le paga a quién.')
            ->modalSubmitActionLabel('Quitar ajustes')
            ->action(fn () => $this->trip()->plannedTransfers()->delete());
    }

    /**
     * Who owes, who is owed, and the current lines between them (fixed and automatic).
     *
     * An agreement between two people who are not "debtor → creditor" (Dani pays Caro, who also owes)
     * has no box in the table. It is kept, and the amounts of the table already count it: Caro then
     * has that much more to pass on, and Dani that much less.
     *
     * @return array{debtors: array<int, array{name: string, cents: int}>, creditors: array<int, array{name: string, cents: int}>, values: array<int, array<int, float|null>>, outside: list<string>, linked: list<string>}
     */
    private function grid(): array
    {
        $settlement = $this->trip()->settlement();
        $names = $this->trip()->participants()->pluck('name', 'id')->all();
        // Somebody with a link has no box: whoever pays for them answers for both.
        $balance = $settlement->groupedBalance();
        $head = fn (int $id): int => $settlement->links[$id] ?? $id;
        $isDebtor = fn (int $id): bool => ($balance[$id] ?? 0) < 0;
        $isCreditor = fn (int $id): bool => ($balance[$id] ?? 0) > 0;

        $open = $balance;
        $outside = [];
        foreach ($settlement->fixed as $line) {
            if (! ($isDebtor($line['from']) && $isCreditor($line['to']))) {
                $open[$head($line['from'])] += $line['cents'];
                $open[$head($line['to'])] -= $line['cents'];
                $outside[] = $names[$line['from']].' → '.$names[$line['to']].' '.$this->money($line['cents']);
            }
        }

        $debtors = $creditors = [];
        foreach ($names as $id => $name) {
            if ($isDebtor($id)) {
                $debtors[$id] = ['name' => $name, 'cents' => max(0, -$open[$id])];
            } elseif ($isCreditor($id)) {
                $creditors[$id] = ['name' => $name, 'cents' => max(0, $open[$id])];
            }
        }

        $cents = array_map(fn (): array => array_fill_keys(array_keys($creditors), 0), $debtors);
        foreach ([...$settlement->fixed, ...$settlement->transfers] as $line) {
            if (isset($debtors[$line['from']], $creditors[$line['to']])) {
                $cents[$line['from']][$line['to']] += $line['cents'];
            }
        }

        $linked = [];
        foreach ($settlement->transfers as $line) {
            if ($head($line['from']) === $head($line['to'])) {
                $linked[] = $names[$line['from']].' → '.$names[$line['to']].' '.$this->money($line['cents']);
            }
        }

        return [
            'debtors' => $debtors,
            'creditors' => $creditors,
            'values' => array_map(fn (array $row): array => array_map(fn (int $c): ?float => $c > 0 ? SplitEditor::input($c) : null, $row), $cents),
            'outside' => $outside,
            'linked' => $linked,
        ];
    }

    public function openFundAction(): Action
    {
        return Action::make('openFund')
            ->label('Crear fondo común')
            ->icon(Heroicon::OutlinedArchiveBox)
            ->color('gray')
            ->visible(fn (): bool => ! $this->trip()->fund() && $this->trip()->people()->exists())
            ->requiresConfirmation()
            ->modalHeading('Crear el fondo común')
            ->modalDescription(fn (): string => "Una bolsa del {$this->trip()->kind->noun()}: cada uno aporta, los gastos pueden salir del fondo y al final la app dice cuánto devolverle a cada uno o cuánto le falta poner.")
            ->modalSubmitActionLabel('Crear')
            ->action(fn () => $this->trip()->openFund());
    }

    /** Money put into the common fund, by one or several people at once: one payment to the fund each. */
    public function contributeAction(): Action
    {
        $trip = $this->trip();
        $people = $trip->people()->get();
        $names = $people->pluck('name', 'id')->all();
        $weights = $people->mapWithKeys(fn (Participant $p): array => [$p->id => Money::scale($p->weight, 2)])->all();
        $total = fn (Get $get): ?int => is_numeric($get('total')) && Money::toCents($get('total')) > 0 ? Money::toCents($get('total')) : null;

        return Action::make('contribute')
            ->label('Aportar al fondo')
            ->icon(Heroicon::OutlinedArchiveBoxArrowDown)
            ->color('gray')
            ->visible(fn (): bool => (bool) $trip->fund())
            ->modalHeading('Aportes al fondo común')
            ->modalDescription('Escribe el total a recoger y la app lo reparte según las personas de cada uno, o escribe directamente lo que puso cada quien.')
            ->modalSubmitActionLabel('Guardar')
            ->modalWidth('2xl')
            ->fillForm(['paid_on' => today()->toDateString(), 'split' => SplitEditor::state($names, [])])
            ->schema([
                MoneyInput::make('total', $trip->base_currency)->label("Total a recoger ({$trip->base_currency})")->helperText('Opcional.')
                    ->minValue(0)->live(onBlur: true)
                    ->afterStateUpdated(fn (Get $get, Set $set) => $set('split', SplitEditor::state($names, $total($get) ? Split::spreadRest($total($get), [], $weights) : [])))
                    ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $total): void {
                        $given = array_sum(Split::parse($get('split')));
                        if ($total($get) !== null && $given !== $total($get)) {
                            $fail('Los aportes suman '.$this->money($given).' y el total es '.$this->money($total($get)).'.');
                        }
                    }),
                Section::make('Cuánto pone cada uno')
                    ->compact()
                    ->schema(SplitEditor::make('split', $names, $total, fn (int $value): string => $this->money($value), $weights)),
                DatePicker::make('paid_on')->label('Fecha')->required(),
                Textarea::make('notes')->label('Notas')->rows(2)->maxLength(2000),
            ])
            ->action(function (array $data, Action $action) use ($trip, $names): void {
                $parts = array_intersect_key(Split::parse($data['split'] ?? []), $names);

                if ($parts === []) {
                    Notification::make()->title('No escribiste ningún aporte')->warning()->send();
                    $action->halt();
                }

                DB::transaction(function () use ($parts, $trip, $data): void {
                    foreach ($parts as $from => $cents) {
                        Payment::create([
                            'trip_id' => $trip->id, 'from_participant_id' => $from, 'to_participant_id' => $trip->openFund()->id,
                            'amount' => Money::fromCents($cents), 'paid_on' => $data['paid_on'], 'notes' => $data['notes'] ?? 'Aporte al fondo',
                        ]);
                    }
                });

                Notification::make()->title('Aportes registrados')->success()->send();
            });
    }

    /** The manual transfer an action was called for; only among this trip's own. */
    private function plannedTransfer(array $arguments): ?PlannedTransfer
    {
        return isset($arguments['transfer']) ? $this->trip()->plannedTransfers()->find((int) $arguments['transfer']) : null;
    }

    public function shareAction(): Action
    {
        return Action::make('share')
            ->label(fn (): string => $this->trip()->share_token ? 'Cambiar el enlace' : 'Activar enlace')
            ->icon(Heroicon::OutlinedLink)
            ->color('gray')
            ->requiresConfirmation()
            // Nothing to warn about when there is no link yet: switch it on with one click.
            ->modalHidden(fn (): bool => ! $this->trip()->share_token)
            ->modalHeading('Cambiar el enlace')
            ->modalDescription('El enlace actual deja de funcionar y se crea uno nuevo. Tendrás que volver a enviarlo.')
            ->modalSubmitActionLabel('Cambiar')
            ->action(fn () => $this->trip()->newShareToken());
    }

    public function stopSharingAction(): Action
    {
        return Action::make('stopSharing')
            ->label('Apagar enlace')
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading('Apagar el enlace')
            ->modalDescription(fn (): string => "Quien tenga el enlace ya no podrá ver el {$this->trip()->kind->noun()}.")
            ->modalSubmitActionLabel('Apagar')
            ->visible(fn (): bool => (bool) $this->trip()->share_token)
            ->action(fn () => $this->trip()->disableShare());
    }
}
