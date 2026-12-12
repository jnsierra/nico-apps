<?php

namespace App\Modules\Budget\Models;

use App\Modules\Budget\Enums\ItemKind;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One line of the monthly budget: so many units at so much each. */
class Item extends Model
{
    protected $table = 'budget_items';

    protected $fillable = ['description', 'units', 'unit_amount', 'kind', 'person_id', 'category_id', 'is_active', 'notes', 'sort_order'];

    protected $attributes = ['units' => 1, 'is_active' => true, 'kind' => 'fixed'];

    protected function casts(): array
    {
        return [
            'units' => 'decimal:2',
            'unit_amount' => 'decimal:2',
            'amount' => 'decimal:2',
            'kind' => ItemKind::class,
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        // amount is never typed in: it is units × unit_amount, rounded half up to the cent.
        static::saving(function (Item $item): void {
            $item->amount = Money::fromCents(self::total($item->units, $item->unit_amount));
        });
    }

    /** units ("2.50") × unit amount ("40000.00") in cents. */
    public static function total(string|int|float|null $units, string|int|float|null $unitAmount): int
    {
        return intdiv(Money::toCents($unitAmount) * Money::scale($units, 2) + 50, 100);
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

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class, 'budget_item_id');
    }
}
