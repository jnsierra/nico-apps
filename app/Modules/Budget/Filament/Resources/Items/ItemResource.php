<?php

namespace App\Modules\Budget\Filament\Resources\Items;

use App\Filament\Support\MoneyInput;
use App\Modules\Budget\Enums\ItemKind;
use App\Modules\Budget\Filament\Resources\Items\Pages\ManageItems;
use App\Modules\Budget\Filament\Support\OwnerField;
use App\Modules\Budget\Models\Category;
use App\Modules\Budget\Models\Item;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

/** The monthly budget, line by line. One budget for every month. */
class ItemResource extends Resource
{
    protected static ?string $model = Item::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static string|UnitEnum|null $navigationGroup = 'Presupuesto';

    protected static ?int $navigationSort = 4;

    protected static ?string $slug = 'presupuesto/items';

    protected static ?string $navigationLabel = 'Presupuesto mensual';

    protected static ?string $modelLabel = 'ítem';

    protected static ?string $pluralModelLabel = 'presupuesto mensual';

    protected static ?string $recordTitleAttribute = 'description';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(['sm' => 2])->components([
            TextInput::make('description')->label('Descripción')->required()->maxLength(255)->columnSpanFull(),
            TextInput::make('units')->label('Unidades al mes')->numeric()->required()->minValue(0.01)->maxValue(99999)->step(0.01)->default(1)->live(onBlur: true),
            MoneyInput::make('unit_amount')->label('Valor de cada una')->required()->minValue(0)->live(onBlur: true),
            Text::make(fn (Get $get): string => is_numeric($get('units')) && is_numeric($get('unit_amount'))
                ? 'Total al mes: '.Money::format(Item::total($get('units'), $get('unit_amount')))
                : 'Total al mes: unidades × valor.')->columnSpanFull(),
            Select::make('category_id')->label('Categoría')
                ->relationship('category', 'name', fn ($query) => $query->orderBy('sort_order')->orderBy('name'))
                ->createOptionForm([TextInput::make('name')->label('Nombre')->required()->maxLength(80)->unique('budget_categories', 'name')])
                ->required(),
            Select::make('kind')->label('Tipo')->options(ItemKind::class)->default(ItemKind::Fixed->value)->required()->selectablePlaceholder(false)
                ->helperText('Provisión: plata que se aparta cada mes para algo que se paga de vez en cuando.'),
            OwnerField::select(),
            Toggle::make('is_active')->label('Activo')->helperText('Apagado, deja de contar en el presupuesto sin borrarse.')->default(true)->inline(false),
            Textarea::make('notes')->label('Notas')->rows(2)->maxLength(2000)->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('sort_order')
            ->reorderable('sort_order')
            ->modifyQueryUsing(fn ($query) => $query->with(['category', 'person']))
            ->columns([
                TextColumn::make('description')->label('Ítem')->weight('medium')->wrap()->searchable()
                    ->description(fn (Item $record): string => $record->category->name),
                TextColumn::make('units')->label('Unidades × valor')
                    ->state(fn (Item $record): string => Money::formatWeight(Money::scale($record->units, 2)).' × '.Money::format(Money::toCents($record->unit_amount))),
                TextColumn::make('person.name')->label('De quién')->state(fn (Item $record): string => OwnerField::name($record->person)),
                TextColumn::make('kind')->label('Tipo')->badge()->color('gray'),
                TextColumn::make('amount')->label('Total al mes')->sortable()->alignEnd()
                    ->formatStateUsing(fn (Item $record): string => Money::format(Money::toCents($record->amount)))
                    ->summarize(Sum::make()->label('Total')
                        ->query(fn ($query) => $query->where('is_active', true))
                        ->formatStateUsing(fn (mixed $state): string => Money::format(Money::toCents((string) $state)))),
                ToggleColumn::make('is_active')->label('Activo'),
            ])
            ->filters([
                SelectFilter::make('category_id')->label('Categoría')->options(fn (): array => Category::orderBy('name')->pluck('name', 'id')->all()),
                OwnerField::filter(),
                SelectFilter::make('kind')->label('Tipo')->options(ItemKind::class),
            ])
            ->recordActions([
                EditAction::make()->iconButton(),
                DeleteAction::make()->iconButton()
                    ->modalDescription('Los gastos que apuntaban a este ítem se conservan, sin ítem.'),
            ])
            ->paginated(false)
            ->emptyStateHeading('El presupuesto está vacío')
            ->emptyStateDescription('Agrega cada gasto que esperas en un mes, o pega tu hoja de Excel con «Importar».');
    }

    public static function getPages(): array
    {
        return ['index' => ManageItems::route('/')];
    }
}
