<?php

namespace App\Modules\Trips\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What the shared accounts are about. It only changes words, dates and which categories are offered:
 * the arithmetic is the same.
 */
enum TripKind: string implements HasLabel
{
    case Trip = 'trip';
    case Event = 'event';

    public function getLabel(): string
    {
        return match ($this) {
            self::Trip => 'Viaje',
            self::Event => 'Evento',
        };
    }

    /** For the middle of a sentence. Every noun here is masculine: the texts say "del", "al" and "el". */
    public function noun(): string
    {
        return mb_strtolower($this->getLabel());
    }

    /** @return list<ExpenseCategory> the categories offered, in order */
    public function categories(): array
    {
        return match ($this) {
            self::Trip => [
                ExpenseCategory::Lodging, ExpenseCategory::Food, ExpenseCategory::Fuel,
                ExpenseCategory::Transport, ExpenseCategory::Activities, ExpenseCategory::Other,
            ],
            self::Event => [
                ExpenseCategory::Food, ExpenseCategory::Drinks, ExpenseCategory::Decoration, ExpenseCategory::Gifts,
                ExpenseCategory::Venue, ExpenseCategory::Transport, ExpenseCategory::Other,
            ],
        };
    }

    public function categoryLabel(ExpenseCategory $category): string
    {
        return match (true) {
            $this === self::Event && $category === ExpenseCategory::Food => 'Comida',
            $this === self::Event && $category === ExpenseCategory::Transport => 'Transporte',
            default => $category->getLabel(),
        };
    }
}
