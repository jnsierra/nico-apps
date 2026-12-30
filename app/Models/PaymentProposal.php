<?php

namespace App\Models;

use App\Support\Accounts\PaymentNotice;
use App\Support\Money;
use App\Support\Receipts;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * A payment somebody reported from their link, of a restaurant bill or of a crossing. It is in no
 * account until the owner approves it: only then the module it belongs to creates the real payment.
 * Trips keep theirs in trip_proposals, next to the expenses.
 */
class PaymentProposal extends Model
{
    protected $fillable = [
        'source', 'target_id', 'person_id', 'from_id', 'to_id', 'amount', 'happened_on', 'notes', 'receipt', 'nonce',
    ];

    protected $attributes = ['status' => 'pending'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2', 'happened_on' => 'date', 'reviewed_at' => 'datetime'];
    }

    /** Who sent it. */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function scopePending(Builder $query): void
    {
        $query->where('status', 'pending');
    }

    public function scopeOf(Builder $query, string $source, ?int $targetId = null): void
    {
        $query->where('source', $source)->when($targetId !== null, fn (Builder $q) => $q->where('target_id', $targetId));
    }

    /** @param  Closure(): void  $enter  creates the real payment; if it throws, this stays pending */
    public function approve(Closure $enter): bool
    {
        return DB::transaction(function () use ($enter): bool {
            if (! static::whereKey($this->id)->pending()->lockForUpdate()->exists()) {
                return false;
            }
            $enter();

            return $this->review('approved');
        });
    }

    public function reject(?string $note = null): bool
    {
        return $this->review('rejected', filled($note) ? trim($note) : null);
    }

    private function review(string $status, ?string $note = null): bool
    {
        $done = static::whereKey($this->id)->pending()->update(['status' => $status, 'review_note' => $note, 'reviewed_at' => now()]);
        $this->refresh();

        return $done === 1;
    }

    /** Taken back by whoever sent it, while nobody has approved or rejected it. */
    public static function withdraw(string $source, int $id, int $personId): bool
    {
        $proposal = static::of($source)->pending()->where('person_id', $personId)->find($id);
        if (! $proposal || static::whereKey($id)->pending()->delete() === 0) {
            return false;
        }
        Receipts::delete($proposal->receipt);

        return true;
    }

    /**
     * What these members (or people, in a crossing) sent that is waiting or was refused, and what somebody
     * says they paid them.
     *
     * @param  list<int>  $ids
     * @return list<PaymentNotice>
     */
    public static function noticesFor(string $source, array $ids): array
    {
        return static::of($source)
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $mine) => $mine->whereIn('from_id', $ids)->whereIn('status', ['pending', 'rejected']))
                ->orWhere(fn (Builder $toMe) => $toMe->whereIn('to_id', $ids)->where('status', 'pending')))
            ->orderByDesc('id')->get()
            ->map(fn (self $p): PaymentNotice => new PaymentNotice(
                $p->id, $p->target_id, $p->from_id, $p->to_id, $p->happened_on, Money::toCents($p->amount), $p->status, $p->review_note, $p->receipt,
            ))->all();
    }

    /** @return array<string, true> "from-to" of the payments waiting for approval */
    public static function pendingPairs(string $source, int $targetId): array
    {
        return static::of($source, $targetId)->pending()->get(['from_id', 'to_id'])
            ->mapWithKeys(fn (self $p): array => ["{$p->from_id}-{$p->to_id}" => true])->all();
    }
}
