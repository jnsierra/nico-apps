<?php

namespace App\Modules\Budget\Filament\Resources\Categories;

use App\Modules\Budget\Filament\Resources\Categories\Pages\ManageCategories;
use App\Modules\Budget\Models\Category;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

class CategoryResource extends Resource
{
    protected static ?string $model = Category::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static string|UnitEnum|null $navigationGroup = 'Presupuesto';

    protected static ?int $navigationSort = 4;

    protected static ?string $slug = 'presupuesto/categorias';

    protected static ?string $navigationLabel = 'Categorías';

    protected static ?string $modelLabel = 'categoría';

    protected static ?string $pluralModelLabel = 'categorías';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            TextInput::make('name')->label('Nombre')->required()->maxLength(80)->unique(ignoreRecord: true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->reorderable('sort_order')
            ->columns([
                TextColumn::make('name')->label('Categoría')->weight('medium')->searchable(),
                TextColumn::make('items_count')->label('Ítems del presupuesto')->counts('items'),
                TextColumn::make('expenses_count')->label('Gastos')->counts('expenses'),
            ])
            ->recordActions([
                EditAction::make()->iconButton(),
                // The database refuses to delete a category in use; the button only shows when it would work.
                DeleteAction::make()->iconButton()
                    ->visible(fn (Category $record): bool => ! $record->items_count && ! $record->expenses_count),
            ])
            ->paginated(false)
            ->emptyStateHeading('Sin categorías')
            ->emptyStateDescription('Hogar, Alimentación, Transporte… Se crean también al importar.');
    }

    public static function getPages(): array
    {
        return ['index' => ManageCategories::route('/')];
    }
}
