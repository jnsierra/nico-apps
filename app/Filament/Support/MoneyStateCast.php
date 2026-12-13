<?php

namespace App\Filament\Support;

use App\Support\Money;
use Filament\Schemas\Components\StateCasts\Contracts\StateCast;

/**
 * What a money field holds against what the rest of the form sees. In the browser the field holds
 * the amount the way people write it here ("1.087.556,25"); validation, $get() and whatever is saved
 * see the plain decimal ("1087556.25"). Integer cents in between: no float arithmetic.
 */
final class MoneyStateCast implements StateCast
{
    /** For the form: "1.087.556,25" → "1087556.25". What cannot be read is left alone, so validation rejects it. */
    public function get(mixed $state): mixed
    {
        if (blank($state)) {
            return null;
        }

        $cents = self::cents($state);

        return $cents === null ? $state : Money::fromCents($cents);
    }

    /** For the field: 1087556.25 or "1087556.25" → "1.087.556,25". Cents only when there are any. */
    public function set(mixed $state): mixed
    {
        if (blank($state)) {
            return null;
        }

        $cents = self::cents($state);

        return $cents === null ? $state : self::display($cents);
    }

    public static function display(int $cents): string
    {
        return number_format(intdiv($cents, 100), 0, ',', '.').($cents % 100 === 0 ? '' : ','.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT));
    }

    /**
     * A number set from code (200000, 110000.5) or text from the field or the database ("120.000",
     * "120000.00"), to cents. Text is read by Money::parseLocal(): three digits after a dot are
     * thousands, which is what the field's mask writes.
     */
    private static function cents(mixed $state): ?int
    {
        return match (true) {
            is_int($state), is_float($state) => $state < 0 ? null : Money::toCents($state),
            is_string($state) => Money::parseLocal($state),
            default => null,
        };
    }
}
