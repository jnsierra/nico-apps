<?php

namespace App\Modules\Crossings\Filament\Pages;

use App\Models\Person;
use App\Modules\Crossings\Support\Mapping;
use App\Support\Accounts\EventAccount;
use App\Support\Accounts\EventSources;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;

/** Who is who: each participant of each event, and the person they are across all of them. */
class MappingPage extends Page
{
    protected string $view = 'crossings.mapping';

    protected static ?string $slug = 'cruces/participantes';

    protected static ?string $title = 'Quién es quién por evento';

    // Reached from «Personas»: new events pick from the list, so it is only for old ones and mistakes.
    protected static bool $shouldRegisterNavigation = false;

    public function getSubheading(): ?string
    {
        return 'Une a los participantes de eventos anteriores con la lista de personas, o corrige a quién corresponde cada uno';
    }

    protected function getViewData(): array
    {
        $names = Person::pluck('name', 'id');
        $events = array_map(fn (EventAccount $event): array => [
            'event' => $event,
            'people' => array_filter(array_map(fn (array $m): ?string => $names[$m['person']] ?? null, $event->members)),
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
                    $count = Person::byNames();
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
                $members = [];
                foreach ($event->members ?? [] as $id => $member) {
                    // Proposed by name; the fund never, since who keeps its money cannot be guessed.
                    $members[$id] = $member['person'] ?? ($member['fund'] ? null : Person::byName($member['name']) ?? Mapping::NEW);
                }

                return ['members' => $members];
            })
            ->schema(function (array $arguments): array {
                $people = Person::orderBy('name')->pluck('name', 'id')->all();
                $fields = [];
                foreach ($this->event($arguments)->members ?? [] as $id => $member) {
                    $new = Person::byName($member['name']) ? [] : [Mapping::NEW => "Crear a «{$member['name']}»"];
                    $fields[] = Select::make("members.{$id}")
                        ->label($member['name'])
                        ->options($new + $people)
                        ->placeholder('Sin mapear')
                        ->helperText($member['fund'] ? 'Elige a quien guarda la plata del fondo.' : null);
                }

                return $fields;
            })
            ->action(function (array $data, array $arguments, Action $action): void {
                if ($event = $this->event($arguments)) {
                    $chosen = array_filter(array_diff_key($data['members'] ?? [], array_filter($event->members, fn (array $m): bool => $m['fund'])), fn (mixed $id): bool => filled($id) && $id !== Mapping::NEW);
                    if (count($chosen) !== count(array_unique($chosen))) {
                        Notification::make()->title('Una persona está dos veces en este evento')->body('Cada participante debe ser alguien distinto.')->danger()->send();
                        $action->halt();
                    }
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
