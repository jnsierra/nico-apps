<?php

namespace App\Modules\Trips\Models;

use App\Models\Person;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** A name inside a trip. Participants never log in. */
class Participant extends Model
{
    protected $table = 'trip_participants';

    protected $fillable = ['trip_id', 'name', 'weight', 'is_me', 'is_fund', 'sort_order', 'paid_by_id', 'person_id'];

    protected $hidden = ['access_token'];

    protected $attributes = ['weight' => 1, 'is_me' => false, 'is_fund' => false];

    protected function casts(): array
    {
        return ['weight' => 'decimal:2', 'is_me' => 'boolean', 'is_fund' => 'boolean', 'sort_order' => 'integer'];
    }

    protected static function booted(): void
    {
        static::creating(function (Participant $participant): void {
            if (! $participant->sort_order) {
                $participant->sort_order = (int) static::where('trip_id', $participant->trip_id)->max('sort_order') + 1;
            }
        });

        // The name is the person's. The fund keeps its own: its person is whoever keeps the money.
        static::saving(function (Participant $participant): void {
            if ($participant->person_id && ! $participant->is_fund) {
                $participant->name = $participant->person()->value('name');
            }
        });

        // Only one "me" per trip.
        static::saved(function (Participant $participant): void {
            if ($participant->is_me) {
                static::where('trip_id', $participant->trip_id)->whereKeyNot($participant->id)->where('is_me', true)
                    ->update(['is_me' => false]);
            }
        });
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    /** Who they are in the app's list of people. */
    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    /** Who puts up the money for this one; null = themselves. See PayerLinks. */
    public function paidBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'paid_by_id');
    }

    /** Who this one puts up the money for. */
    public function paysFor(): HasMany
    {
        return $this->hasMany(self::class, 'paid_by_id');
    }

    /** With expenses, shares or payments the participant cannot be deleted (the balances would break). */
    public function hasMovements(): bool
    {
        return Expense::where('paid_by_id', $this->id)->exists()
            || ExpensePayer::where('participant_id', $this->id)->exists()
            || ExpenseShare::where('participant_id', $this->id)->exists()
            || Payment::where('from_participant_id', $this->id)->orWhere('to_participant_id', $this->id)->exists()
            || PlannedTransfer::where('from_participant_id', $this->id)->orWhere('to_participant_id', $this->id)->exists()
            // Something of theirs waiting for approval would vanish with them.
            || Proposal::pending()->where(fn ($q) => $q->where('participant_id', $this->id)
                ->orWhere('from_participant_id', $this->id)->orWhere('to_participant_id', $this->id)
                ->orWhereNotNull('split->'.$this->id)->orWhereNotNull('payers->'.$this->id))->exists();
    }

    /** The participant's own page (/p/{token}): their account, and where they report expenses. */
    public function statementUrl(): ?string
    {
        return $this->access_token ? route('trips.statement', $this->access_token) : null;
    }

    /** Switches the personal link on, or replaces it: the previous one stops working. The fund has none. */
    public function newAccessToken(): void
    {
        if (! $this->is_fund) {
            $this->forceFill(['access_token' => Str::random(40)])->save();
        }
    }

    /** The link, created the first time it is asked for. */
    public function openAccess(): ?string
    {
        if (! $this->access_token) {
            $this->newAccessToken();
        }

        return $this->statementUrl();
    }

    public function disableAccess(): void
    {
        $this->forceFill(['access_token' => null])->save();
    }
}
