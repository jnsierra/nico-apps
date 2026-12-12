<?php

namespace App\Modules\Budget\Enums;

use Filament\Support\Contracts\HasLabel;
use Illuminate\Support\Str;

/** Stored as a plain string column, so a new kind needs no migration. */
enum ItemKind: string implements HasLabel
{
    case Fixed = 'fixed';
    case Variable = 'variable';
    // Money set aside every month for something paid once in a while (insurance, taxes).
    case Provision = 'provision';

    public function getLabel(): string
    {
        return match ($this) {
            self::Fixed => 'Fijo',
            self::Variable => 'Variable',
            self::Provision => 'Provisión',
        };
    }

    /** "Fijo", "provision", "Provisión"… as written in a spreadsheet; null when it is none of them. */
    public static function fromLabel(?string $text): ?self
    {
        $text = Str::lower(Str::ascii(trim((string) $text)));

        foreach (self::cases() as $kind) {
            if ($text === Str::lower(Str::ascii($kind->getLabel())) || $text === $kind->value) {
                return $kind;
            }
        }

        return null;
    }
}
