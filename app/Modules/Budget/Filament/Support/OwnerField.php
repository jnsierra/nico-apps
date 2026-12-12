<?php

namespace App\Modules\Budget\Filament\Support;

use App\Modules\Budget\Models\Person;
use Filament\Forms\Components\Select;
use Filament\Tables\Filters\SelectFilter;
use Illuminate\Database\Eloquent\Builder;

/**
 * "Whose is it": one of the people, or everybody. Shared is stored as null and shown as an explicit
 * option (0), so the form never leaves it to an empty select. The models turn 0 back into null.
 */
final class OwnerField
{
    public const SHARED = 0;

    /** @return array<int, string> */
    public static function options(): array
    {
        return [self::SHARED => Person::sharedLabel()] + Person::orderBy('sort_order')->orderBy('id')->pluck('name', 'id')->all();
    }

    public static function select(): Select
    {
        return Select::make('person_id')->label('De quién es')
            ->options(fn (): array => self::options())
            ->default(self::SHARED)
            ->formatStateUsing(fn (mixed $state): int => (int) $state)
            ->required()
            ->selectablePlaceholder(false);
    }

    public static function filter(): SelectFilter
    {
        return SelectFilter::make('person_id')->label('De quién es')
            ->options(fn (): array => self::options())
            ->query(fn (Builder $query, array $data): Builder => match (true) {
                blank($data['value'] ?? null) => $query,
                (int) $data['value'] === self::SHARED => $query->whereNull('person_id'),
                default => $query->where('person_id', (int) $data['value']),
            });
    }

    public static function name(?Person $person): string
    {
        return $person?->name ?? Person::sharedLabel();
    }
}
