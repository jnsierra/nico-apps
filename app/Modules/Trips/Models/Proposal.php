<?php

namespace App\Modules\Trips\Models;

use App\Modules\Trips\Enums\ExpenseCategory;
use App\Modules\Trips\Enums\ProposalKind;
use App\Modules\Trips\Enums\ProposalStatus;
use App\Modules\Trips\Enums\SplitMode;
use App\Modules\Trips\Support\Split;
use App\Support\Money;
use App\Support\Receipts;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * An expense or a payment a participant reported from their own link. It stays out of the accounts
 * until the owner approves it: only then the real Expense or Payment is created.
 */
class Proposal extends Model
{
    /** A leaked link cannot fill the owner's inbox. */
    public const MAX_PENDING = 20;

    protected $table = 'trip_proposals';

    protected $fillable = [
        'trip_id', 'participant_id', 'kind', 'happened_on', 'description', 'category',
        'from_participant_id', 'to_participant_id', 'amount', 'split', 'payers', 'notes', 'receipt', 'nonce',
    ];

    protected $attributes = ['status' => 'pending'];

    protected function casts(): array
    {
        return [
            'kind' => ProposalKind::class,
            'status' => ProposalStatus::class,
            'category' => ExpenseCategory::class,
            'happened_on' => 'date',
            'amount' => 'decimal:2',
            'split' => 'array',
            'payers' => 'array',
            'reviewed_at' => 'datetime',
        ];
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    /** Who sent it. */
    public function participant(): BelongsTo
    {
        return $this->belongsTo(Participant::class);
    }

    public function from(): BelongsTo
    {
        return $this->belongsTo(Participant::class, 'from_participant_id');
    }

    public function to(): BelongsTo
    {
        return $this->belongsTo(Participant::class, 'to_participant_id');
    }

    public function scopePending(Builder $query): void
    {
        $query->where('status', ProposalStatus::Pending->value);
    }

    public function isPending(): bool
    {
        return $this->status === ProposalStatus::Pending;
    }

    /**
     * Puts it in the accounts. $changes are the owner's corrections (same keys as the columns).
     * Returns the Expense or Payment created, or null when it was already approved or rejected.
     *
     * @throws DomainException with a message for the owner when it cannot enter as it is
     */
    public function approve(array $changes = []): Expense|Payment|null
    {
        return DB::transaction(function () use ($changes): Expense|Payment|null {
            $fresh = static::whereKey($this->id)->lockForUpdate()->first();
            if (! $fresh?->isPending()) {
                return null;
            }

            $fresh->fill(array_intersect_key($changes, array_flip([
                'happened_on', 'description', 'category', 'from_participant_id', 'to_participant_id', 'amount', 'split', 'payers', 'notes',
            ])));
            // With several payers, "who paid" is whoever put in the most.
            if ($paid = Split::parse($fresh->payers)) {
                $fresh->from_participant_id = Split::largest($paid);
            }

            $trip = $fresh->trip;
            $everyone = $trip->participants()->pluck('id')->all();

            if (Money::toCents($fresh->amount) <= 0) {
                throw new DomainException('El valor debe ser mayor que cero.');
            }
            if (! in_array((int) $fresh->from_participant_id, $everyone, true)) {
                throw new DomainException("Quien pagó ya no es participante del {$trip->kind->noun()}.");
            }

            $created = $fresh->kind === ProposalKind::Payment
                ? $fresh->createPayment($everyone)
                : $fresh->createExpense($trip);

            $fresh->status = ProposalStatus::Approved;
            $fresh->reviewed_at = now();
            $fresh->save();
            $this->refresh();

            return $created;
        });
    }

    public function reject(?string $note = null): bool
    {
        $done = static::whereKey($this->id)->pending()->update([
            'status' => ProposalStatus::Rejected->value,
            'review_note' => filled($note) ? trim($note) : null,
            'reviewed_at' => now(),
        ]);
        $this->refresh();

        return $done === 1;
    }

    /** Deletes it and its receipt, unless somebody approved or rejected it first. */
    public function withdraw(): bool
    {
        if (static::whereKey($this->id)->pending()->delete() === 0) {
            return false;
        }
        Receipts::delete($this->receipt);

        return true;
    }

    private function createPayment(array $everyone): Payment
    {
        $to = (int) $this->to_participant_id;
        if (! in_array($to, $everyone, true) || $to === (int) $this->from_participant_id) {
            throw new DomainException("Quien paga y quien recibe deben ser dos participantes distintos del {$this->trip->kind->noun()}.");
        }

        return Payment::create([
            'trip_id' => $this->trip_id,
            'paid_on' => $this->happened_on,
            'from_participant_id' => $this->from_participant_id,
            'to_participant_id' => $to,
            'amount' => $this->amount,
            'notes' => $this->notes,
            'receipt' => $this->receipt,
        ]);
    }

    private function createExpense(Trip $trip): Expense
    {
        // Trip weights in hundredths: id => 225.
        $people = $trip->people()->pluck('weight', 'id')->map(fn ($weight): int => Money::scale($weight, 2))->all();

        $values = null;
        if ($this->split !== null) {
            // How many people each one pays for in this expense. If nobody of it is left in the trip
            // (or all are 0), do not fall back to "everybody" behind the owner's back.
            $weights = Split::parse(array_intersect_key($this->split, $people));
            if ($weights === []) {
                throw new DomainException("En el reparto no queda nadie del {$trip->kind->noun()} con más de 0 personas. Corrige entre quiénes se reparte.");
            }
            // Same as the trip's own weights = plain "everybody".
            if ($weights != $people) {
                $values = array_map(Money::fromCents(...), $weights);
            }
        }

        return $trip->expenses()->make()->saveWithShares([
            'spent_on' => $this->happened_on,
            'description' => $this->description ?: 'Gasto',
            'category' => $this->category ?? ExpenseCategory::Other,
            'paid_by_id' => $this->from_participant_id,
            'amount' => $this->amount,
            'currency' => $trip->base_currency,
            'notes' => $this->notes,
        ], $values, SplitMode::Weights, $this->payers);
    }
}
