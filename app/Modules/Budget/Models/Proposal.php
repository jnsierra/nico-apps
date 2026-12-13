<?php

namespace App\Modules\Budget\Models;

use App\Modules\Budget\Enums\ProposalStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * An expense somebody sent from their personal link. It counts nowhere until the owner approves it
 * in the panel: then it becomes an Expense, and this row remembers which one.
 */
class Proposal extends Model
{
    /** More than this waiting from one person and the link stops taking new ones. */
    public const MAX_PENDING = 40;

    protected $table = 'budget_proposals';

    protected $fillable = ['person_id', 'spent_on', 'period', 'description', 'category_id', 'amount', 'member_ids', 'notes', 'nonce'];

    protected $attributes = ['status' => 'pending'];

    protected function casts(): array
    {
        return ['spent_on' => 'date', 'amount' => 'decimal:2', 'member_ids' => 'array', 'status' => ProposalStatus::class];
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', ProposalStatus::Pending->value);
    }

    public function isPending(): bool
    {
        return $this->status === ProposalStatus::Pending;
    }

    /**
     * Makes it an expense, with what the owner left in the form (theirs is the last word on category,
     * month, owner and who it was for). Once: a proposal already decided is left alone.
     *
     * @param  array<string, mixed>  $data  as the expense form gives it
     */
    public function approve(array $data): ?Expense
    {
        return DB::transaction(function () use ($data): ?Expense {
            $fresh = self::whereKey($this->id)->lockForUpdate()->first();
            if (! $fresh?->isPending()) {
                return null;
            }

            $expense = Expense::record($data);
            $this->forceFill(['status' => ProposalStatus::Approved, 'expense_id' => $expense->id])->save();

            return $expense;
        });
    }

    public function reject(?string $note = null): void
    {
        if ($this->isPending()) {
            $this->forceFill(['status' => ProposalStatus::Rejected, 'review_note' => filled($note) ? trim($note) : null])->save();
        }
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function expense(): BelongsTo
    {
        return $this->belongsTo(Expense::class);
    }
}
