<?php

namespace App\Modules\Dining\Enums;

use Filament\Support\Contracts\HasLabel;

/** How a bill is divided. Stored as a plain string column, so a new kind needs no migration. */
enum BillKind: string implements HasLabel
{
    // Everybody the same, by seats; or a fixed amount for whoever pays something else.
    case Even = 'even';
    // The invoice line by line: each one pays what they had, plus an equal part of what is common.
    case Itemized = 'itemized';

    public function getLabel(): string
    {
        return match ($this) {
            self::Even => 'Americano',
            self::Itemized => 'Factura por ítems',
        };
    }
}
