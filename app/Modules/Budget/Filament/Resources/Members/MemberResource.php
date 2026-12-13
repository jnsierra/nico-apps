<?php

namespace App\Modules\Budget\Filament\Resources\Members;

use App\Modules\Budget\Filament\Resources\Members\Pages\ManageMembers;
use App\Modules\Budget\Models\Member;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Table;
use UnitEnum;

/** The family: the names to tick on an expense ("who was there"). */
class MemberResource extends Resource
{
    protected static ?string $model = Member::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|UnitEnum|null $navigationGroup = 'Presupuesto';

    protected static ?int $navigationSort = 7;

    protected static ?string $slug = 'presupuesto/familiares';

    protected static ?string $navigationLabel = 'Familiares';

    protected static ?string $modelLabel = 'familiar';

    protected static ?string $pluralModelLabel = 'familiares';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            TextInput::make('name')->label('Nombre')->required()->maxLength(80)->unique(ignoreRecord: true),
            Toggle::make('is_active')->label('Activo')->helperText('Apagado, ya no sale para marcar en un gasto nuevo.')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->reorderable('sort_order')
            ->columns([
                TextColumn::make('name')->label('Familiar')->weight('medium'),
                TextColumn::make('expenses_count')->label('Gastos en que está')->counts('expenses'),
                ToggleColumn::make('is_active')->label('Activo'),
            ])
            ->recordActions([
                EditAction::make()->iconButton(),
                // The database refuses to delete somebody ticked on an expense; switch them off instead.
                DeleteAction::make()->iconButton()->visible(fn (Member $record): bool => ! $record->expenses_count),
            ])
            ->paginated(false)
            ->emptyStateHeading('Sin familiares')
            ->emptyStateDescription('Agrega a quienes generan gastos: hijos, mamá, suegra… En cada gasto marcas quiénes estaban y el resumen del mes dice cuánto fue por cada uno.');
    }

    public static function getPages(): array
    {
        return ['index' => ManageMembers::route('/')];
    }
}
