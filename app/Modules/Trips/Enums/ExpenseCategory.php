<?php

namespace App\Modules\Trips\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Stored as a plain string column, so a new category needs no migration. Which ones are offered, and how
 * they are called there, depends on the kind: see TripKind and Trip::categoryOptions().
 */
enum ExpenseCategory: string implements HasLabel
{
    case Lodging = 'lodging';
    case Food = 'food';
    case Fuel = 'fuel';
    case Transport = 'transport';
    case Activities = 'activities';
    case Drinks = 'drinks';
    case Decoration = 'decoration';
    case Gifts = 'gifts';
    case Venue = 'venue';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::Lodging => 'Hospedaje y hotel',
            self::Food => 'Alimentación y restaurantes',
            self::Fuel => 'Combustible y gasolina',
            self::Transport => 'Peajes y transporte',
            self::Activities => 'Actividades y entradas',
            self::Drinks => 'Bebidas',
            self::Decoration => 'Decoración',
            self::Gifts => 'Regalos',
            self::Venue => 'Lugar y alquiler',
            self::Other => 'Compras y varios',
        };
    }
}
