<?php

namespace App\Modules\Budget\Models;

use App\Filament\Support\MoneyStateCast;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Money a person receives every month: a contract, a rent. In its own currency, with the rate that
 * turns it into pesos; the rate is typed by hand and there is one for all months.
 */
class Income extends Model
{
    public const BASE_CURRENCY = 'COP';

    /** The currencies an income can be in: the ones Money knows how to show. */
    public const CURRENCIES = ['COP' => 'COP · pesos', 'USD' => 'USD · dólares', 'EUR' => 'EUR · euros'];

    protected $table = 'budget_incomes';

    protected $fillable = ['person_id', 'description', 'amount', 'currency', 'exchange_rate', 'sort_order'];

    protected $attributes = ['currency' => self::BASE_CURRENCY, 'exchange_rate' => 1];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'exchange_rate' => 'decimal:2', 'base_amount' => 'decimal:2'];
    }

    protected static function booted(): void
    {
        // base_amount is never typed in: it is amount × rate, and the rate is 1 in pesos.
        static::saving(function (Income $income): void {
            if ($income->currency === self::BASE_CURRENCY || blank($income->exchange_rate)) {
                $income->exchange_rate = 1;
            }

            $income->base_amount = Money::fromCents(Money::convert(Money::toCents($income->amount), (string) $income->exchange_rate));
        });
    }

    public function isForeign(): bool
    {
        return $this->currency !== self::BASE_CURRENCY;
    }

    public function baseCents(): int
    {
        return Money::toCents($this->base_amount);
    }

    /** "US$ 2.000 × 4.000" for an income in another currency; null in pesos, where the amount says it all. */
    public function conversionLabel(): ?string
    {
        return $this->isForeign()
            ? Money::format(Money::toCents($this->amount), $this->currency).' × '.self::rateLabel($this->exchange_rate)
            : null;
    }

    /** "4000.00" → "4.000"; "4123.45" → "4.123,45". */
    public static function rateLabel(string|int|float|null $rate): string
    {
        return MoneyStateCast::display(Money::toCents($rate));
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }
}
