<?php

namespace App\Modules\Budget\Filament\Resources\Expenses;

use App\Filament\Support\MoneyInput;
use App\Modules\Budget\Enums\ItemKind;
use App\Modules\Budget\Filament\Resources\Expenses\Pages\ManageExpenses;
use App\Modules\Budget\Filament\Support\OwnerField;
use App\Modules\Budget\Models\Category;
use App\Modules\Budget\Models\Expense;
use App\Modules\Budget\Models\Item;
use App\Modules\Budget\Support\Period;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use UnitEnum;

class ExpenseResource extends Resource
{
    protected static ?string $model = Expense::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static string|UnitEnum|null $navigationGroup = 'Presupuesto';

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'presupuesto/gastos';

    protected static ?string $navigationLabel = 'Gastos';

    protected static ?string $modelLabel = 'gasto';

    protected static ?string $pluralModelLabel = 'gastos';

    protected static ?string $recordTitleAttribute = 'description';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(['sm' => 2])->components(self::fields());
    }

    /**
     * The expense form, also used by the month page. Choosing a budget line fills in what the line
     * already says (category, kind, owner), so a recurring payment is a line, a date and an amount.
     *
     * @return list<Component>
     */
    public static function fields(): array
    {
        return [
            Select::make('budget_item_id')->label('Ítem del presupuesto')
                ->helperText('Opcional. Marca ese ítem como pagado en el mes y llena categoría, tipo y dueño.')
                ->options(fn (): array => Item::where('is_active', true)->orderBy('description')->pluck('description', 'id')->all())
                ->searchable()
                ->live()
                ->afterStateUpdated(function (mixed $state, Get $get, Set $set): void {
                    if ($item = Item::find($state)) {
                        $set('category_id', $item->category_id);
                        $set('kind', $item->kind->value);
                        $set('person_id', (int) $item->person_id);
                        if (blank($get('description'))) {
                            $set('description', $item->description);
                        }
                    }
                })
                ->columnSpanFull(),
            TextInput::make('description')->label('Descripción')->required()->maxLength(255)->columnSpanFull(),
            MoneyInput::make('amount')->label('Monto')->required()->minValue(0.01),
            DatePicker::make('spent_on')->label('Fecha')->default(fn () => today())->required(),
            Select::make('period')->label('Mes al que se carga')
                ->helperText('No siempre es el de la fecha: el mes arranca con la quincena.')
                ->options(fn (): array => Period::options())
                ->default(fn (): string => Period::default())
                ->required()->selectablePlaceholder(false),
            Select::make('category_id')->label('Categoría')
                ->options(fn (): array => Category::orderBy('sort_order')->orderBy('name')->pluck('name', 'id')->all())
                ->required(),
            Select::make('kind')->label('Tipo')->options(ItemKind::class)->default(ItemKind::Variable->value)->required()->selectablePlaceholder(false),
            OwnerField::select(),
            Textarea::make('notes')->label('Notas')->rows(2)->maxLength(2000)->columnSpanFull(),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort(fn ($query) => $query->orderByDesc('spent_on')->orderByDesc('id'))
            ->modifyQueryUsing(fn ($query) => $query->with(['category', 'person', 'item']))
            ->columns([
                TextColumn::make('spent_on')->label('Fecha')->date('j M Y')->sortable(),
                TextColumn::make('description')->label('Gasto')->weight('medium')->wrap()->searchable()
                    ->description(fn (Expense $record): string => $record->category->name.($record->item ? ' · '.$record->item->description : '')),
                TextColumn::make('person.name')->label('De quién')->state(fn (Expense $record): string => OwnerField::name($record->person)),
                TextColumn::make('kind')->label('Tipo')->badge()->color('gray'),
                TextColumn::make('amount')->label('Monto')->sortable()->alignEnd()
                    ->formatStateUsing(fn (Expense $record): string => Money::format(Money::toCents($record->amount)))
                    ->summarize(Sum::make()->label('Total')->formatStateUsing(fn (mixed $state): string => Money::format(Money::toCents((string) $state)))),
            ])
            ->filters([
                SelectFilter::make('period')->label('Mes')->options(fn (): array => Period::options())->default(fn (): string => Period::default()),
                SelectFilter::make('category_id')->label('Categoría')->options(fn (): array => Category::orderBy('name')->pluck('name', 'id')->all()),
                OwnerField::filter(),
                SelectFilter::make('kind')->label('Tipo')->options(ItemKind::class),
            ])
            ->recordActions([
                EditAction::make()->iconButton(),
                DeleteAction::make()->iconButton(),
            ])
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(50)
            ->emptyStateHeading('Sin gastos en este mes')
            ->emptyStateDescription('Agrega el primero, o pega los que ya tienes en Excel con «Importar».');
    }

    public static function getPages(): array
    {
        return ['index' => ManageExpenses::route('/')];
    }
}
