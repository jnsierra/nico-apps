<?php

namespace App\Modules\Crossings\Filament\Resources\People;

use App\Modules\Crossings\Filament\Resources\People\Pages\ManagePeople;
use App\Modules\Crossings\Models\Person;
use App\Modules\Crossings\Support\PersonAccounts;
use App\Support\Money;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use UnitEnum;

/** Everybody who is in some event, with what they owe or are owed across all of them. */
class PersonResource extends Resource
{
    protected static ?string $model = Person::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|UnitEnum|null $navigationGroup = 'Cruce de cuentas';

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'cruces/personas';

    protected static ?string $navigationLabel = 'Personas y saldos';

    protected static ?string $modelLabel = 'persona';

    protected static ?string $pluralModelLabel = 'personas y saldos';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            TextInput::make('name')->label('Nombre')->required()->maxLength(80)->unique(ignoreRecord: true)
                ->helperText('Si hay dos personas con el mismo nombre, distínguelas aquí: «Ana P.», «Ana R.».'),
        ]);
    }

    public static function table(Table $table): Table
    {
        $balances = null;

        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label('Persona')->weight('medium')->searchable(),
                TextColumn::make('members_count')->label('Eventos')->counts('members'),
                TextColumn::make('balance')->label('Saldo general')->badge()
                    ->state(function (Person $record) use (&$balances): array {
                        $balances ??= app(PersonAccounts::class)->balances();
                        $lines = [];
                        foreach (array_filter($balances[$record->id] ?? []) as $currency => $cents) {
                            $lines[] = ($cents < 0 ? 'Debe ' : 'Le deben ').Money::format(abs($cents), $currency);
                        }

                        return $lines ?: ['A paz y salvo'];
                    })
                    ->color(fn (string $state): string => match (true) {
                        str_starts_with($state, 'Debe') => 'danger',
                        str_starts_with($state, 'Le deben') => 'warning',
                        default => 'success',
                    }),
                TextColumn::make('access_token')->label('Enlace general')->badge()
                    ->state(fn (Person $record): string => $record->access_token ? 'Activo' : 'Apagado')
                    ->color(fn (string $state): string => $state === 'Activo' ? 'success' : 'gray'),
            ])
            ->recordActions([
                ActionGroup::make([
                    Action::make('link')
                        ->label(fn (Person $record): string => $record->access_token ? 'Ver enlace' : 'Crear enlace')
                        ->icon(Heroicon::OutlinedLink)
                        ->modalHeading(fn (Person $record): string => "Enlace general de {$record->name}")
                        ->modalDescription('Quien lo abra ve, sin iniciar sesión, el saldo de esta persona en todos sus eventos (también los de restaurante) y a quién le paga en los cruces. No puede cambiar nada.')
                        ->modalWidth('lg')
                        ->fillForm(fn (Person $record): array => ['url' => $record->openAccess()])
                        ->schema([TextInput::make('url')->label('Enlace')->readOnly()->copyable(copyMessage: 'Copiado')])
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel('Cerrar'),
                    Action::make('rotateLink')
                        ->label('Cambiar enlace')->icon(Heroicon::OutlinedArrowPath)
                        ->visible(fn (Person $record): bool => (bool) $record->access_token)
                        ->requiresConfirmation()
                        ->modalHeading('Cambiar el enlace')
                        ->modalDescription('El enlace actual deja de funcionar y se crea uno nuevo. Tendrás que volver a enviarlo.')
                        ->modalSubmitActionLabel('Cambiar')
                        ->action(fn (Person $record) => $record->newAccessToken()),
                    Action::make('stopLink')
                        ->label('Apagar enlace')->icon(Heroicon::OutlinedNoSymbol)->color('danger')
                        ->visible(fn (Person $record): bool => (bool) $record->access_token)
                        ->requiresConfirmation()
                        ->modalHeading('Apagar el enlace')
                        ->modalDescription('Esta persona ya no podrá ver su cuenta general con este enlace. Los enlaces de cada viaje siguen funcionando.')
                        ->modalSubmitActionLabel('Apagar')
                        ->action(fn (Person $record) => $record->disableAccess()),
                ])->label('Enlace')->icon(Heroicon::OutlinedLink)->button()->color('gray')->size('sm'),
                EditAction::make()->iconButton()->modalWidth('lg'),
                // The database refuses to delete somebody with payments; the button only shows when it would work.
                DeleteAction::make()->iconButton()
                    ->visible(fn (Person $record): bool => ! $record->hasPayments())
                    ->modalDescription('Sus participantes quedan sin mapear. Los eventos no cambian.'),
            ])
            ->paginated(false)
            ->emptyStateHeading('Sin personas')
            ->emptyStateDescription('Se crean solas al mapear los participantes de tus eventos en «Participantes por evento».');
    }

    public static function getPages(): array
    {
        return ['index' => ManagePeople::route('/')];
    }
}
