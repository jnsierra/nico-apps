<?php

namespace App\Modules\Crossings\Filament\Pages;

use App\Modules\Crossings\Models\Person;
use App\Modules\Crossings\Support\Mapping;
use App\Support\Accounts\EventAccount;
use App\Support\Accounts\EventSources;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/** Who is who: each participant of each event, and the person they are across all of them. */
class MappingPage extends Page
{
    protected string $view = 'crossings.mapping';

    protected static ?string $slug = 'cruces/participantes';

    protected static ?string $title = 'Participantes por evento';

    protected static ?string $navigationLabel = 'Participantes por evento';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static string|UnitEnum|null $navigationGroup = 'Cruce de cuentas';

    protected static ?int $navigationSort = 2;

    public function getSubheading(): ?string
    {
        return 'Di quién es cada participante para poder sumar sus saldos entre eventos';
    }

    protected function getViewData(): array
    {
        $names = Person::pluck('name', 'id');
        $events = array_map(fn (EventAccount $event): array => [
            'event' => $event,
            'people' => array_map(fn (int $id): ?string => $names[$id] ?? null, Mapping::of($event)),
        ], app(EventSources::class)->all());

        return [
            'open' => array_filter($events, fn (array $e): bool => ! $e['event']->isSettled()),
            'settled' => array_filter($events, fn (array $e): bool => $e['event']->isSettled()),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('mapByName')
                ->label('Mapear por nombre')
                ->icon(Heroicon::OutlinedSparkles)
                ->requiresConfirmation()
                ->modalHeading('Mapear por nombre')
                ->modalDescription('Une a los participantes que se llaman igual en todos los eventos y crea las personas que falten. No toca lo que ya mapeaste ni el fondo común. Si dos personas distintas se llaman igual, corrígelo después en su evento.')
                ->modalSubmitActionLabel('Mapear')
                ->action(function (): void {
                    $count = Mapping::byNames();
                    Notification::make()->title($count === 0 ? 'No había nadie por mapear' : ($count === 1 ? '1 participante mapeado' : "{$count} participantes mapeados"))->success()->send();
                }),
        ];
    }

    public function mapAction(): Action
    {
        return Action::make('map')
            ->label('Mapear')
            ->icon(Heroicon::OutlinedPencil)
            ->size('sm')
            ->color('gray')
            ->modalHeading(fn (array $arguments): string => 'Quién es quién en '.($this->event($arguments)?->name ?? '—'))
            ->modalSubmitActionLabel('Guardar')
            ->modalWidth('lg')
            ->fillForm(function (array $arguments): array {
                $event = $this->event($arguments);
                $mapped = $event ? Mapping::of($event) : [];
                $members = [];
                foreach ($event->members ?? [] as $id => $member) {
                    // Proposed by name; the fund never, since who keeps its money cannot be guessed.
                    $members[$id] = $mapped[$id] ?? ($member['fund'] ? null : Mapping::byName($member['name']) ?? Mapping::NEW);
                }

                return ['members' => $members];
            })
            ->schema(function (array $arguments): array {
                $people = Person::orderBy('name')->pluck('name', 'id')->all();
                $fields = [];
                foreach ($this->event($arguments)->members ?? [] as $id => $member) {
                    $new = Mapping::byName($member['name']) ? [] : [Mapping::NEW => "Crear a «{$member['name']}»"];
                    $fields[] = Select::make("members.{$id}")
                        ->label($member['name'])
                        ->options($new + $people)
                        ->placeholder('Sin mapear')
                        ->helperText($member['fund'] ? 'Elige a quien guarda la plata del fondo.' : null);
                }

                return $fields;
            })
            ->action(function (array $data, array $arguments): void {
                if ($event = $this->event($arguments)) {
                    Mapping::save($event, $data['members'] ?? []);
                    Notification::make()->title('Guardado')->success()->send();
                }
            });
    }

    private function event(array $arguments): ?EventAccount
    {
        return app(EventSources::class)->find((string) ($arguments['source'] ?? ''), (int) ($arguments['event'] ?? 0));
    }
}
