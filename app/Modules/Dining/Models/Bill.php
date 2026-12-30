<?php

namespace App\Modules\Dining\Models;

use App\Models\PaymentProposal;
use App\Modules\Dining\Enums\BillKind;
use App\Modules\Dining\Support\BillAccounts;
use App\Modules\Dining\Support\BillSplit;
use App\Modules\Dining\Support\DiningEvents;
use App\Support\Money;
use App\Support\PayerLinks;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A restaurant bill. Who pays how much is never stored: BillSplit works it out on every load. */
class Bill extends Model
{
    protected $table = 'dining_bills';

    protected $fillable = ['name', 'kind', 'eaten_on', 'amount', 'tip', 'notes'];

    protected $attributes = ['tip' => 0, 'kind' => 'even'];

    protected function casts(): array
    {
        return ['kind' => BillKind::class, 'eaten_on' => 'date', 'amount' => 'decimal:2', 'tip' => 'decimal:2'];
    }

    protected static function booted(): void
    {
        // Payments hold on to their diners (RESTRICT): they go first, then the database cascades the rest.
        static::deleting(function (Bill $bill): void {
            $bill->payments()->delete();
            PaymentProposal::of(DiningEvents::KEY, $bill->id)->delete();
        });
    }

    public function diners(): HasMany
    {
        return $this->hasMany(Diner::class)->orderBy('sort_order')->orderBy('id');
    }

    public function covers(): HasMany
    {
        return $this->hasMany(Cover::class)->orderBy('id');
    }

    /** The invoice line by line. Only counts on an itemized bill. */
    public function items(): HasMany
    {
        return $this->hasMany(Item::class)->orderBy('sort_order')->orderBy('id');
    }

    public function isItemized(): bool
    {
        return $this->kind === BillKind::Itemized;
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
            $diners[$diner->id] = [
                'pays' => $diner->pays, 'seats' => Money::scale($diner->seats, 2), 'order' => $position,
                'fixed' => $diner->fixed_amount === null ? null : Money::toCents($diner->fixed_amount),
            ];
        }

        $covers = $this->covers->map(fn (Cover $cover): array => [
            'payer' => $cover->payer_id, 'diner' => $cover->diner_id, 'percent' => Money::scale($cover->percent, 2),
        ])->all();

        if (! $this->isItemized()) {
            return BillSplit::compute($this->totalCents(), $diners, $covers);
        }

        $items = $this->items->loadMissing('diners')->map(fn (Item $item): array => [
            'cents' => Money::toCents($item->amount), 'common' => $item->is_common, 'diners' => $item->diners->modelKeys(),
        ])->all();

        return BillSplit::compute($this->totalCents(), $diners, $covers, $items, Money::toCents($this->tip));
    }

    /** Where everybody stands: their part of the split against the money that moved. */
    public function accounts(?BillSplit $split = null): BillAccounts
    {
        $split ??= $this->split();

        return BillAccounts::compute(
            // What was really handed out: a bill that does not add up shows in one place, not in the balances.
            $split->assigned(),
            array_map(fn (array $row): int => $row['due'], $split->rows),
            $this->payments->map(fn (Payment $payment): array => [
                'from' => $payment->diner_id, 'to' => $payment->to_diner_id, 'cents' => Money::toCents($payment->amount),
            ])->all(),
            $this->payerLinks(),
        );
    }

    /** @return array<int, int> diner id => who puts up the money for them; only among those who pay */
    public function payerLinks(): array
    {
        return PayerLinks::valid($this->diners->where('pays', true)->pluck('paid_by_id', 'id')->all());
    }
}
