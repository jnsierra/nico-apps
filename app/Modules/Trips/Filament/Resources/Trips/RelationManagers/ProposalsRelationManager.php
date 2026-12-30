<?php

namespace App\Modules\Trips\Filament\Resources\Trips\RelationManagers;

use App\Filament\Support\MoneyInput;
use App\Modules\Trips\Enums\ProposalKind;
use App\Modules\Trips\Filament\Support\PayersField;
use App\Modules\Trips\Models\Proposal;
use App\Modules\Trips\Models\Trip;
use App\Modules\Trips\Support\ParticipantStatement;
use App\Support\Money;
use App\Support\Receipts;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Section;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Expenses and payments participants reported from their links, waiting for the owner. Approving one
 * creates the real expense or payment; until then it is in no account.
 */
class ProposalsRelationManager extends RelationManager
{
    protected static string $relationship = 'proposals';

    protected static ?string $title = 'Por aprobar';

    protected static ?string $modelLabel = 'envío';

    protected static ?string $pluralModelLabel = 'envíos';

    public function isReadOnly(): bool
    {
        return false;
    }

    public static function getBadge(Model $ownerRecord, string $pageClass): ?string
    {
        return ($count = $ownerRecord->proposals()->pending()->count()) ? (string) $count : null;
    }

    public static function getBadgeColor(Model $ownerRecord, string $pageClass): ?string
    {
        return 'warning';
    }

    public function table(Table $table): Table
    {
        /** @var Trip $trip */
        $trip = $this->getOwnerRecord();
        $names = $trip->participants()->pluck('name', 'id')->all();
        $money = fn (Proposal $record): string => Money::format(Money::toCents($record->amount), $trip->base_currency);

        return $table
            ->modifyQueryUsing(fn ($query) => $query->pending()->with(['participant', 'from', 'to']))
            ->defaultSort('id')
            ->paginated(false)
            ->columns([
                TextColumn::make('kind')->label('Tipo')->badge()
                    ->color(fn (Proposal $record): string => $record->kind === ProposalKind::Payment ? 'info' : 'gray'),
                TextColumn::make('description')->label('Qué')->weight('medium')->wrap()
                    ->state(fn (Proposal $record): string => $record->kind === ProposalKind::Payment
                        ? "{$record->from->name} → {$record->to?->name}"
                        : (string) $record->description)
                    ->description(fn (Proposal $record): string => $record->kind === ProposalKind::Payment
                        ? 'Dice que ya pagó'
                        : 'Pagó '.ParticipantStatement::paidBy($record, $names).' · '.ParticipantStatement::among($record->split, $names)),
                TextColumn::make('participant.name')->label('Lo envió')
                    ->description(fn (Proposal $record): ?string => $record->notes),
                TextColumn::make('happened_on')->label('Fecha')->date('j M Y'),
                TextColumn::make('amount')->label('Valor')->alignEnd()->formatStateUsing(fn (Proposal $record): string => $money($record)),
            ])
            ->recordActions([
                Action::make('receipt')->label('Comprobante')->icon(Heroicon::OutlinedPaperClip)->color('gray')
                    ->url(fn (Proposal $record): ?string => Receipts::panelUrl($record->receipt), shouldOpenInNewTab: true)
                    ->visible(fn (Proposal $record): bool => (bool) $record->receipt),
                Action::make('approve')
                    ->label('Aprobar')->icon(Heroicon::OutlinedCheck)->color('success')
                    ->modalHeading(fn (Proposal $record): string => $record->kind === ProposalKind::Payment ? 'Aprobar el pago' : 'Aprobar el gasto')
                    ->modalDescription('Revisa y corrige lo que haga falta. Al aprobar entra a las cuentas.')
                    ->modalSubmitActionLabel('Aprobar')
                    ->modalWidth('lg')
                    ->fillForm(fn (Proposal $record): array => [
                        'description' => $record->description,
                        'happened_on' => $record->happened_on->toDateString(),
                        'category' => $record->category?->value,
                        'from_participant_id' => $record->from_participant_id,
                        'to_participant_id' => $record->to_participant_id,
                        'amount' => $record->amount,
                        // One number per person; who is out of the split shows 0.
                        'split' => $trip->people()->pluck('weight', 'id')
                            ->map(fn ($weight, $id) => (float) ($record->split === null ? $weight : ($record->split[$id] ?? 0)))->all(),
                        'notes' => $record->notes,
                    ] + PayersField::state($record->payers ?? []))
                    ->schema(fn (Proposal $record): array => $record->kind === ProposalKind::Payment
                        ? self::paymentFields($trip, $record)
                        : self::expenseFields($trip))
                    ->action(function (Proposal $record, array $data): void {
                        self::approve($record, $record->kind === ProposalKind::Expense ? ['payers' => PayersField::values($data)] + $data : $data);
                    }),
                Action::make('reject')
                    ->label('Rechazar')->icon(Heroicon::OutlinedXMark)->color('danger')
                    ->modalHeading('Rechazar')
                    ->modalDescription(fn (Proposal $record): string => "No entra a las cuentas. {$record->participant->name} lo verá como no aprobado en su enlace.")
                    ->modalSubmitActionLabel('Rechazar')
                    ->modalWidth('md')
                    ->schema([Textarea::make('review_note')->label('Motivo (opcional, lo ve quien lo envió)')->rows(2)->maxLength(500)])
                    ->action(fn (Proposal $record, array $data) => $record->reject($data['review_note'] ?? null)),
            ])
            ->toolbarActions([
                BulkAction::make('approveSelected')
                    ->label('Aprobar seleccionados')->icon(Heroicon::OutlinedCheck)->color('success')
                    ->requiresConfirmation()
                    ->modalHeading('Aprobar seleccionados')
                    ->modalDescription('Entran a las cuentas tal como llegaron.')
                    ->modalSubmitActionLabel('Aprobar')
                    ->deselectRecordsAfterCompletion()
                    ->action(fn (Collection $records) => $records->each(fn (Proposal $record) => self::approve($record))),
            ])
            ->emptyStateHeading('Nada por aprobar')
            ->emptyStateDescription('Lo que los participantes registren desde su enlace aparece aquí antes de entrar a las cuentas.');
    }

    private static function approve(Proposal $record, array $changes = []): void
    {
        try {
            $record->approve($changes);
        } catch (DomainException $problem) {
            Notification::make()->danger()->title('No se pudo aprobar')->body($problem->getMessage())->send();
        }
    }

    private static function expenseFields(Trip $trip): array
    {
        return [
            TextInput::make('description')->label('Descripción')->required()->maxLength(120),
            MoneyInput::make('amount', $trip->base_currency)->label("Valor ({$trip->base_currency})")->required()->minValue(0.01),
            DatePicker::make('happened_on')->label('Fecha')->required(),
            Select::make('category')->label('Categoría')->options(fn (): array => $trip->categoryOptions())->required(),
            ...PayersField::make('from_participant_id', 'Quién pagó', $trip->participants()->pluck('name', 'id')->all(), fn (): string => $trip->base_currency),
            Section::make('Personas por las que paga cada uno')
                ->description('En este gasto. 0 o vacío = no participa. Para valores o porcentajes, edita el gasto después de aprobarlo.')
                ->compact()->columns(2)
                ->schema($trip->people()->get()->map(fn ($person) => TextInput::make("split.{$person->id}")
                    ->label($person->name)->numeric()->minValue(0)->maxValue(999)->step(0.01))->all()),
            Textarea::make('notes')->label('Notas')->rows(2)->maxLength(2000),
        ];
    }

    private static function paymentFields(Trip $trip, Proposal $record): array
    {
        $owed = collect($trip->settlement()->fixed)->merge($trip->settlement()->transfers)
            ->where('from', $record->from_participant_id)->where('to', $record->to_participant_id)->sum('cents');

        return [
            ...PaymentsRelationManager::transferFields($trip),
            DatePicker::make('happened_on')->label('Fecha')->required()
                ->belowContent($owed > 0
                    ? 'Hoy la liquidación dice que '.$record->from->name.' le debe '.Money::format($owed, $trip->base_currency).' a '.$record->to?->name.'.'
                    : 'Hoy la liquidación no tiene nada pendiente entre los dos: revisa que no lo hayas registrado ya.'),
            Textarea::make('notes')->label('Notas')->rows(2)->maxLength(2000),
        ];
    }
}
