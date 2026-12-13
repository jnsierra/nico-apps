<?php

namespace App\Modules\Budget\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** Somebody the budget belongs to, with what they receive every month. A name, not a user. */
class Person extends Model
{
    protected $table = 'budget_people';

    protected $fillable = ['name', 'sort_order'];

    protected $hidden = ['access_token'];

    public function incomes(): HasMany
    {
        return $this->hasMany(Income::class)->orderBy('sort_order')->orderBy('id');
    }

    /** What the person receives a month, in pesos: the sum of their incomes at each one's rate. */
    public function incomeCents(): int
    {
        return $this->incomes->sum(fn (Income $income): int => $income->baseCents());
    }

    /** Their own page (/h/{token}): the month of the household, and where they send expenses. */
    public function linkUrl(): ?string
    {
        return $this->access_token ? route('budget.link', $this->access_token) : null;
    }

    /** Switches the personal link on, or replaces it: the previous one stops working. */
    public function newAccessToken(): void
    {
        $this->forceFill(['access_token' => Str::random(40)])->save();
    }

    /** The link, created the first time it is asked for. */
    public function openAccess(): string
    {
        if (! $this->access_token) {
            $this->newAccessToken();
        }

        return $this->linkUrl();
    }

    public function disableAccess(): void
    {
        $this->forceFill(['access_token' => null])->save();
    }

    public function proposals(): HasMany
    {
        return $this->hasMany(Proposal::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(Item::class);
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    /** How "it belongs to everybody" is called: "Ambos" for a couple, "Todos" otherwise. */
    public static function sharedLabel(): string
    {
        return self::count() === 2 ? 'Ambos' : 'Todos';
    }

    /** Whether a spreadsheet cell names the shared owner rather than a person. */
    public static function isSharedName(?string $name): bool
    {
        return in_array(mb_strtolower(trim((string) $name)), ['', 'ambos', 'todos', 'compartido', 'compartidos'], true);
    }
}
