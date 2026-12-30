<?php

namespace App\Modules\Crossings\Models;

use Illuminate\Database\Eloquent\Model;

/** Money one person gave another to settle a crossing. */
class Payment extends Model
{
    protected $table = 'crossing_payments';

    protected $fillable = ['from_person_id', 'to_person_id', 'amount', 'paid_on', 'note', 'receipt'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'paid_on' => 'date'];
    }
}
