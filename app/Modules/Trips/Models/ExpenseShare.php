<?php

namespace App\Modules\Trips\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One participant's weight in an expense that is not split among everybody. */
class ExpenseShare extends Model
{
    protected $table = 'trip_expense_shares';

    public $timestamps = false;

    protected $fillable = ['expense_id', 'participant_id', 'weight'];

    protected function casts(): array
    {
        return ['weight' => 'decimal:2'];
    }

    public function participant(): BelongsTo
    {
        return $this->belongsTo(Participant::class);
    }
}
