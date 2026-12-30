<?php

namespace App\Modules\Dining\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Money a diner paid: to the restaurant (to_diner_id null) or to another diner. */
class Payment extends Model
{
    protected $table = 'dining_payments';

    protected $fillable = ['bill_id', 'diner_id', 'to_diner_id', 'amount', 'paid_on', 'note', 'receipt'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'paid_on' => 'date'];
    }

    public function diner(): BelongsTo
    {
        return $this->belongsTo(Diner::class, 'diner_id');
    }

    public function toDiner(): BelongsTo
    {
        return $this->belongsTo(Diner::class, 'to_diner_id');
    }
}
