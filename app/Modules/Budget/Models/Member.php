<?php

namespace App\Modules\Budget\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Somebody of the family an expense can be for: a daughter, a mother-in-law. Only a name to tick on
 * an expense. Not a Person: no income, no budget of their own, no part of what is shared.
 */
class Member extends Model
{
    protected $table = 'budget_members';

    protected $fillable = ['name', 'is_active', 'sort_order'];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function expenses(): BelongsToMany
    {
        return $this->belongsToMany(Expense::class, 'budget_expense_member');
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }

    /**
     * The names to offer on an expense: the active ones, plus those already ticked on it (somebody
     * switched off later must not vanish from an old expense).
     *
     * @param  list<int|string>  $keep
     * @return array<int, string> id => name
     */
    public static function choices(array $keep = []): array
    {
        return self::ordered()->where(fn (Builder $q) => $q->where('is_active', true)->orWhereIn('id', $keep))->pluck('name', 'id')->all();
    }
}
