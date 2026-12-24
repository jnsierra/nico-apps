<?php

namespace App\Modules\Trips\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** What one participant put in of an expense several people paid, in the currency of the expense. */
class ExpensePayer extends Model
{
    protected $table = 'trip_expense_payers';

    public $timestamps = false;

    protected $fillable = ['expense_id', 'participant_id', 'amount'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    public function participant(): BelongsTo
    {
        return $this->belongsTo(Participant::class);
    }
}
