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
    // Money put away to keep (a savings account), not to pay something later.
    case Savings = 'savings';

    public function getLabel(): string
    {
        return match ($this) {
            self::Fixed => 'Fijo',
            self::Variable => 'Variable',
            self::Provision => 'Provisión',
            self::Savings => 'Ahorro',
        };
    }

    /** "Fijo, Variable, Provisión ni Ahorro": the end of the message for a kind that is none of them. */
    public static function noneOfThem(): string
    {
        $labels = array_map(fn (self $kind): string => $kind->getLabel(), self::cases());
        $last = array_pop($labels);

        return implode(', ', $labels).' ni '.$last;
    }

    /** "Fijo", "provision", "Provisión", "Ahorro"… as written in a spreadsheet; null when it is none of them. */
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
