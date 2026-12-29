<?php

namespace App\Modules\Crossings\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** "The Nico of that dinner is Nicolás": a participant or diner of an event, and the person they are. */
class Member extends Model
{
    protected $table = 'crossing_members';

    protected $fillable = ['person_id', 'source', 'event_id', 'member_id'];

    protected function casts(): array
    {
        return ['event_id' => 'integer', 'member_id' => 'integer'];
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }
}
