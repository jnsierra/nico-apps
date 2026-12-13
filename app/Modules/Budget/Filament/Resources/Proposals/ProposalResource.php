<?php

namespace App\Modules\Budget\Filament\Resources\Proposals;

use App\Modules\Budget\Enums\ProposalStatus;
use App\Modules\Budget\Filament\Resources\Expenses\ExpenseResource;
use App\Modules\Budget\Filament\Resources\Proposals\Pages\ManageProposals;
use App\Modules\Budget\Filament\Support\OwnerField;
use App\Modules\Budget\Models\Member;
use App\Modules\Budget\Models\Proposal;
use App\Modules\Budget\Support\Period;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

/**
 * Expenses sent from a personal link, waiting for the owner. Approving opens the expense form already
 * filled in, so the owner has the last word; only then does it count in the month.
 */
class ProposalResource extends Resource
{
    protected static ?string $model = Proposal::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedInboxArrowDown;

    protected static string|UnitEnum|null $navigationGroup = 'Presupuesto';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'presupuesto/por-aprobar';

    protected static ?string $navigationLabel = 'Por aprobar';

    protected static ?string $modelLabel = 'envío';

    protected static ?string $pluralModelLabel = 'gastos por aprobar';

    public static function getNavigationBadge(): ?string
    {
        return ($count = Proposal::pending()->count()) ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort(fn (Builder $query) => $query->orderByDesc('id'))
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['person', 'category']))
            ->columns([
                TextColumn::make('spent_on')->label('Fecha')->date('j M Y'),
                TextColumn::make('description')->label('Gasto')->weight('medium')->wrap()
                    ->description(fn (Proposal $record): string => implode(' · ', array_filter([
                        $record->category?->name,
                        self::memberNames($record),
                        $record->notes,
                        $record->review_note ? 'Motivo: '.$record->review_note : null,
                    ]))),
                TextColumn::make('person.name')->label('Lo envió'),
                TextColumn::make('status')->label('Estado')->badge(),
                TextColumn::make('amount')->label('Monto')->alignEnd()
                    ->formatStateUsing(fn (Proposal $record): string => Money::format(Money::toCents($record->amount))),
            ])
            ->filters([
                SelectFilter::make('status')->label('Estado')->options(ProposalStatus::class)->default(ProposalStatus::Pending->value),
            ])
            ->recordActions([
                Action::make('approve')->label('Aprobar')->icon(Heroicon::OutlinedCheck)->color('success')->button()->size('sm')
                    ->visible(fn (Proposal $record): bool => $record->isPending())
                    ->modalHeading('Aprobar el gasto')
                    ->modalDescription(fn (Proposal $record): string => "Lo envió {$record->person->name}. Revisa y completa: al guardar entra al mes.")
                    ->modalSubmitActionLabel('Aprobar y guardar')
                    ->modalWidth('2xl')
                    ->fillForm(fn (Proposal $record): array => [
                        'description' => $record->description,
                        'amount' => (float) $record->amount,
                        'spent_on' => $record->spent_on->toDateString(),
                        'period' => array_key_exists($record->period, Period::options()) ? $record->period : Period::default(),
                        'category_id' => $record->category_id,
                        'kind' => 'variable',
                        'person_id' => OwnerField::SHARED,
                        // Somebody deleted since it was sent is simply no longer there.
                        'member_ids' => Member::whereIn('id', (array) $record->member_ids)->pluck('id')->all(),
                        'notes' => $record->notes,
                    ])
                    ->schema(ExpenseResource::fields())
                    ->action(function (Proposal $record, array $data): void {
                        $record->approve($data)
                            ? Notification::make()->title('Gasto aprobado')->body('Ya cuenta en '.Period::label($data['period']).'.')->success()->send()
                            : Notification::make()->title('Ya no estaba por aprobar')->warning()->send();
                    }),
                Action::make('reject')->label('No aprobar')->icon(Heroicon::OutlinedXMark)->color('gray')->button()->size('sm')
                    ->visible(fn (Proposal $record): bool => $record->isPending())
                    ->modalHeading('No aprobar el gasto')
                    ->modalDescription('No entra al mes. Quien lo envió lo ve como «No aprobado», con el motivo si escribes uno.')
                    ->modalSubmitActionLabel('No aprobar')
                    ->modalWidth('md')
                    ->schema([TextInput::make('review_note')->label('Motivo (opcional)')->maxLength(500)])
                    ->action(fn (Proposal $record, array $data) => $record->reject($data['review_note'] ?? null)),
            ])
            ->paginated([25, 50])
            ->emptyStateHeading('Nada por aprobar')
            ->emptyStateDescription('Aquí llegan los gastos que alguien registra desde su enlace personal (se crea en «Personas e ingresos»).');
    }

    private static function memberNames(Proposal $record): ?string
    {
        $names = Member::whereIn('id', (array) $record->member_ids)->ordered()->pluck('name')->implode(', ');

        return $names === '' ? null : 'Estaban: '.$names;
    }

    public static function getPages(): array
    {
        return ['index' => ManageProposals::route('/')];
    }
}
