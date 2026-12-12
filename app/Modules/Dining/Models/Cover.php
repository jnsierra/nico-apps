<?php

namespace App\Modules\Dining\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** "payer takes percent % of diner's part of the bill". */
class Cover extends Model
{
    protected $table = 'dining_covers';

    protected $fillable = ['bill_id', 'payer_id', 'diner_id', 'percent'];

    protected function casts(): array
    {
        return ['percent' => 'decimal:2'];
    }

    public function payer(): BelongsTo
    {
        return $this->belongsTo(Diner::class, 'payer_id');
    }

    public function diner(): BelongsTo
    {
        return $this->belongsTo(Diner::class, 'diner_id');
    }
}
