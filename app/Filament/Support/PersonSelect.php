<?php

namespace App\Filament\Support;

use App\Models\Person;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Support\Icons\Heroicon;

/** Who takes part in an event, in every module: picked from the app's list of people, never typed. */
final class PersonSelect
{
    /** @param  Closure|null  $taken  gives the ids of the people already in the event, who are not offered again */
    public static function make(string $name = 'person_id', ?Closure $taken = null): Select
    {
        $field = Select::make($name);

        return $field
            ->label('Persona')
            ->options(fn (): array => Person::whereNotIn('id', $taken ? $field->evaluate($taken) : [])->orderBy('name')->pluck('name', 'id')->all())
            ->searchable()
            ->placeholder('Elige de la lista')
            ->noOptionsMessage('No queda nadie por elegir en «Personas».')
            // In another tab: what is already filled in here is not lost.
            ->hintAction(Action::make('openPeople')->label('Ver lista')->icon(Heroicon::OutlinedUsers)
                ->url(fn (): string => url('personas'), shouldOpenInNewTab: true));
    }
}
