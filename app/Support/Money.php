<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Money as integer cents. Amounts are stored as DECIMAL and never pass through float arithmetic:
 * a float cannot hold 41337.5 + 599631.25 exactly once enough of them are added up.
 */
final class Money
{
    private const SYMBOLS = ['COP' => '$', 'EUR' => '€', 'USD' => 'US$'];

    /** "2241300.00" → 224130000. */
    public static function toCents(string|int|float|null $amount): int
    {
        return self::scale($amount, 2);
    }

    /** 224130000 → "2241300.00" (the form a DECIMAL column takes). */
    public static function fromCents(int $cents): string
    {
        return ($cents < 0 ? '-' : '').intdiv(abs($cents), 100).'.'.str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * Decimal text to an integer with $decimals implied decimals, rounding half away from zero.
     * scale("2.25", 2) = 225 · scale("4350.123456", 6) = 4350123456.
     */
    public static function scale(string|int|float|null $value, int $decimals): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        if (is_float($value)) {
            // Only form input arrives as float (a JSON number); it has few decimals to begin with.
            $value = number_format($value, $decimals + 1, '.', '');
        }

        if (! preg_match('/^\s*(-?)(\d*)(?:\.(\d*))?\s*$/', (string) $value, $m) || ($m[2] === '' && ($m[3] ?? '') === '')) {
            throw new InvalidArgumentException("Not a decimal number: {$value}");
        }

        $fraction = str_pad($m[3] ?? '', $decimals + 1, '0');
        $scaled = (int) (($m[2] === '' ? '0' : $m[2]).substr($fraction, 0, $decimals));

        if ((int) $fraction[$decimals] >= 5) {
            $scaled++;
        }

        return $m[1] === '-' ? -$scaled : $scaled;
    }

    /**
     * An amount typed by hand the way people write it here, to cents; null when it cannot be read.
     * "120000", "120.000", "120.000,50", "1.087.556,25", "120,5", "1,087,556.25" and "120.50" all work.
     * Three digits after a single dot or comma are thousands ("120.000" is 120 thousand), never decimals.
     */
    public static function parseLocal(?string $text): ?int
    {
        $text = preg_replace('/[\s\x{a0}$]+/u', '', (string) $text);

        if (preg_match('/^\d{1,3}(\.\d{3})+(,\d{1,2})?$/', $text) || preg_match('/^\d+(,\d{1,2})?$/', $text)) {
            $plain = str_replace(',', '.', str_replace('.', '', $text));
        } elseif (preg_match('/^\d{1,3}(,\d{3})+(\.\d{1,2})?$/', $text) || preg_match('/^\d+\.\d{1,2}$/', $text)) {
            $plain = str_replace(',', '', $text);
        } else {
            return null;
        }

        // DECIMAL(14,2) holds twelve digits before the point.
        return strlen(explode('.', $plain)[0]) > 12 ? null : self::toCents($plain);
    }

    /** Cents in another currency × rate (text, up to 6 decimals) → cents in the base currency. */
    public static function convert(int $cents, string|int|float $rate): int
    {
        $micro = self::scale($rate, 6);
        $whole = intdiv($micro, 1_000_000);
        $fraction = $micro % 1_000_000;

        // Split so that cents × rate never overflows 64 bits; round the fractional part half up.
        return $cents * $whole + intdiv($cents * $fraction + 500_000, 1_000_000);
    }

    /** "COP" → "$". A currency without a symbol of its own is shown by its code. */
    public static function symbol(string $currency): string
    {
        return self::SYMBOLS[$currency] ?? $currency;
    }

    /** 108755625, "COP" → "$ 1.087.556,25". Cents are shown only when there are any. */
    public static function format(int $cents, string $currency = 'COP'): string
    {
        $absolute = abs($cents);
        $text = number_format(intdiv($absolute, 100), 0, ',', '.');

        if ($absolute % 100 !== 0) {
            $text .= ','.str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
        }

        // Non-breaking space: the symbol never ends up alone at the end of a line.
        return ($cents < 0 ? '−' : '').(self::SYMBOLS[$currency] ?? $currency)."\u{a0}".$text;
    }

    /** 64096875 → "640.968,75"; 40525000 → "405.250": how a form starts, written the way parseLocal() reads it back. */
    public static function plain(int $cents): string
    {
        $text = number_format(intdiv($cents, 100), 0, ',', '.');

        return $cents % 100 ? $text.','.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT) : $text;
    }

    /** Weight in hundredths (225) → "2,25"; whole weights without decimals. */
    public static function formatWeight(int $hundredths): string
    {
        return rtrim(rtrim(number_format($hundredths / 100, 2, ',', '.'), '0'), ',');
    }
}
