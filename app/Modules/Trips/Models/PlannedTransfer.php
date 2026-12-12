<?php

namespace App\Modules\Trips\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A "who pays whom" of the settlement fixed by hand. Nothing has been paid yet: it only tells the
 * settlement to keep this transfer as written and work out the others around it. Once the money
 * moves it becomes a Payment and this row goes away.
 */
class PlannedTransfer extends Model
{
    protected $table = 'trip_planned_transfers';

    protected $fillable = ['trip_id', 'from_participant_id', 'to_participant_id', 'amount'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }
}
