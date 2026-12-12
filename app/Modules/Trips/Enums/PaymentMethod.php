<?php

namespace App\Modules\Trips\Enums;

use Filament\Support\Contracts\HasLabel;

enum PaymentMethod: string implements HasLabel
{
    case Cash = 'cash';
    case CreditCard = 'credit_card';
    case DebitCard = 'debit_card';
    case Transfer = 'transfer';
    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::Cash => 'Efectivo',
            self::CreditCard => 'Tarjeta crédito',
            self::DebitCard => 'Tarjeta débito',
            self::Transfer => 'Transferencia',
            self::Other => 'Otro',
        };
    }
}
