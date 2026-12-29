<?php

namespace App\Modules\Crossings\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An event included in a crossing. */
class CrossingEvent extends Model
{
    public $timestamps = false;

    protected $table = 'crossing_events';

    protected $fillable = ['source', 'event_id'];

    protected function casts(): array
    {
        return ['event_id' => 'integer'];
    }

    public function crossing(): BelongsTo
    {
        return $this->belongsTo(Crossing::class);
    }

    public function key(): string
    {
        return $this->source.':'.$this->event_id;
    }
}
