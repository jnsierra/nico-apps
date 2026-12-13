<?php

namespace App\Modules\Dining\Filament\Resources\Bills\RelationManagers;

use App\Filament\Support\MoneyInput;
use App\Modules\Dining\Models\Bill;
use App\Modules\Dining\Models\Item;
use App\Support\Money;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** The invoice of an itemized bill, line by line, and whose each line is. */
class ItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    protected static ?string $title = 'Ítems de la factura';

    protected static ?string $modelLabel = 'ítem';

    protected static ?string $pluralModelLabel = 'ítems';

    /** An even bill has no lines. */
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof Bill && $ownerRecord->isItemized();
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    private function bill(): Bill
    {
        return $this->getOwnerRecord();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->columns(['sm' => 2])->components([
            TextInput::make('description')->label('Ítem')->required()->maxLength(255),
            MoneyInput::make('amount')->label('Valor')->required()->minValue(0.01),
            Toggle::make('is_common')->label('Es común (impuesto, servicio…)')
                ->helperText('Se divide en partes iguales entre los que pagan, sin importar quién consumió qué.')
                ->live()->columnSpanFull(),
            CheckboxList::make('diners')->label('De quién es')
                ->helperText('Uno o varios. Entre varios se divide en partes iguales.')
                ->relationship('diners', 'name', fn ($query) => $query->where('bill_id', $this->bill()->id)->orderBy('sort_order')->orderBy('id'))
                ->columns(['default' => 2, 'sm' => 3])
                ->required()
                ->validationMessages(['required' => 'Marca de quién es, o márcalo como común.'])
                ->hidden(fn (Get $get): bool => (bool) $get('is_common'))
                ->columnSpanFull(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('description')
            ->defaultSort('sort_order')
            ->reorderable('sort_order')
            ->modifyQueryUsing(fn ($query) => $query->with('diners'))
            ->columns([
                TextColumn::make('description')->label('Ítem')->weight('medium')->wrap(),
                TextColumn::make('owners')->label('De quién es')->wrap()
                    ->state(fn (Item $record): string => self::owners($record))
                    ->color(fn (Item $record): ?string => ! $record->is_common && $record->diners->isEmpty() ? 'danger' : null),
                TextColumn::make('amount')->label('Valor')->alignEnd()
                    ->formatStateUsing(fn (Item $record): string => Money::format(Money::toCents($record->amount)))
                    ->summarize(Sum::make()->label('Registrado')->formatStateUsing(fn (mixed $state): string => Money::format(Money::toCents((string) $state)))),
            ])
            ->headerActions([
                CreateAction::make()->label('Agregar ítem')
                    ->disabled(fn (): bool => ! $this->bill()->diners()->exists())
                    ->tooltip(fn (): ?string => $this->bill()->diners()->exists() ? null : 'Primero agrega los comensales')
                    // New lines go to the end, in the order of the invoice.
                    ->mutateDataUsing(fn (array $data): array => $data + ['sort_order' => (int) $this->bill()->items()->max('sort_order') + 1]),
            ])
            ->recordActions([
                EditAction::make()->iconButton(),
                DeleteAction::make()->iconButton(),
            ])
            ->paginated(false)
            ->emptyStateHeading('Sin ítems')
            ->emptyStateDescription('Agrega cada línea de la factura y marca de quién es. Lo que es de todos (impuesto, servicio) va como «común».');
    }

    /** "Ana" · "Ana, Beto" · "Común: entre los que pagan" · "Sin dueño". */
    public static function owners(Item $item): string
    {
        return match (true) {
            $item->is_common => 'Común: entre los que pagan',
            $item->diners->isEmpty() => 'Sin dueño',
            default => $item->diners->sortBy('sort_order')->pluck('name')->join(', '),
        };
    }
}
