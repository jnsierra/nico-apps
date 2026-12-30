<?php

namespace App\Modules\Crossings\Filament\Resources\Crossings;

use App\Models\PaymentProposal;
use App\Modules\Crossings\Filament\Resources\Crossings\Pages\ListCrossings;
use App\Modules\Crossings\Filament\Resources\Crossings\Pages\ViewCrossing;
use App\Modules\Crossings\Models\Crossing;
use App\Modules\Crossings\Models\CrossingEvent;
use App\Support\Accounts\EventAccount;
use App\Support\Accounts\EventSources;
use BackedEnum;
use Closure;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Several events settled together: see Crossing. */
class CrossingResource extends Resource
{
    protected static ?string $model = Crossing::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'cruces';

    protected static ?string $navigationLabel = 'Cruces';

    protected static ?string $modelLabel = 'cruce';

    protected static ?string $pluralModelLabel = 'cruces';

    protected static ?string $recordTitleAttribute = 'name';

    /** Payments sent from people's links, waiting for approval. */
    public static function getNavigationBadge(): ?string
    {
        return ($count = PaymentProposal::of(Crossing::KEY)->pending()->count()) ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Por aprobar';
    }

    /**
     * The events that can go in a crossing: not at zero, only debts between people, and in no other
     * open crossing. Those it already has are always offered.
     *
     * @return array<string, EventAccount>
     */
    public static function choices(?Crossing $crossing = null): array
    {
        $busy = Crossing::busyEvents($crossing?->id);
        $mine = self::keys($crossing);

        return array_filter(
            app(EventSources::class)->all(),
            fn (EventAccount $e): bool => in_array($e->key(), $mine, true) || (! $e->isSettled() && ! $e->blocked && ! in_array($e->key(), $busy, true)),
        );
    }

    /** @return list<string> */
    public static function keys(?Crossing $crossing): array
    {
        return $crossing?->events()->get()->map(fn (CrossingEvent $e): string => $e->key())->all() ?? [];
    }

    /** Name and events: to create a crossing and to change one that is open. */
    public static function fields(?Crossing $crossing = null): array
    {
        $events = self::choices($crossing);
        $blocked = array_filter(app(EventSources::class)->all(), fn (EventAccount $e): bool => $e->blocked && ! $e->isSettled() && ! isset($events[$e->key()]));

        return [
            TextInput::make('name')->label('Nombre')->required()->maxLength(120),
            CheckboxList::make('events')->label('Qué eventos se cruzan')
                ->options(array_map(fn (EventAccount $e): string => $e->name, $events))
                ->descriptions(array_map(fn (EventAccount $e): string => $e->about().' · '.$e->currency, $events))
                ->required()
                ->validationMessages(['required' => 'Elige al menos un evento.'])
                ->bulkToggleable()
                ->helperText($blocked
                    ? 'No se pueden cruzar todavía: '.implode(' ', array_map(fn (EventAccount $e): string => "{$e->name} ({$e->blocked})", $blocked))
                    : 'Solo salen los eventos que no están en ceros y no están en otro cruce abierto.')
                ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($events): void {
                    if (count(self::currencies((array) $value, $events)) > 1) {
                        $fail('Todos los eventos de un cruce deben estar en la misma moneda. Haz un cruce por moneda.');
                    }
                }),
        ];
    }

    /**
     * @param  list<string>  $keys
     * @param  array<string, EventAccount>  $events
     * @return list<string>
     */
    public static function currencies(array $keys, array $events): array
    {
        return array_values(array_unique(array_map(fn (EventAccount $e): string => $e->currency, array_intersect_key($events, array_flip($keys)))));
    }

    /** Creates or changes a crossing with what fields() gave. */
    public static function save(Crossing $crossing, array $data): Crossing
    {
        $crossing->fill(['name' => $data['name'], 'currency' => self::currencies($data['events'], self::choices($crossing->exists ? $crossing : null))[0]])->save();
        $crossing->setEvents($data['events']);

        return $crossing;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('name')->label('Cruce')->weight('medium')->searchable(),
                TextColumn::make('events_count')->label('Eventos')->counts('events'),
                TextColumn::make('status')->label('Estado')->badge()
                    ->state(fn (Crossing $record): string => $record->isOpen() ? 'Por pagar' : 'En ceros')
                    ->color(fn (string $state): string => $state === 'En ceros' ? 'success' : 'warning'),
                TextColumn::make('closed_at')->label('Cerrado')->date('j M Y')->placeholder('—'),
            ])
            ->recordUrl(fn (Crossing $record): string => self::getUrl('view', ['record' => $record]))
            ->emptyStateHeading('Todavía no hay cruces')
            ->emptyStateDescription('Crea uno con los eventos que no quedaron en ceros: los saldos de cada persona se suman solos.');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCrossings::route('/'),
            // Not "/{record}" alone: it would take the address of cruces/participantes.
            'view' => ViewCrossing::route('/{record}/cuentas'),
        ];
    }
}
