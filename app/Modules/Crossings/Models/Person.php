<?php

namespace App\Modules\Crossings\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** The same somebody across events. A name, not a user: their link is their only key. */
class Person extends Model
{
    protected $table = 'crossing_people';

    protected $fillable = ['name'];

    protected $hidden = ['access_token'];

    /** Who they are in each event. */
    public function members(): HasMany
    {
        return $this->hasMany(Member::class)->orderBy('id');
    }

    /** With money on record they cannot be deleted. */
    public function hasPayments(): bool
    {
        return Payment::where('from_person_id', $this->id)->orWhere('to_person_id', $this->id)->exists();
    }

    /** The person's own page (/g/{token}): their account across every event. */
    public function url(): ?string
    {
        return $this->access_token ? route('crossings.link', $this->access_token) : null;
    }

    public function newAccessToken(): void
    {
        $this->forceFill(['access_token' => Str::random(40)])->save();
    }

    /** The link, created the first time it is asked for. */
    public function openAccess(): ?string
    {
        if (! $this->access_token) {
            $this->newAccessToken();
        }

        return $this->url();
    }

    public function disableAccess(): void
    {
        $this->forceFill(['access_token' => null])->save();
    }
}
