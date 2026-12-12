<?php

namespace App\Modules\Dining\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Somebody at the table. A name, not a user. */
class Diner extends Model
{
    protected $table = 'dining_diners';

    protected $fillable = ['bill_id', 'name', 'pays', 'seats', 'has_paid', 'sort_order'];

    protected $attributes = ['pays' => true, 'seats' => 1, 'has_paid' => false];

    protected function casts(): array
    {
        return ['pays' => 'boolean', 'seats' => 'decimal:2', 'has_paid' => 'boolean'];
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }
}
