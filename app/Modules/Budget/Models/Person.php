<?php

namespace App\Modules\Budget\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Somebody the budget belongs to, with their monthly income. A name, not a user. */
class Person extends Model
{
    protected $table = 'budget_people';

    protected $fillable = ['name', 'monthly_income', 'sort_order'];

    protected $attributes = ['monthly_income' => 0];

    protected function casts(): array
    {
        return ['monthly_income' => 'decimal:2'];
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
