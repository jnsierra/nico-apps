<?php

namespace App\Modules\Dining\Models;

use App\Models\Person;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Somebody at the table. A name, not a user. */
class Diner extends Model
{
    protected $table = 'dining_diners';

    protected $fillable = ['bill_id', 'name', 'pays', 'seats', 'fixed_amount', 'sort_order', 'paid_by_id', 'person_id'];

    protected $attributes = ['pays' => true, 'seats' => 1];

    protected function casts(): array
    {
        return ['pays' => 'boolean', 'seats' => 'decimal:2', 'fixed_amount' => 'decimal:2'];
    }

    protected static function booted(): void
    {
        static::saving(function (Diner $diner): void {
            if ($diner->person_id) {
                $diner->name = $diner->person()->value('name');
            }
        });
    }

    /** Who they are in the app's list of people. */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }
}
