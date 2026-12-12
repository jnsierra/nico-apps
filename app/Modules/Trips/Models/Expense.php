<?php

namespace App\Modules\Trips\Models;

use App\Modules\Trips\Enums\ExpenseCategory;
use App\Modules\Trips\Enums\PaymentMethod;
use App\Modules\Trips\Enums\SplitMode;
use App\Modules\Trips\Support\Split;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Expense extends Model
{
    protected $table = 'trip_expenses';

    protected $fillable = [
        'trip_id', 'spent_on', 'description', 'category', 'paid_by_id', 'payment_method', 'notes',
        'amount', 'currency', 'exchange_rate', 'split_mode',
    ];

    protected $attributes = ['split_mode' => 'weights'];

    protected function casts(): array
    {
        return [
            'spent_on' => 'date',
            'category' => ExpenseCategory::class,
            'payment_method' => PaymentMethod::class,
            'split_mode' => SplitMode::class,
            'amount' => 'decimal:2',
            'exchange_rate' => 'decimal:6',
            'base_amount' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        // base_amount is never typed in: it is amount × rate, and the rate is 1 in the trip's own currency.
        static::saving(function (Expense $expense): void {
            $base = $expense->trip->base_currency;
            $expense->currency = $expense->currency ?: $base;

            if ($expense->currency === $base || blank($expense->exchange_rate)) {
                $expense->exchange_rate = 1;
            }

            $expense->base_amount = Money::fromCents(Money::convert(Money::toCents($expense->amount), (string) $expense->exchange_rate));
        });
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    public function paidBy(): BelongsTo
    {
        return $this->belongsTo(Participant::class, 'paid_by_id');
    }

    /** Empty = split among every participant of the trip by their weight. */
    public function shares(): HasMany
    {
        return $this->hasMany(ExpenseShare::class);
    }

    /**
     * Saves the expense and its split in one go.
     *
     * @param  array<int|string, mixed>|null  $values  participant id => people, money or percentage, as
     *                                                 $mode says; null (or all zero) = everybody by trip weight
     */
    public function saveWithShares(array $attributes, ?array $values = null, SplitMode $mode = SplitMode::Weights): static
    {
        return DB::transaction(function () use ($attributes, $values, $mode): static {
            $this->fill($attributes);

            $valid = $this->trip->people()->pluck('id')->all();
            $rows = [];
            foreach (Split::parse($values) as $participantId => $value) {
                if (in_array($participantId, $valid, true)) {
                    $rows[] = ['participant_id' => $participantId, 'weight' => Money::fromCents($value)];
                }
            }

            $this->split_mode = $rows === [] ? SplitMode::Weights : $mode;
            $this->save();

            $this->shares()->delete();
            $this->shares()->createMany($rows);

            return $this->unsetRelation('shares');
        });
    }
}
