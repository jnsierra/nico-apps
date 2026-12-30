<?php

namespace App\Modules\Trips\Models;

use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Money one participant gave another to settle up. Not an expense: it changes balances, not the trip total. */
class Payment extends Model
{
    protected $table = 'trip_payments';

    protected $fillable = ['trip_id', 'paid_on', 'from_participant_id', 'to_participant_id', 'amount', 'notes', 'receipt'];

    protected function casts(): array
    {
        return ['paid_on' => 'date', 'amount' => 'decimal:2'];
    }

    protected static function booted(): void
    {
        // A payment between two people counts against what they had agreed by hand: the agreement
        // shrinks by what was paid, and goes away once it is covered.
        static::created(function (Payment $payment): void {
            $left = Money::toCents($payment->amount);

            $agreed = PlannedTransfer::where('trip_id', $payment->trip_id)
                ->where('from_participant_id', $payment->from_participant_id)
                ->where('to_participant_id', $payment->to_participant_id)
                ->orderBy('id')->get();

            foreach ($agreed as $transfer) {
                $cents = Money::toCents($transfer->amount);

                if ($left >= $cents) {
                    $transfer->delete();
                } else {
                    $transfer->update(['amount' => Money::fromCents($cents - $left)]);
                }

                if (($left -= min($left, $cents)) === 0) {
                    break;
                }
            }
        });
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    public function from(): BelongsTo
    {
        return $this->belongsTo(Participant::class, 'from_participant_id');
    }

    public function to(): BelongsTo
    {
        return $this->belongsTo(Participant::class, 'to_participant_id');
    }
}
