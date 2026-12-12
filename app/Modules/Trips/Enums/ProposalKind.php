<?php

namespace App\Modules\Trips\Enums;

use Filament\Support\Contracts\HasLabel;

enum ProposalKind: string implements HasLabel
{
    case Expense = 'expense';
    case Payment = 'payment';

    public function getLabel(): string
    {
        return match ($this) {
            self::Expense => 'Gasto',
            self::Payment => 'Pago',
        };
    }
}
