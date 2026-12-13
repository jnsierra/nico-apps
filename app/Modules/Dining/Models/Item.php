<?php

namespace App\Modules\Dining\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** One line of the invoice of an itemized bill. */
class Item extends Model
{
    protected $table = 'dining_items';

    protected $fillable = ['bill_id', 'description', 'amount', 'is_common', 'sort_order'];

    protected $attributes = ['is_common' => false];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'is_common' => 'boolean'];
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    /** Whose it is. Several = equal parts. Means nothing on a common line. */
    public function diners(): BelongsToMany
    {
        return $this->belongsToMany(Diner::class, 'dining_item_diner', 'item_id', 'diner_id');
    }
}
