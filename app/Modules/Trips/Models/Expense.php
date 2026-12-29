<?php

namespace App\Modules\Trips\Models;

use App\Modules\Trips\Enums\ExpenseCategory;
use App\Modules\Trips\Enums\PaymentMethod;
use App\Modules\Trips\Enums\SplitMode;
use App\Modules\Trips\Support\Split;
use App\Support\Allocation;
use App\Support\Money;
use DomainException;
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

    /** Empty = paidBy() paid it all; otherwise two or more rows that add up to the amount. */
    public function payers(): HasMany
    {
        return $this->hasMany(ExpensePayer::class)->orderBy('id');
    }

    /**
     * Who paid and how much, in the trip's currency. The parts always add up to base_amount.
     *
     * @return array<int, int> participant id => cents
     */
    public function paidCents(): array
    {
        $base = Money::toCents($this->base_amount);

        return $this->payers->isEmpty()
            ? [$this->paid_by_id => $base]
            : Allocation::byWeight($base, $this->payers->mapWithKeys(fn (ExpensePayer $p): array => [$p->participant_id => Money::toCents($p->amount)])->all());
    }

    /** "Diana" · "Diana $ 60.000, Carol $ 40.000" (in the currency of the expense). */
    public function payersLabel(): string
    {
        return $this->payers->isEmpty()
            ? $this->paidBy->name
            : $this->payers->map(fn (ExpensePayer $p): string => $p->participant->name.' '.Money::format(Money::toCents($p->amount), $this->currency))->join(', ');
    }

    /** Empty = split among every participant of the trip by their weight. */
    public function shares(): HasMany
    {
        return $this->hasMany(ExpenseShare::class);
    }

    /**
     * Saves the expense, its split and who paid it in one go.
     *
     * @param  array<int|string, mixed>|null  $values  participant id => people, money or percentage, as
     *                                                 $mode says; null (or all zero) = everybody by trip weight
     * @param  array<int|string, mixed>|null  $payers  participant id => what they put in, in the currency of the
     *                                                 expense; null = 'paid_by_id' of $attributes paid it all
     *
     * @throws DomainException when the payers are not of the trip or do not add up to the expense
     */
    public function saveWithShares(array $attributes, ?array $values = null, SplitMode $mode = SplitMode::Weights, ?array $payers = null): static
    {
        return DB::transaction(function () use ($attributes, $values, $mode, $payers): static {
            $this->fill($attributes);

            $valid = $this->trip->people()->pluck('id')->all();
            $rows = [];
            foreach (Split::parse($values) as $participantId => $value) {
                if (in_array($participantId, $valid, true)) {
                    $rows[] = ['participant_id' => $participantId, 'weight' => Money::fromCents($value)];
                }
            }

            $this->split_mode = $rows === [] ? SplitMode::Weights : $mode;
            $paid = $payers === null ? [] : $this->checkedPayers($payers);
            if ($paid !== []) {
                $this->paid_by_id = Split::largest($paid);
            }
            $this->save();

            $this->shares()->delete();
            $this->shares()->createMany($rows);

            $this->payers()->delete();
            if (count($paid) > 1) {
                $this->payers()->createMany(array_map(
                    fn (int $id, int $cents): array => ['participant_id' => $id, 'amount' => Money::fromCents($cents)],
                    array_keys($paid), $paid,
                ));
            }

            return $this->unsetRelation('shares')->unsetRelation('payers')->unsetRelation('paidBy');
        });
    }

    /** @return array<int, int> participant id => cents */
    private function checkedPayers(array $payers): array
    {
        $paid = Split::parse($payers);

        // The fund can pay too, so every participant counts, not only the people.
        if (array_diff(array_keys($paid), $this->trip->participants()->pluck('id')->all())) {
            throw new DomainException("Alguno de los que pagaron ya no es participante del {$this->trip->kind->noun()}.");
        }
        if (array_sum($paid) !== ($total = Money::toCents($this->amount))) {
            throw new DomainException(Split::payersMismatch(array_sum($paid), $total, $this->currency ?: $this->trip->base_currency));
        }

        return $paid;
    }
}
