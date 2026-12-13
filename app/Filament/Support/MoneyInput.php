<?php

namespace App\Filament\Support;

use App\Support\Money;
use Closure;
use Filament\Forms\Components\TextInput;
use Filament\Support\RawJs;

/**
 * The field for an amount of money, in every module: currency symbol in front, thousands separated
 * while typing ("1.087.556,25") and the numeric keypad on a phone. The rest of the form keeps seeing
 * a plain decimal (MoneyStateCast), so rules, live fields and saving work as with any number.
 */
final class MoneyInput
{
    /** @param  string|Closure  $currency  ISO code ("COP"), or a closure giving it (a trip's expense picks its own) */
    public static function make(string $name, string|Closure $currency = 'COP'): TextInput
    {
        $field = TextInput::make($name);

        return $field
            ->prefix(fn () => Money::symbol((string) $field->evaluate($currency)))
            // Alpine's mask, shipped with Livewire: decimal comma, thousands dot, two decimals at most.
            ->mask(RawJs::make("\$money(\$input, ',', '.', 2)"))
            ->inputMode('decimal')
            ->stateCast($cast = new MoneyStateCast)
            // Rules are checked against what the field holds: give them the plain decimal too.
            ->mutateStateForValidationUsing(fn (mixed $state): mixed => $cast->get($state))
            // Without this, "min" would measure the length of the text.
            ->rule('numeric');
    }
}
