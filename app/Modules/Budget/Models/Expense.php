<?php

namespace App\Modules\Budget\Models;

use App\Modules\Budget\Enums\ItemKind;
use App\Modules\Budget\Support\Period;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Money really spent, charged to one month of the budget. */
class Expense extends Model
{
    protected $table = 'budget_expenses';

    protected $fillable = ['spent_on', 'period', 'description', 'category_id', 'amount', 'kind', 'person_id', 'budget_item_id', 'notes'];

    protected $attributes = ['kind' => 'variable'];

    protected function casts(): array
    {
        return ['spent_on' => 'date', 'amount' => 'decimal:2', 'kind' => ItemKind::class];
    }

    protected static function booted(): void
    {
        static::saving(function (Expense $expense): void {
            if (! Period::valid($expense->period)) {
                $expense->period = $expense->spent_on->format('Y-m');
            }
        });
    }

    /** 0 or empty in a form means "shared". */
    public function setPersonIdAttribute(mixed $value): void
    {
        $this->attributes['person_id'] = $value ?: null;
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'budget_item_id');
    }
}
