<?php

namespace App\Modules\Dining\Filament\Resources\Bills;

use App\Modules\Dining\Filament\Resources\Bills\Pages\BillSplitPage;
use App\Modules\Dining\Filament\Resources\Bills\Pages\CreateBill;
use App\Modules\Dining\Filament\Resources\Bills\Pages\EditBill;
use App\Modules\Dining\Filament\Resources\Bills\Pages\ListBills;
use App\Modules\Dining\Models\Bill;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;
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
                        TextInput::make('amount')->label('Valor de la cuenta')->numeric()->required()->minValue(0.01)->step(0.01),
                        TextInput::make('tip')->label('Propina')->numeric()->minValue(0)->step(0.01)->default(0)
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
                    ->description('Marca quién paga. La cuenta se divide entre los cupos de los que pagan: 1 = lo suyo, 2 = paga por dos, 0,5 = medio cupo. Quien no paga queda invitado por todos.')
                    ->schema([
                        Repeater::make('diners')
                            ->hiddenLabel()
                            ->relationship()
                            ->orderColumn('sort_order')
                            ->columns(['default' => 2, 'sm' => 4])
                            ->schema([
                                TextInput::make('name')->label('Nombre')->required()->maxLength(80)->columnSpan(2),
                                Toggle::make('pays')->label('Paga')->default(true)->inline(false)->live(),
                                TextInput::make('seats')->label('Cupos')->numeric()->minValue(0)->maxValue(99)->step(0.01)->default(1)
                                    ->required(fn (Get $get): bool => (bool) $get('pays'))
                                    ->visible(fn (Get $get): bool => (bool) $get('pays')),
                            ])
                            // A guest keeps no seats: turning "Paga" back on starts again from 1.
                            ->mutateRelationshipDataBeforeCreateUsing(fn (array $data): array => self::dinerData($data))
                            ->mutateRelationshipDataBeforeSaveUsing(fn (array $data): array => self::dinerData($data))
                            ->itemLabel(fn (array $state): ?string => $state['name'] ?? null)
                            ->addActionLabel('Agregar comensal')
                            ->defaultItems(2)
                            ->minItems(1),
                    ]),
            ]);
    }

    private static function dinerData(array $data): array
    {
        if (empty($data['pays']) || ! is_numeric($data['seats'] ?? null)) {
            $data['seats'] = 1;
        }

        return $data;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('eaten_on', 'desc')
            ->columns([
                TextColumn::make('name')->label('Cuenta')->weight('medium')->searchable()
                    ->description(fn (Bill $record): string => $record->eaten_on->translatedFormat('j M Y')),
                TextColumn::make('diners_count')->label('Comensales')->counts('diners'),
                TextColumn::make('total')->label('Total')->alignEnd()
                    ->state(fn (Bill $record): string => Money::format($record->totalCents())),
            ])
            ->recordUrl(fn (Bill $record): string => self::getUrl('split', ['record' => $record]))
            ->emptyStateHeading('Todavía no hay cuentas')
            ->emptyStateDescription('Crea una con el valor y los comensales; el reparto se calcula solo.');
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
