<?php

namespace App\Modules\Trips\Filament\Resources\Trips\RelationManagers;

use App\Filament\Support\MoneyInput;
use App\Modules\Trips\Enums\PaymentMethod;
use App\Modules\Trips\Enums\SplitMode;
use App\Modules\Trips\Filament\Support\PayersField;
use App\Modules\Trips\Filament\Support\SplitEditor;
use App\Modules\Trips\Models\Expense;
use App\Modules\Trips\Models\Participant;
use App\Modules\Trips\Models\Trip;
use App\Modules\Trips\Support\Split;
use App\Support\Money;
use Closure;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;

class ExpensesRelationManager extends RelationManager
{
    protected static string $relationship = 'expenses';

    protected static ?string $title = 'Gastos';

    protected static ?string $modelLabel = 'gasto';

    protected static ?string $pluralModelLabel = 'gastos';

    /** Fields of the form that are not columns of trip_expenses. */
    private const SPLIT_FIELDS = ['split_mode', 'split'];

    private const MODES = [
        'all' => 'Entre todos, según las personas de cada uno',
        'weights' => 'Por personas, eligiendo quiénes y cuántas',
        'amounts' => 'Por valores: cada uno pone un monto',
        'percent' => 'Por porcentajes',
    ];

    public function isReadOnly(): bool
    {
        return false;
    }

    private function trip(): Trip
    {
        return $this->getOwnerRecord();
    }

    public function form(Schema $schema): Schema
    {
        $trip = $this->trip();
        $participants = $trip->participants()->get();
        // The fund can pay an expense, but it never has a share of one.
        $people = $participants->where('is_fund', false)->pluck('name', 'id')->all();
        $weights = $participants->where('is_fund', false)->mapWithKeys(fn (Participant $p): array => [$p->id => Money::scale($p->weight, 2)])->all();

        return $schema->columns(['sm' => 2])->components([
            TextInput::make('description')->label('Descripción')->required()->maxLength(200)->columnSpanFull(),
            DatePicker::make('spent_on')->label('Fecha')->default(fn () => today())->required(),
            Select::make('category')->label('Categoría')->options(fn (): array => $trip->categoryOptions())->required(),
            MoneyInput::make('amount', fn (Get $get): string => $get('currency') ?: $trip->base_currency)->label('Valor')->required()->minValue(0.01)->live(onBlur: true),
            Select::make('currency')->label('Moneda')
                ->options(array_combine(array_keys(Trip::CURRENCIES), array_keys(Trip::CURRENCIES)))
                ->default($trip->base_currency)->required()->selectablePlaceholder(false)->live(),
            TextInput::make('exchange_rate')
                ->label(fn (Get $get): string => "Tasa: 1 {$get('currency')} en {$trip->base_currency}")
                ->helperText('La tasa a la que de verdad se pagó (extracto de la tarjeta o casa de cambio).')
                ->numeric()->minValue(0.000001)->step(0.000001)
                ->visible(fn (Get $get): bool => $get('currency') !== $trip->base_currency)
                ->required(fn (Get $get): bool => $get('currency') !== $trip->base_currency)
                ->columnSpanFull(),
            ...PayersField::make(
                'paid_by_id',
                'Pagado por',
                $participants->pluck('name', 'id')->all(),
                fn (Get $get): string => $get('currency') ?: $trip->base_currency,
                $participants->firstWhere('is_me', true)?->id,
            ),
            Select::make('payment_method')->label('Método de pago')->options(PaymentMethod::class),
            Textarea::make('notes')->label('Lugar / notas')->rows(2)->maxLength(2000)->columnSpanFull(),
            Select::make('split_mode')->label('Cómo se reparte')
                ->options(self::MODES)->default('all')->required()->selectablePlaceholder(false)->live()
                ->afterStateUpdated(fn (?string $state, Set $set) => $set('split', SplitEditor::state($people, $state === 'weights' ? $weights : [])))
                ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $trip): void {
                    if ($message = self::splitError((string) $value, $get, $trip)) {
                        $fail($message);
                    }
                })
                ->columnSpanFull(),
            Section::make(fn (Get $get): string => match ($get('split_mode')) {
                'amounts' => 'Cuánto pone cada uno',
                'percent' => 'Porcentaje de cada uno',
                default => 'Personas por las que paga cada uno',
            })
                ->description(fn (Get $get): string => $get('split_mode') === 'weights'
                    ? '0 o vacío = no participa en este gasto.'
                    : 'Escribe los que sepas y usa «Repartir el resto» para los demás. Vacío = no participa.')
                ->compact()
                ->visible(fn (Get $get): bool => $get('split_mode') !== 'all')
                ->columnSpanFull()
                ->schema(SplitEditor::make(
                    'split',
                    $people,
                    fn (Get $get): ?int => self::splitTotal($get),
                    fn (int $value, Get $get): string => match ($get('split_mode')) {
                        'amounts' => Money::format($value, $get('currency') ?: $trip->base_currency),
                        'percent' => Money::formatWeight($value).' %',
                        default => Money::formatWeight($value),
                    },
                    $weights,
                )),
        ]);
    }

    public function table(Table $table): Table
    {
        $trip = $this->trip();

        return $table
            ->recordTitleAttribute('description')
            ->defaultSort('spent_on', 'desc')
            ->modifyQueryUsing(fn ($query) => $query->with(['paidBy', 'payers.participant', 'shares.participant']))
            ->columns([
                TextColumn::make('description')->label('Gasto')->weight('medium')->wrap()->searchable()
                    ->description(fn (Expense $record): string => $trip->kind->categoryLabel($record->category)),
                TextColumn::make('spent_on')->label('Fecha')->date('j M Y')->sortable(),
                TextColumn::make('paidBy.name')->label('Pagó')->wrap()
                    ->state(fn (Expense $record): string => $record->payersLabel())
                    ->description(fn (Expense $record): ?string => $record->payment_method?->getLabel()),
                TextColumn::make('amount')->label('Valor')->sortable()->alignEnd()
                    ->formatStateUsing(fn (Expense $record): string => Money::format(Money::toCents($record->amount), $record->currency))
                    ->description(fn (Expense $record): ?string => $record->currency === $trip->base_currency
                        ? null
                        : Money::format(Money::toCents($record->base_amount), $trip->base_currency)),
                TextColumn::make('split')->label('Reparto')->wrap()
                    ->state(fn (Expense $record): string => self::splitSummary($record, $trip)),
            ])
            ->filters([
                SelectFilter::make('category')->label('Categoría')->options(fn (): array => $trip->categoryOptions()),
                SelectFilter::make('paid_by_id')->label('Pagó')->options(fn () => $trip->participants()->pluck('name', 'id'))
                    ->query(fn (Builder $query, array $data): Builder => blank($data['value'] ?? null)
                        ? $query
                        : $query->where(fn (Builder $q) => $q->where('paid_by_id', (int) $data['value'])
                            ->orWhereHas('payers', fn (Builder $p) => $p->where('participant_id', (int) $data['value'])))),
            ])
            ->headerActions([
                CreateAction::make()->label('Agregar gasto')
                    ->disabled(fn (): bool => ! $trip->participants()->exists())
                    ->tooltip(fn (): ?string => $trip->participants()->exists() ? null : 'Primero agrega los participantes')
                    ->using(fn (array $data): Expense => self::save(new Expense(['trip_id' => $trip->id]), $data)),
            ])
            ->recordActions([
                EditAction::make()->iconButton()
                    // These two first: the record has a split_mode of its own ("weights" even when it is split among
                    // everybody), and it must not win over what the form should open on.
                    ->mutateRecordDataUsing(fn (array $data, Expense $record): array => [
                        'split_mode' => $record->shares->isEmpty() ? 'all' : $record->split_mode->value,
                        'split' => SplitEditor::state(
                            $trip->people()->pluck('name', 'id')->all(),
                            Split::parse($record->shares->pluck('weight', 'participant_id')->all()),
                        ),
                    ] + PayersField::state($record->payers->pluck('amount', 'participant_id')->all()) + $data)
                    ->using(fn (Expense $record, array $data): Expense => self::save($record, $data)),
                DeleteAction::make()->iconButton(),
            ])
            ->emptyStateHeading('Sin gastos')
            ->emptyStateDescription('Registra cada gasto con quién lo pagó; la liquidación se calcula sola.');
    }

    /** "Todos" · "Nicolás, Diana" · "Nicolás $ 60.000, Diana $ 40.000" · "Nicolás 60 %, Diana 40 %". */
    private static function splitSummary(Expense $expense, Trip $trip): string
    {
        if ($expense->shares->isEmpty()) {
            return 'Todos';
        }

        return $expense->shares->map(fn ($share): string => $share->participant->name.match ($expense->split_mode) {
            SplitMode::Amounts => ' '.Money::format(Money::toCents($share->weight), $expense->currency),
            SplitMode::Percent => ' '.Money::formatWeight(Money::scale($share->weight, 2)).' %',
            SplitMode::Weights => '',
        })->join(', ');
    }

    private static function save(Expense $expense, array $data): Expense
    {
        $mode = $data['split_mode'] ?? 'all';

        return $expense->saveWithShares(
            Arr::except($data, [...self::SPLIT_FIELDS, ...PayersField::FIELDS]),
            $mode === 'all' ? null : ($data['split'] ?? null),
            SplitMode::tryFrom($mode) ?? SplitMode::Weights,
            PayersField::values($data),
        );
    }

    /** What the rows must add up to, in hundredths: the expense, 100 %, or nothing fixed (people). */
    private static function splitTotal(Get $get): ?int
    {
        return match ($get('split_mode')) {
            'amounts' => is_numeric($get('amount')) ? Money::toCents($get('amount')) : null,
            'percent' => 10000,
            default => null,
        };
    }

    /** Why the split cannot be saved as typed, or null when it adds up. */
    private static function splitError(string $mode, Get $get, Trip $trip): ?string
    {
        if ($mode === 'all') {
            return null;
        }

        $given = array_sum(Split::parse($get('split')));
        $total = self::splitTotal($get);

        return match (true) {
            $given === 0 => 'Indica al menos una persona en el reparto.',
            $total === null || $given === $total => null,
            $mode === 'amounts' => 'El reparto suma '.Money::format($given, $get('currency') ?: $trip->base_currency)
                .' y el gasto es de '.Money::format($total, $get('currency') ?: $trip->base_currency).'.',
            default => 'Los porcentajes suman '.Money::formatWeight($given).' % y deben sumar 100 %.',
        };
    }
}
