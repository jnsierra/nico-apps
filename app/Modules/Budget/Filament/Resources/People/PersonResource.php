<?php

namespace App\Modules\Budget\Filament\Resources\People;

use App\Filament\Support\MoneyInput;
use App\Modules\Budget\Filament\Resources\People\Pages\ManagePeople;
use App\Modules\Budget\Models\Income;
use App\Modules\Budget\Models\Person;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/** Whose budget it is, and what each one receives a month: one or several incomes, each in its currency. */
class PersonResource extends Resource
{
    protected static ?string $model = Person::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|UnitEnum|null $navigationGroup = 'Presupuesto';

    protected static ?int $navigationSort = 6;

    protected static ?string $slug = 'presupuesto/personas';

    protected static ?string $navigationLabel = 'Personas e ingresos';

    protected static ?string $modelLabel = 'persona';

    protected static ?string $pluralModelLabel = 'personas e ingresos';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            TextInput::make('name')->label('Nombre')->required()->maxLength(80)->unique(ignoreRecord: true)
                ->notIn(['Ambos', 'Todos', 'Compartido'])
                ->validationMessages(['not_in' => 'Ese nombre ya significa «de todos».']),
            Repeater::make('incomes')
                ->label('Ingresos de cada mes')
                ->relationship()
                ->orderColumn('sort_order')
                ->columns(['default' => 1, 'sm' => 2])
                ->schema([
                    TextInput::make('description')->label('De dónde viene')->placeholder('Salario, contrato, arriendo…')
                        ->required()->maxLength(120)->columnSpanFull(),
                    MoneyInput::make('amount', fn (Get $get): string => $get('currency') ?: Income::BASE_CURRENCY)
                        ->label('Valor')->required()->minValue(0.01)->live(onBlur: true),
                    Select::make('currency')->label('Moneda')->options(Income::CURRENCIES)
                        ->default(Income::BASE_CURRENCY)->required()->selectablePlaceholder(false)->live()
                        // An income in pesos carries a rate of 1: it must not become the rate of another currency.
                        ->afterStateUpdated(fn (Set $set) => $set('exchange_rate', null)),
                    // A money field, not a plain number: here "4.000" is four thousand, and a numeric input would read 4.
                    MoneyInput::make('exchange_rate')
                        ->label(fn (Get $get): string => "Tasa: pesos por 1 {$get('currency')}")
                        ->helperText(fn (Get $get): string => self::inPesos($get('amount'), $get('exchange_rate'))
                            ?? 'La tasa a la que cambias. Vale para todos los meses: al cambiarla, cambia el ingreso de todos.')
                        ->minValue(0.01)->live(onBlur: true)
                        ->visible(fn (Get $get): bool => self::foreign($get('currency')))
                        ->required(fn (Get $get): bool => self::foreign($get('currency')))
                        ->columnSpanFull(),
                ])
                ->itemLabel(fn (array $state): ?string => $state['description'] ?? null)
                ->addActionLabel('Agregar ingreso')
                ->defaultItems(1),
        ]);
    }

    private static function foreign(mixed $currency): bool
    {
        return filled($currency) && $currency !== Income::BASE_CURRENCY;
    }

    /** "Son $ 8.000.000 al mes." once both the amount and the rate are in; null before that. */
    private static function inPesos(mixed $amount, mixed $rate): ?string
    {
        if (! is_numeric($amount) || ! is_numeric($rate) || $rate <= 0) {
            return null;
        }

        return 'Son '.Money::format(Money::convert(Money::toCents($amount), (string) $rate)).' al mes.';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('incomes'))
            ->defaultSort('sort_order')
            ->reorderable('sort_order')
            ->columns([
                TextColumn::make('name')->label('Persona')->weight('medium'),
                TextColumn::make('incomes_sum_base_amount')->sum('incomes', 'base_amount')->label('Ingreso mensual')->alignEnd()
                    ->formatStateUsing(fn (Person $record): string => Money::format($record->incomeCents()))
                    ->default(0)
                    // Where it comes from, when one figure does not say it: several sources, or another currency.
                    ->description(fn (Person $record): ?string => $record->incomes->count() > 1 || $record->incomes->first()?->isForeign()
                        ? $record->incomes->map(fn (Income $income): string => $income->description.($income->isForeign() ? ' '.$income->conversionLabel() : ' '.Money::format($income->baseCents())))->implode(' · ')
                        : null)
                    ->summarize(Sum::make()->label('Total')->formatStateUsing(fn (mixed $state): string => Money::format(Money::toCents((string) $state)))),
                TextColumn::make('access_token')->label('Enlace personal')->badge()
                    ->state(fn (Person $record): string => $record->access_token ? 'Activo' : 'Apagado')
                    ->color(fn (string $state): string => $state === 'Activo' ? 'success' : 'gray'),
                TextColumn::make('items_count')->label('Ítems propios')->counts('items'),
                TextColumn::make('expenses_count')->label('Gastos propios')->counts('expenses'),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('link')
                        ->label(fn (Person $record): string => $record->access_token ? 'Ver enlace' : 'Crear enlace')
                        ->icon(Heroicon::OutlinedLink)
                        ->modalHeading(fn (Person $record): string => "Enlace de {$record->name}")
                        ->modalDescription('Quien lo abra ve el resumen de cada mes (ingresos, presupuesto, gastos y balances) sin iniciar sesión, y puede registrar gastos a nombre de esta persona. Ningún gasto entra al mes hasta que lo apruebes en «Por aprobar».')
                        ->modalWidth('lg')
                        ->fillForm(fn (Person $record): array => ['url' => $record->openAccess()])
                        ->schema([TextInput::make('url')->label('Enlace')->readOnly()->copyable(copyMessage: 'Copiado')])
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel('Cerrar'),
                    Action::make('rotateLink')
                        ->label('Cambiar enlace')->icon(Heroicon::OutlinedArrowPath)
                        ->visible(fn (Person $record): bool => (bool) $record->access_token)
                        ->requiresConfirmation()
                        ->modalHeading('Cambiar el enlace')
                        ->modalDescription('El enlace actual deja de funcionar y se crea uno nuevo. Tendrás que volver a enviarlo.')
                        ->modalSubmitActionLabel('Cambiar')
                        ->action(fn (Person $record) => $record->newAccessToken()),
                    Action::make('stopLink')
                        ->label('Apagar enlace')->icon(Heroicon::OutlinedNoSymbol)->color('danger')
                        ->visible(fn (Person $record): bool => (bool) $record->access_token)
                        ->requiresConfirmation()
                        ->modalHeading('Apagar el enlace')
                        ->modalDescription('Esta persona ya no podrá ver el presupuesto ni enviar gastos. Lo que ya envió sigue por aprobar.')
                        ->modalSubmitActionLabel('Apagar')
                        ->action(fn (Person $record) => $record->disableAccess()),
                ])->label('Enlace')->icon(Heroicon::OutlinedLink)->button()->color('gray')->size('sm'),
                EditAction::make()->iconButton()->modalWidth('2xl'),
                // The database refuses to delete a person with items or expenses; the button only shows when it would work.
                DeleteAction::make()->iconButton()
                    ->visible(fn (Person $record): bool => ! $record->items_count && ! $record->expenses_count),
            ])
            ->paginated(false)
            ->emptyStateHeading('Sin personas')
            ->emptyStateDescription('Agrega a quienes comparten el presupuesto, con su ingreso. Lo que no es de nadie en particular se divide entre todos por partes iguales.');
    }

    public static function getPages(): array
    {
        return ['index' => ManagePeople::route('/')];
    }
}
