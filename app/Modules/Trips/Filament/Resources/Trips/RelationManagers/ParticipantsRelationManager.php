<?php

namespace App\Modules\Trips\Filament\Resources\Trips\RelationManagers;

use App\Filament\Support\PersonSelect;
use App\Models\Person;
use App\Modules\Trips\Models\Participant;
use App\Support\Money;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ParticipantsRelationManager extends RelationManager
{
    protected static string $relationship = 'participants';

    protected static ?string $title = 'Participantes';

    protected static ?string $modelLabel = 'participante';

    protected static ?string $pluralModelLabel = 'participantes';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            PersonSelect::make(taken: fn (?Participant $record): array => $this->getOwnerRecord()->people()->whereNotNull('person_id')
                ->when($record, fn ($query) => $query->whereKeyNot($record->id))->pluck('person_id')->all())
                ->required()
                // From before there was a list: proposed by name, saved only if the form is.
                ->afterStateHydrated(fn (Select $component, ?Participant $record, mixed $state) => $state || ! $record ?: $component->state(Person::byName($record->name))),
            TextInput::make('weight')
                ->label('Personas')
                ->helperText('Por cuántas personas paga. Ejemplos: 1 · 2 (pareja) · 2,25 (pareja y un niño que cuenta 25 %).')
                ->numeric()->default(1)->required()->minValue(0.01)->maxValue(999)->step(0.01),
            Select::make('paid_by_id')
                ->label('Quién paga por esta persona')
                ->placeholder('Ella misma')
                // No chains: whoever has somebody paying for them cannot pay for others, and the other way round.
                ->options(fn (?Participant $record): array => $this->getOwnerRecord()->people()->whereNull('paid_by_id')
                    ->when($record, fn ($query) => $query->whereKeyNot($record->id))->pluck('name', 'id')->all())
                ->disabled(fn (?Participant $record): bool => (bool) $record?->paysFor()->exists())
                ->helperText(fn (?Participant $record): string => $record?->paysFor()->exists()
                    ? 'Ya paga por '.$record->paysFor()->pluck('name')->join(', ', ' y ').'.'
                    : 'Quien elijas arregla con los demás por las dos. A esta persona le sigue tocando lo suyo, y se lo debe a quien pagó por ella.'),
            Toggle::make('is_me')->label('Soy yo')
                ->helperText('En la liquidación tus pagos pendientes se muestran de primeros.'),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->reorderable('sort_order')
            ->defaultSort('sort_order')
            ->paginated(false)
            ->columns([
                TextColumn::make('name')->label('Nombre')->weight('medium')
                    ->description(fn (Participant $record): ?string => $record->is_fund ? "Bolsa del {$this->getOwnerRecord()->kind->noun()}: recibe aportes y paga gastos" : null),
                TextColumn::make('paidBy.name')->label('Quién paga por ella')->placeholder('—'),
                TextColumn::make('weight')->label('Personas')
                    ->formatStateUsing(fn (Participant $record, $state): string => $record->is_fund ? '—' : Money::formatWeight(Money::scale($state, 2))),
                IconColumn::make('is_me')->label('Soy yo')->boolean()->falseIcon(null),
                TextColumn::make('access_token')->label('Enlace personal')->badge()
                    ->state(fn (Participant $record): ?string => $record->is_fund ? null : ($record->access_token ? 'Activo' : 'Apagado'))
                    ->color(fn (?string $state): string => $state === 'Activo' ? 'success' : 'gray')
                    ->placeholder('—'),
            ])
            ->headerActions([
                Action::make('openLinks')
                    ->label('Crear enlaces')->icon(Heroicon::OutlinedLink)->color('gray')
                    ->tooltip('Un enlace personal para cada participante que aún no tenga')
                    ->visible(fn (): bool => $this->getOwnerRecord()->people()->whereNull('access_token')->exists())
                    ->action(fn () => $this->getOwnerRecord()->people()->whereNull('access_token')->get()->each->newAccessToken()),
                CreateAction::make()->label('Agregar participante')->modalWidth('md'),
            ])
            ->recordActions([
                // The fund has no link: nobody speaks for it.
                ActionGroup::make([
                    Action::make('link')
                        ->label(fn (Participant $record): string => $record->access_token ? 'Ver enlace' : 'Crear enlace')
                        ->icon(Heroicon::OutlinedLink)
                        ->modalHeading(fn (Participant $record): string => "Enlace de {$record->name}")
                        ->modalDescription(fn (): string => "Quien lo abra ve la cuenta de esta persona y el resumen del {$this->getOwnerRecord()->kind->noun()}, y puede registrar gastos y avisar pagos a su nombre. Nada entra a las cuentas hasta que lo apruebes.")
                        ->modalWidth('lg')
                        ->fillForm(fn (Participant $record): array => ['url' => $record->openAccess()])
                        ->schema([TextInput::make('url')->label('Enlace')->readOnly()->copyable(copyMessage: 'Copiado')])
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel('Cerrar'),
                    Action::make('rotateLink')
                        ->label('Cambiar enlace')->icon(Heroicon::OutlinedArrowPath)
                        ->visible(fn (Participant $record): bool => (bool) $record->access_token)
                        ->requiresConfirmation()
                        ->modalHeading('Cambiar el enlace')
                        ->modalDescription('El enlace actual deja de funcionar y se crea uno nuevo. Tendrás que volver a enviarlo.')
                        ->modalSubmitActionLabel('Cambiar')
                        ->action(fn (Participant $record) => $record->newAccessToken()),
                    Action::make('stopLink')
                        ->label('Apagar enlace')->icon(Heroicon::OutlinedNoSymbol)->color('danger')
                        ->visible(fn (Participant $record): bool => (bool) $record->access_token)
                        ->requiresConfirmation()
                        ->modalHeading('Apagar el enlace')
                        ->modalDescription('Esta persona ya no podrá ver su cuenta ni enviar gastos. Lo que ya envió sigue por aprobar.')
                        ->modalSubmitActionLabel('Apagar')
                        ->action(fn (Participant $record) => $record->disableAccess()),
                ])->label('Enlace')->icon(Heroicon::OutlinedLink)->button()->color('gray')->size('sm')
                    ->hidden(fn (Participant $record): bool => $record->is_fund),
                // The fund has no people and cannot be "me": nothing to edit.
                EditAction::make()->iconButton()->modalWidth('md')->hidden(fn (Participant $record): bool => $record->is_fund),
                DeleteAction::make()->iconButton()
                    // The database would refuse anyway (RESTRICT): do not offer it.
                    ->hidden(fn (Participant $record): bool => $record->hasMovements()),
            ])
            ->emptyStateHeading('Sin participantes')
            ->emptyStateDescription(fn (): string => "Agrega a quienes van al {$this->getOwnerRecord()->kind->noun()} antes de registrar gastos.");
    }
}
