<?php

namespace App\Modules\Budget\Models;

use App\Modules\Budget\Enums\ItemKind;
use App\Modules\Budget\Support\Period;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;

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

    /**
     * Saves an expense with the relatives it was for. 'member_ids' is not a column: it is the list
     * ticked in the form; when the key is missing, who it was for is left as it was.
     *
     * @param  array<string, mixed>  $data  as the expense form gives it
     */
    public static function record(array $data, ?self $expense = null): self
    {
        $members = array_key_exists('member_ids', $data) ? array_map('intval', (array) $data['member_ids']) : null;
        unset($data['member_ids']);

        return DB::transaction(function () use ($data, $members, $expense): self {
            $expense ??= new self;
            $expense->fill($data)->save();

            if ($members !== null) {
                $expense->members()->sync(Member::whereIn('id', $members)->pluck('id')->all());
            }

            return $expense;
        });
    }

    /** Who it was for: the relatives ticked on it. */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(Member::class, 'budget_expense_member')->orderBy('budget_members.sort_order')->orderBy('budget_members.id');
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
