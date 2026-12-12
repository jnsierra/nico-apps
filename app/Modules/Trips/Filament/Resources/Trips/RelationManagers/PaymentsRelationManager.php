<?php

namespace App\Modules\Trips\Filament\Resources\Trips\RelationManagers;

use App\Modules\Trips\Models\Payment;
use App\Modules\Trips\Models\Trip;
use App\Support\Money;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Money that changed hands between participants to settle up (not expenses of the trip). */
class PaymentsRelationManager extends RelationManager
{
    protected static string $relationship = 'payments';

    protected static ?string $title = 'Pagos entre participantes';

    protected static ?string $modelLabel = 'pago';

    protected static ?string $pluralModelLabel = 'pagos';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->columns(['sm' => 2])->components(self::fields($this->getOwnerRecord()));
    }

    /** Shared with the "Registrar pago" button of the settlement page. */
    public static function fields(Trip $trip): array
    {
        return [
            ...self::transferFields($trip),
            DatePicker::make('paid_on')->label('Fecha')->default(fn () => today())->required(),
            Textarea::make('notes')->label('Notas')->rows(2)->maxLength(2000)->columnSpanFull(),
        ];
    }

    /** Who pays, who receives and how much: also the form of a transfer adjusted by hand. */
    public static function transferFields(Trip $trip): array
    {
        $participants = $trip->participants()->pluck('name', 'id');

        return [
            Select::make('from_participant_id')->label('Quién paga')->options($participants)->required()
                ->different('to_participant_id')
                ->validationMessages(['different' => 'Quien paga y quien recibe no pueden ser la misma persona.']),
            Select::make('to_participant_id')->label('Quién recibe')->options($participants)->required(),
            TextInput::make('amount')->label("Valor ({$trip->base_currency})")->numeric()->required()->minValue(0.01)->step(0.01),
        ];
    }

    public function table(Table $table): Table
    {
        $trip = $this->getOwnerRecord();

        return $table
            ->defaultSort('paid_on', 'desc')
            ->modifyQueryUsing(fn ($query) => $query->with(['from', 'to']))
            ->columns([
                TextColumn::make('from.name')->label('Pagó')->weight('medium'),
                TextColumn::make('to.name')->label('Recibió'),
                TextColumn::make('paid_on')->label('Fecha')->date('j M Y')->sortable(),
                TextColumn::make('amount')->label('Valor')->alignEnd()
                    ->formatStateUsing(fn (Payment $record): string => Money::format(Money::toCents($record->amount), $trip->base_currency)),
                TextColumn::make('notes')->label('Notas')->wrap()->placeholder('—'),
            ])
            ->headerActions([
                CreateAction::make()->label('Registrar pago')
                    ->disabled(fn (): bool => $trip->participants()->count() < 2),
            ])
            ->recordActions([
                EditAction::make()->iconButton(),
                DeleteAction::make()->iconButton(),
            ])
            ->emptyStateHeading('Sin pagos')
            ->emptyStateDescription('Cuando alguien le devuelva plata a otro, regístralo aquí o desde la liquidación.');
    }
}
