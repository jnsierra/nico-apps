<?php

namespace App\Modules\Dining\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Somebody at the table. A name, not a user. */
class Diner extends Model
{
    protected $table = 'dining_diners';

    protected $fillable = ['bill_id', 'name', 'pays', 'seats', 'fixed_amount', 'sort_order', 'paid_by_id'];

    protected $attributes = ['pays' => true, 'seats' => 1];

    protected function casts(): array
    {
        return ['pays' => 'boolean', 'seats' => 'decimal:2', 'fixed_amount' => 'decimal:2'];
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }
}
