<?php

namespace App\Modules\Trips\Enums;

use Filament\Support\Contracts\HasLabel;

enum ProposalStatus: string implements HasLabel
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Rejected = 'rejected';

    public function getLabel(): string
    {
        return match ($this) {
            self::Pending => 'Por aprobar',
            self::Approved => 'Aprobado',
            self::Rejected => 'Rechazado',
        };
    }
}
