<?php

namespace App\Modules\Crossings\Models;

use App\Models\PaymentProposal;
use App\Modules\Crossings\Support\CrossingAccounts;
use App\Support\Accounts\EventSources;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Several events settled together. While it is open nothing changes in its events: balances are read
 * from them on every load. When everybody has paid it closes, and only then leaves them at zero.
 */
class Crossing extends Model
{
    /** What its payments waiting for approval are filed under (PaymentProposal). */
    public const KEY = 'crossing';

    protected $fillable = ['name', 'currency'];

    protected static function booted(): void
    {
        static::deleting(fn (Crossing $crossing) => PaymentProposal::of(self::KEY, $crossing->id)->delete());
    }

    protected function casts(): array
    {
        return ['closed_at' => 'datetime'];
    }

    public function events(): HasMany
    {
        return $this->hasMany(CrossingEvent::class)->orderBy('id');
    }

    public function choices(): HasMany
    {
        return $this->hasMany(Choice::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->orderBy('paid_on')->orderBy('id');
    }

    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('closed_at');
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null;
    }

    /** @param  list<string>  $keys  "trip:5" */
    public function setEvents(array $keys): void
    {
        DB::transaction(function () use ($keys): void {
            $this->events()->delete();
            foreach (array_unique($keys) as $key) {
                [$source, $id] = explode(':', $key);
                $this->events()->create(['source' => $source, 'event_id' => (int) $id]);
            }
        });
    }

    /** Leaves its events at zero if everybody has paid; false when somebody has not. */
    public function closeIfSettled(): bool
    {
        return DB::transaction(function (): bool {
            $crossing = static::whereKey($this->id)->lockForUpdate()->firstOrFail();

            if (! $crossing->isOpen() || ! CrossingAccounts::for($crossing)->isSettled()) {
                return false;
            }

            $date = $crossing->payments()->max('paid_on');
            $sources = app(EventSources::class)->sources();
            foreach ($crossing->events as $event) {
                if (app(EventSources::class)->find($event->source, $event->event_id)) {
                    $sources[$event->source]->settle($event->event_id, $crossing->id, $date ? now()->parse($date) : today());
                }
            }

            $crossing->forceFill(['closed_at' => now()])->save();
            $this->refresh();

            return true;
        });
    }

    /** Undoes the closing: the events owe again what they did, and the payments of the crossing stay. */
    public function reopen(): void
    {
        DB::transaction(function (): void {
            foreach (app(EventSources::class)->sources() as $source) {
                $source->unsettle($this->id);
            }
            $this->forceFill(['closed_at' => null])->save();
        });
    }

    /** @return list<string> keys of the events that are in some other open crossing */
    public static function busyEvents(?int $except = null): array
    {
        return CrossingEvent::whereHas('crossing', fn (Builder $query) => $query->whereNull('closed_at')->when($except, fn ($q) => $q->whereKeyNot($except)))
            ->get()->map(fn (CrossingEvent $event): string => $event->key())->all();
    }
}
