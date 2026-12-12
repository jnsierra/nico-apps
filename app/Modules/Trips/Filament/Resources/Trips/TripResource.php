<?php

namespace App\Modules\Trips\Filament\Resources\Trips;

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
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class TripResource extends Resource
{
    protected static ?string $model = Trip::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMapPin;

    protected static ?string $slug = 'viajes';

    protected static ?string $navigationLabel = 'Viajes';

    protected static ?int $navigationSort = 1;

    protected static ?string $modelLabel = 'viaje';

    protected static ?string $pluralModelLabel = 'viajes';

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

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make('Viaje')
                    ->columns(['sm' => 2])
                    ->schema([
                        TextInput::make('name')->label('Nombre')->required()->maxLength(120)->columnSpanFull(),
                        DatePicker::make('start_date')->label('Desde'),
                        DatePicker::make('end_date')->label('Hasta')->afterOrEqual('start_date'),
                        Select::make('base_currency')
                            ->label('Moneda del viaje')
                            ->helperText('En esta moneda se calculan los saldos. No se puede cambiar cuando ya hay gastos.')
                            ->options(Trip::CURRENCIES)
                            ->default('COP')
                            ->required()
                            ->selectablePlaceholder(false)
                            ->disabled(fn (?Trip $record): bool => (bool) $record?->expenses()->exists()),
                        Textarea::make('notes')->label('Notas')->rows(3)->maxLength(5000)->columnSpanFull(),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('start_date', 'desc')
            ->columns([
                TextColumn::make('name')->label('Viaje')->weight('medium')->searchable()
                    ->description(fn (Trip $record): ?string => self::dates($record)),
                TextColumn::make('people_count')->label('Participantes')->counts('people'),
                TextColumn::make('expenses_sum_base_amount')->label('Total')->sum('expenses', 'base_amount')
                    ->formatStateUsing(fn (Trip $record, $state): string => Money::format(Money::toCents($state), $record->base_currency)),
            ])
            ->recordUrl(fn (Trip $record): string => self::getUrl('settlement', ['record' => $record]))
            ->emptyStateHeading('Todavía no hay viajes')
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
