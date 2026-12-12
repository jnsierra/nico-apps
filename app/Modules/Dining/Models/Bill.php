<?php

namespace App\Modules\Dining\Models;

use App\Modules\Dining\Support\BillAccounts;
use App\Modules\Dining\Support\BillSplit;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A restaurant bill. Who pays how much is never stored: BillSplit works it out on every load. */
class Bill extends Model
{
    protected $table = 'dining_bills';

    protected $fillable = ['name', 'eaten_on', 'amount', 'tip', 'notes'];

    protected $attributes = ['tip' => 0];

    protected function casts(): array
    {
        return ['eaten_on' => 'date', 'amount' => 'decimal:2', 'tip' => 'decimal:2'];
    }

    protected static function booted(): void
    {
        // Payments hold on to their diners (RESTRICT): they go first, then the database cascades the rest.
        static::deleting(fn (Bill $bill) => $bill->payments()->delete());
    }

    public function diners(): HasMany
    {
        return $this->hasMany(Diner::class)->orderBy('sort_order')->orderBy('id');
    }

    public function covers(): HasMany
    {
        return $this->hasMany(Cover::class)->orderBy('id');
    }

    /** Money that moved: to the restaurant or between diners, oldest first. */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('paid_on')->orderBy('id');
    }

    /** What is split: the bill plus the tip. */
    public function totalCents(): int
    {
        return Money::toCents($this->amount) + Money::toCents($this->tip);
    }

    public function split(): BillSplit
    {
        $diners = [];
        foreach ($this->diners as $position => $diner) {
            $diners[$diner->id] = ['pays' => $diner->pays, 'seats' => Money::scale($diner->seats, 2), 'order' => $position];
        }

        return BillSplit::compute($this->totalCents(), $diners, $this->covers->map(fn (Cover $cover): array => [
            'payer' => $cover->payer_id, 'diner' => $cover->diner_id, 'percent' => Money::scale($cover->percent, 2),
        ])->all());
    }

    /** Where everybody stands: their part of the split against the money that moved. */
    public function accounts(?BillSplit $split = null): BillAccounts
    {
        $split ??= $this->split();

        return BillAccounts::compute(
            // Nobody pays yet: there is no part to hold against anybody, only money already put up.
            $split->total - $split->unassigned,
            array_map(fn (array $row): int => $row['due'], $split->rows),
            $this->payments->map(fn (Payment $payment): array => [
                'from' => $payment->diner_id, 'to' => $payment->to_diner_id, 'cents' => Money::toCents($payment->amount),
            ])->all(),
        );
    }
}
