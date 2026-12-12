<?php

namespace App\Modules\Dining\Models;

use App\Modules\Dining\Support\BillSplit;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A restaurant bill. Who pays how much is never stored: BillSplit works it out on every load. */
class Bill extends Model
{
    protected $table = 'dining_bills';

    protected $fillable = ['name', 'eaten_on', 'amount', 'tip', 'notes'];

    protected $attributes = ['tip' => 0];

    protected function casts(): array
    {
        return ['eaten_on' => 'date', 'amount' => 'decimal:2', 'tip' => 'decimal:2'];
    }

    public function diners(): HasMany
    {
        return $this->hasMany(Diner::class)->orderBy('sort_order')->orderBy('id');
    }

    public function covers(): HasMany
    {
        return $this->hasMany(Cover::class)->orderBy('id');
    }

    /** What is split: the bill plus the tip. */
    public function totalCents(): int
    {
        return Money::toCents($this->amount) + Money::toCents($this->tip);
    }

    public function split(): BillSplit
    {
        $diners = [];
        foreach ($this->diners as $position => $diner) {
            $diners[$diner->id] = ['pays' => $diner->pays, 'seats' => Money::scale($diner->seats, 2), 'order' => $position];
        }

        return BillSplit::compute($this->totalCents(), $diners, $this->covers->map(fn (Cover $cover): array => [
            'payer' => $cover->payer_id, 'diner' => $cover->diner_id, 'percent' => Money::scale($cover->percent, 2),
        ])->all());
    }
}
