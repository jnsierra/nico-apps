<?php

namespace App\Modules\Trips\Models;

use App\Modules\Trips\Enums\ExpenseCategory;
use App\Modules\Trips\Enums\TripKind;
use App\Modules\Trips\Support\Settlement;
use App\Support\Money;
use App\Support\PayerLinks;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** Accounts shared by a group: a trip or, with the same arithmetic, an event (see TripKind). */
class Trip extends Model
{
    public const CURRENCIES = ['COP' => 'COP · Peso colombiano', 'EUR' => 'EUR · Euro', 'USD' => 'USD · Dólar'];

    protected $fillable = ['name', 'kind', 'start_date', 'end_date', 'base_currency', 'notes'];

    protected $attributes = ['kind' => 'trip', 'base_currency' => 'COP'];

    protected function casts(): array
    {
        return ['kind' => TripKind::class, 'start_date' => 'date', 'end_date' => 'date'];
    }

    protected static function booted(): void
    {
        // An event is one day: a leftover end date would show it as a range.
        static::saving(function (Trip $trip): void {
            if ($trip->kind === TripKind::Event) {
                $trip->end_date = null;
            }
        });

        // Expenses and payments point at participants with RESTRICT, and the database does not promise
        // an order for its own cascades: delete the movements first.
        static::deleting(function (Trip $trip): void {
            $trip->proposals()->delete();
            $trip->plannedTransfers()->delete();
            $trip->payments()->delete();
            $trip->expenses()->get()->each->delete();
            $trip->participants()->delete();
        });
    }

    public function participants(): HasMany
    {
        return $this->hasMany(Participant::class)->orderBy('sort_order')->orderBy('id');
    }

    /** The participants who are people: everybody but the common fund. */
    public function people(): HasMany
    {
        return $this->participants()->where('is_fund', false);
    }

    public function fund(): ?Participant
    {
        return $this->participants()->where('is_fund', true)->first();
    }

    /** The trip's common fund ("bolsa"), created the first time it is asked for. */
    public function openFund(): Participant
    {
        return $this->fund() ?? $this->participants()->create(['name' => 'Fondo común', 'weight' => 0, 'is_fund' => true]);
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    /** Transfers of the settlement fixed by hand; see PlannedTransfer. */
    public function plannedTransfers(): HasMany
    {
        return $this->hasMany(PlannedTransfer::class)->orderBy('id');
    }

    /** What participants reported from their links; only the approved ones became expenses or payments. */
    public function proposals(): HasMany
    {
        return $this->hasMany(Proposal::class)->orderBy('id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * Balances and suggested transfers, from what is in the database right now. With $until, only what is
     * dated up to that day (included), and without the lines fixed by hand: those are agreements of today.
     */
    public function settlement(?CarbonInterface $until = null): Settlement
    {
        $links = $this->payerLinks();
        $participants = $this->participants()->get()->mapWithKeys(fn (Participant $p): array => [$p->id => [
            'weight' => Money::scale($p->weight, 2),
            'is_me' => $p->is_me,
            'order' => $p->sort_order,
            'paid_by' => $links[$p->id] ?? null,
        ]])->all();

        $expenses = $this->expenses()->with(['shares', 'payers'])
            ->when($until, fn ($query) => $query->whereDate('spent_on', '<=', $until))->get()->map(fn (Expense $e): array => [
                'payers' => $e->paidCents(),
                'cents' => Money::toCents($e->base_amount),
                'shares' => $e->shares->isEmpty()
                    ? null
                    : $e->shares->mapWithKeys(fn (ExpenseShare $s): array => [$s->participant_id => Money::scale($s->weight, 2)])->all(),
            ]);

        $payments = $this->payments()
            ->when($until, fn ($query) => $query->whereDate('paid_on', '<=', $until))->get()->map(fn (Payment $p): array => [
                'from' => $p->from_participant_id,
                'to' => $p->to_participant_id,
                'cents' => Money::toCents($p->amount),
            ]);

        $fixed = $until ? [] : $this->plannedTransfers()->get()->map(fn (PlannedTransfer $t): array => [
            'id' => $t->id,
            'from' => $t->from_participant_id,
            'to' => $t->to_participant_id,
            'cents' => Money::toCents($t->amount),
        ]);

        return Settlement::compute($participants, $expenses, $payments, $fixed);
    }

    /** @return array<int, int> participant id => who puts up the money for them; the fund is never part of it */
    public function payerLinks(): array
    {
        return PayerLinks::valid($this->people()->pluck('paid_by_id', 'id')->all());
    }

    /** @return array<string, int> category value => cents in the base currency, largest first */
    public function categoryTotals(): array
    {
        $totals = [];
        foreach ($this->expenses()->get(['category', 'base_amount']) as $expense) {
            $totals[$expense->category->value] = ($totals[$expense->category->value] ?? 0) + Money::toCents($expense->base_amount);
        }
        arsort($totals);

        return $totals;
    }

    /**
     * Categories to choose from: those of its kind, plus any it already uses, so that nothing typed before
     * changing the kind is left without its option.
     *
     * @return array<string, string> value => label
     */
    public function categoryOptions(): array
    {
        $used = $this->expenses()->toBase()->distinct()->pluck('category')
            ->merge($this->proposals()->pending()->toBase()->whereNotNull('category')->distinct()->pluck('category'))
            ->map(fn (string $value): ExpenseCategory => ExpenseCategory::from($value));

        return collect($this->kind->categories())->merge($used)
            ->mapWithKeys(fn (ExpenseCategory $c): array => [$c->value => $this->kind->categoryLabel($c)])->all();
    }

    /** Sum of the weights: the "people" the trip is divided by. In hundredths. */
    public function totalWeight(): int
    {
        return $this->participants()->get()->sum(fn (Participant $p): int => Money::scale($p->weight, 2));
    }

    public function shareUrl(): ?string
    {
        return $this->share_token ? route('trips.share', $this->share_token) : null;
    }

    /** Switches the read-only link on, or replaces it: the previous link stops working. */
    public function newShareToken(): void
    {
        $this->forceFill(['share_token' => Str::random(40)])->save();
    }

    public function disableShare(): void
    {
        $this->forceFill(['share_token' => null])->save();
    }
}
