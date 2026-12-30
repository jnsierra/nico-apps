<?php

namespace App\Modules\Dining\Filament\Resources\Bills;

use App\Filament\Support\MoneyInput;
use App\Filament\Support\PersonSelect;
use App\Models\PaymentProposal;
use App\Models\Person;
use App\Modules\Dining\Enums\BillKind;
use App\Modules\Dining\Filament\Resources\Bills\Pages\BillSplitPage;
use App\Modules\Dining\Filament\Resources\Bills\Pages\CreateBill;
use App\Modules\Dining\Filament\Resources\Bills\Pages\EditBill;
use App\Modules\Dining\Filament\Resources\Bills\Pages\ListBills;
use App\Modules\Dining\Filament\Resources\Bills\RelationManagers\ItemsRelationManager;
use App\Modules\Dining\Models\Bill;
use App\Modules\Dining\Models\Diner;
use App\Modules\Dining\Support\DiningEvents;
use App\Support\Money;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class BillResource extends Resource
{
    protected static ?string $model = Bill::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static ?string $slug = 'cuentas';

    protected static ?string $navigationLabel = 'Restaurante';

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'cuenta';

    protected static ?string $pluralModelLabel = 'cuentas';

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Top;

    /** Payments sent from people's links, waiting for approval. */
    public static function getNavigationBadge(): ?string
    {
        return ($count = PaymentProposal::of(DiningEvents::KEY)->pending()->count()) ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Por aprobar';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Cuenta')
                    ->columns(['sm' => 2])
                    ->schema([
                        TextInput::make('name')->label('Restaurante u ocasión')->required()->maxLength(120),
                        DatePicker::make('eaten_on')->label('Fecha')->default(fn () => today())->required(),
                        Select::make('kind')->label('Tipo de cuenta')
                            ->options(BillKind::class)->default(BillKind::Even->value)->required()->selectablePlaceholder(false)->live()
                            ->helperText(fn (Get $get): string => self::itemized($get('kind'))
                                ? 'Registras la factura ítem por ítem y de quién es cada uno. Lo común (impuestos, servicio, propina) se divide en partes iguales entre los que pagan.'
                                : 'Todos pagan lo mismo, por cupos. Quien paga otra cosa puede llevar un valor fijo, y el resto se divide entre los demás.')
                            ->columnSpanFull(),
                        MoneyInput::make('amount')->label(fn (Get $get): string => self::itemized($get('kind')) ? 'Valor de la factura (sin propina)' : 'Valor de la cuenta')
                            ->required()->minValue(0.01),
                        MoneyInput::make('tip')->label('Propina')->minValue(0)->default(0)
                            ->helperText('Se suma a la cuenta y se reparte igual. Si la cuenta ya la trae, deja 0.')
                            ->suffixAction(
                                Action::make('tipTenPercent')->label('10 %')->icon(Heroicon::OutlinedCalculator)
                                    ->tooltip('Poner el 10 % de la cuenta')
                                    ->action(function (Get $get, Set $set): void {
                                        if (is_numeric($get('amount'))) {
                                            $set('tip', (float) Money::fromCents(intdiv(Money::toCents($get('amount')) + 5, 10)));
                                        }
                                    }),
                            ),
                        Textarea::make('notes')->label('Notas')->rows(2)->maxLength(2000)->columnSpanFull(),
                    ]),
                Section::make('Comensales')
                    ->description(fn (Get $get): string => self::itemized($get('kind'))
                        ? 'Marca quién paga. Lo de quien no paga lo cubren todos los demás, o quien elijas después en el reparto. Los ítems se registran al guardar.'
                        : 'Marca quién paga y cómo: por cupos (1 = lo suyo, 2 = paga por dos, 0,5 = medio cupo) o un valor fijo. Lo de quien no paga lo cubren todos los demás, o quien elijas después en el reparto.')
                    ->schema([
                        Repeater::make('diners')
                            ->hiddenLabel()
                            ->relationship()
                            ->orderColumn('sort_order')
                            ->columns(['default' => 2, 'sm' => 4])
                            ->schema(self::dinerFields(fn (Get $get): bool => self::itemized($get('../../kind'))))
                            // A field that is not shown sends nothing: dinerData() says what that means.
                            ->mutateRelationshipDataBeforeCreateUsing(fn (array $data): array => self::dinerData($data))
                            ->mutateRelationshipDataBeforeSaveUsing(fn (array $data): array => self::dinerData($data))
                            ->itemLabel(fn (array $state): ?string => filled($state['person_id'] ?? null) ? Person::find($state['person_id'])?->name : null)
                            ->addActionLabel('Agregar comensal')
                            ->defaultItems(2)
                            ->minItems(1),
                    ]),
            ]);
    }

    private static function itemized(mixed $kind): bool
    {
        return ($kind instanceof BillKind ? $kind : BillKind::tryFrom((string) $kind)) === BillKind::Itemized;
    }

    /**
     * The fields of one diner: in the list of the bill's form and in "Editar" on the split page.
     * How they pay is one of two fields, by seats or a fixed amount; an itemized bill has neither.
     *
     * @param  Closure(Get): bool  $itemized  whether the bill being edited is itemized
     * @param  Closure|null  $taken  the people already at the table, when it is one diner alone and not the whole list
     * @return list<Component>
     */
    public static function dinerFields(Closure $itemized, ?Closure $taken = null): array
    {
        $mode = fn (Get $get): string => $get('share_mode') === 'fixed' ? 'fixed' : 'seats';

        return [
            ($taken ? PersonSelect::make(taken: $taken) : PersonSelect::make()->disableOptionsWhenSelectedInSiblingRepeaterItems()->distinct())
                ->columnSpan(2)
                // From before there was a list: proposed by name when there is somebody, and the bill can
                // still be saved when there is not.
                ->required(fn (mixed $record): bool => ! $record instanceof Diner || (bool) $record->person_id)
                ->helperText(fn (mixed $record): ?string => $record instanceof Diner && ! $record->person_id ? "Estaba escrito como «{$record->name}»." : null)
                ->afterStateHydrated(fn (Select $component, mixed $record, mixed $state) => $state || ! $record instanceof Diner ?: $component->state(Person::byName($record->name))),
            Toggle::make('pays')->label('Paga')->default(true)->inline(false),
            Select::make('share_mode')->label('Cómo paga')
                ->options(['seats' => 'Por cupos', 'fixed' => 'Valor fijo'])
                ->default('seats')->selectablePlaceholder(false)->live()->dehydrated(false)
                // Not a column: it is "fixed" when the diner has a fixed amount.
                ->afterStateHydrated(fn (Select $component, Get $get) => $component->state(filled($get('fixed_amount')) ? 'fixed' : 'seats'))
                ->hidden($itemized),
            TextInput::make('seats')->label('Cupos')->numeric()->minValue(0)->maxValue(99)->step(0.01)->default(1)
                ->helperText('Vacío = 1.')
                ->visible(fn (Get $get): bool => ! $itemized($get) && $mode($get) === 'seats')
                ->columnSpan(['default' => 2, 'sm' => 1]),
            MoneyInput::make('fixed_amount')->label('Valor que pone')->minValue(0)->required()
                ->helperText('Exactamente eso, propina incluida.')
                ->visible(fn (Get $get): bool => ! $itemized($get) && $mode($get) === 'fixed')
                ->columnSpan(['default' => 2, 'sm' => 1]),
        ];
    }

    /** What a diner's form means once saved: by seats there is no fixed amount, and the other way round. */
    public static function dinerData(array $data): array
    {
        $data['fixed_amount'] = is_numeric($data['fixed_amount'] ?? null) ? $data['fixed_amount'] : null;
        $data['seats'] = $data['fixed_amount'] === null && is_numeric($data['seats'] ?? null) ? $data['seats'] : 1;
        unset($data['share_mode']);

        return $data;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('eaten_on', 'desc')
            ->columns([
                TextColumn::make('name')->label('Cuenta')->weight('medium')->searchable()
                    ->description(fn (Bill $record): string => $record->eaten_on->translatedFormat('j M Y').' · '.$record->kind->getLabel()),
                TextColumn::make('diners_count')->label('Comensales')->counts('diners'),
                TextColumn::make('total')->label('Total')->alignEnd()
                    ->state(fn (Bill $record): string => Money::format($record->totalCents())),
            ])
            ->recordUrl(fn (Bill $record): string => self::getUrl('split', ['record' => $record]))
            ->emptyStateHeading('Todavía no hay cuentas')
            ->emptyStateDescription('Crea una con el valor y los comensales; el reparto se calcula solo.');
    }

    public static function getRelations(): array
    {
        return [ItemsRelationManager::class];
    }

    /** The two tabs of a bill: who pays how much, and the place where it is typed in. */
    public static function getRecordSubNavigation(Page $page): array
    {
        return $page->generateNavigationItems([
            BillSplitPage::class,
            EditBill::class,
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBills::route('/'),
            'create' => CreateBill::route('/nueva'),
            'split' => BillSplitPage::route('/{record}'),
            'edit' => EditBill::route('/{record}/datos'),
        ];
    }
}
