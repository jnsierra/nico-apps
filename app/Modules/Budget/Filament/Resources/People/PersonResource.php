<?php

namespace App\Modules\Budget\Filament\Resources\People;

use App\Filament\Support\MoneyInput;
use App\Modules\Budget\Filament\Resources\People\Pages\ManagePeople;
use App\Modules\Budget\Models\Person;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/** Whose budget it is, and what each one earns a month. */
class PersonResource extends Resource
{
    protected static ?string $model = Person::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|UnitEnum|null $navigationGroup = 'Presupuesto';

    protected static ?int $navigationSort = 5;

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
            MoneyInput::make('monthly_income')->label('Ingreso mensual')->required()->minValue(0)->default(0),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->reorderable('sort_order')
            ->columns([
                TextColumn::make('name')->label('Persona')->weight('medium'),
                TextColumn::make('monthly_income')->label('Ingreso mensual')->alignEnd()
                    ->formatStateUsing(fn (Person $record): string => Money::format(Money::toCents($record->monthly_income)))
                    ->summarize(Sum::make()->label('Total')->formatStateUsing(fn (mixed $state): string => Money::format(Money::toCents((string) $state)))),
                TextColumn::make('items_count')->label('Ítems propios')->counts('items'),
                TextColumn::make('expenses_count')->label('Gastos propios')->counts('expenses'),
            ])
            ->recordActions([
                EditAction::make()->iconButton(),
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
