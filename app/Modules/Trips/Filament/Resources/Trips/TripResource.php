<?php

namespace App\Modules\Trips\Filament\Resources\Trips;

use App\Filament\Support\PersonSelect;
use App\Modules\Trips\Enums\TripKind;
use App\Modules\Trips\Filament\Resources\Trips\Pages\CreateTrip;
use App\Modules\Trips\Filament\Resources\Trips\Pages\EditTrip;
use App\Modules\Trips\Filament\Resources\Trips\Pages\ListTrips;
use App\Modules\Trips\Filament\Resources\Trips\Pages\TripSettlement;
use App\Modules\Trips\Filament\Resources\Trips\RelationManagers\ExpensesRelationManager;
use App\Modules\Trips\Filament\Resources\Trips\RelationManagers\ParticipantsRelationManager;
use App\Modules\Trips\Filament\Resources\Trips\RelationManagers\PaymentsRelationManager;
use App\Modules\Trips\Filament\Resources\Trips\RelationManagers\ProposalsRelationManager;
use App\Modules\Trips\Models\Proposal;
use App\Modules\Trips\Models\Trip;
use App\Support\Money;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class TripResource extends Resource
{
    protected static ?string $model = Trip::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMapPin;

    protected static ?string $slug = 'viajes';

    protected static ?string $navigationLabel = 'Viajes y eventos';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'viaje o evento';

    protected static ?string $pluralModelLabel = 'viajes y eventos';

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Top;

    /** What participants sent and is waiting for approval, over all trips. */
    public static function getNavigationBadge(): ?string
    {
        return ($count = Proposal::pending()->count()) ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Por aprobar';
    }

    /** The kind chosen in the form: an enum when it was filled from the record, its value when it was clicked. */
    private static function isEvent(Get $get): bool
    {
        return in_array($get('kind'), [TripKind::Event, TripKind::Event->value], true);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Datos')
                    ->columns(['sm' => 2])
                    ->schema([
                        ToggleButtons::make('kind')->label('Tipo')->options(TripKind::class)->default(TripKind::Trip)
                            ->inline()->required()->live()->columnSpanFull(),
                        TextInput::make('name')->label('Nombre')->required()->maxLength(120)->columnSpanFull(),
                        DatePicker::make('start_date')->label(fn (Get $get): string => self::isEvent($get) ? 'Fecha' : 'Desde'),
                        DatePicker::make('end_date')->label('Hasta')->afterOrEqual('start_date')
                            ->hidden(fn (Get $get): bool => self::isEvent($get)),
                        Select::make('base_currency')
                            ->label('Moneda de las cuentas')
                            ->helperText('En esta moneda se calculan los saldos. No se puede cambiar cuando ya hay gastos.')
                            ->options(Trip::CURRENCIES)
                            ->default('COP')
                            ->required()
                            ->selectablePlaceholder(false)
                            ->disabled(fn (?Trip $record): bool => (bool) $record?->expenses()->exists()),
                        // Only when creating: afterwards, in «Participantes», each with what they pay for.
                        PersonSelect::make('people')->label('Quiénes van')->multiple()->hiddenOn('edit')
                            ->helperText('Elígelos de tu lista de personas. Cada una cuenta por 1; después puedes cambiarlo en «Participantes».')
                            ->columnSpanFull(),
                        Textarea::make('notes')->label('Notas')->rows(3)->maxLength(5000)->columnSpanFull(),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('start_date', 'desc')
            ->columns([
                TextColumn::make('name')->label('Nombre')->weight('medium')->searchable()
                    ->description(fn (Trip $record): ?string => self::dates($record)),
                TextColumn::make('kind')->label('Tipo')->badge()
                    ->color(fn (Trip $record): string => $record->kind === TripKind::Event ? 'info' : 'gray'),
                TextColumn::make('people_count')->label('Participantes')->counts('people'),
                TextColumn::make('expenses_sum_base_amount')->label('Total')->sum('expenses', 'base_amount')
                    ->formatStateUsing(fn (Trip $record, $state): string => Money::format(Money::toCents($state), $record->base_currency)),
            ])
            ->filters([SelectFilter::make('kind')->label('Tipo')->options(TripKind::class)])
            ->recordUrl(fn (Trip $record): string => self::getUrl('settlement', ['record' => $record]))
            ->emptyStateHeading('Todavía no hay viajes ni eventos')
            ->emptyStateDescription('Crea el primero para empezar a registrar gastos.');
    }

    public static function dates(Trip $trip): ?string
    {
        if (! $trip->start_date) {
            return null;
        }

        $from = $trip->start_date->translatedFormat('j M Y');

        return $trip->end_date && ! $trip->end_date->equalTo($trip->start_date)
            ? $from.' – '.$trip->end_date->translatedFormat('j M Y')
            : $from;
    }

    public static function getRelations(): array
    {
        return [
            ExpensesRelationManager::class,
            PaymentsRelationManager::class,
            ParticipantsRelationManager::class,
            // Keep it last: EditTrip::PROPOSALS_TAB is its position.
            ProposalsRelationManager::class,
        ];
    }

    /** The two tabs of a trip: its balances, and the place where everything is typed in. */
    public static function getRecordSubNavigation(Page $page): array
    {
        return $page->generateNavigationItems([
            TripSettlement::class,
            EditTrip::class,
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTrips::route('/'),
            'create' => CreateTrip::route('/nuevo'),
            'settlement' => TripSettlement::route('/{record}'),
            'edit' => EditTrip::route('/{record}/datos'),
        ];
    }
}
