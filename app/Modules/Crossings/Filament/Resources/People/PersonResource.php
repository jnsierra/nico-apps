<?php

namespace App\Modules\Crossings\Filament\Resources\People;

use App\Models\Person;
use App\Modules\Crossings\Filament\Resources\People\Pages\ManagePeople;
use App\Modules\Crossings\Models\Payment;
use App\Modules\Crossings\Support\PersonAccounts;
use App\Support\Accounts\EventSource;
use App\Support\Accounts\EventSources;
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

/** The app's list of people: trips, events and bills pick from it. With what they owe or are owed across all of them. */
class PersonResource extends Resource
{
    protected static ?string $model = Person::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static ?int $navigationSort = 4;

    protected static ?string $slug = 'personas';

    protected static ?string $navigationLabel = 'Personas';

    protected static ?string $modelLabel = 'persona';

    protected static ?string $pluralModelLabel = 'personas';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            TextInput::make('name')->label('Nombre')->required()->maxLength(80)->unique(ignoreRecord: true)
                ->helperText('Si lo cambias, cambia en todos sus eventos. Si hay dos personas con el mismo nombre, distínguelas aquí: «Ana P.», «Ana R.».'),
        ]);
    }

    public static function table(Table $table): Table
    {
        $balances = null;

        return $table
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->label('Persona')->weight('medium')->searchable(),
                TextColumn::make('events')->label('Eventos')->state(fn (Person $record): int => count(self::eventsOf($record))),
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
                // The database refuses to delete somebody who is in an event or has payments; the button only shows when it would work.
                DeleteAction::make()->iconButton()
                    ->visible(fn (Person $record): bool => self::eventsOf($record) === [] && ! Payment::where('from_person_id', $record->id)->orWhere('to_person_id', $record->id)->exists()),
            ])
            ->paginated(false)
            ->emptyStateHeading('Sin personas')
            ->emptyStateDescription('Agrega una sola vez a cada persona con la que compartes gastos. En cada viaje, evento o cuenta la eliges de esta lista.');
    }

    /** @return list<int> */
    private static function eventsOf(Person $person): array
    {
        return array_merge(...array_values(array_map(fn (EventSource $source): array => $source->eventsOf($person->id), app(EventSources::class)->sources())));
    }

    public static function getPages(): array
    {
        return ['index' => ManagePeople::route('/')];
    }
}
