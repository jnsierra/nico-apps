<?php

namespace App\Models;

use App\Support\Accounts\EventSources;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Somebody who takes part in trips, events and restaurant bills: the one list all of them pick from. A
 * name, not a user: their link is their only key.
 */
class Person extends Model
{
    protected $fillable = ['name'];

    protected $hidden = ['access_token'];

    protected static function booted(): void
    {
        // Events keep a copy of the name; it is always the one in this list.
        static::updated(function (Person $person): void {
            if ($person->wasChanged('name')) {
                foreach (app(EventSources::class)->sources() as $source) {
                    $source->rename($person->id, $person->name);
                }
            }
        });
    }

    /** The person with that name, whatever the accents and capitals. */
    public static function byName(string $name): ?int
    {
        $plain = fn (string $text): string => Str::of($text)->ascii()->lower()->squish()->toString();

        return static::pluck('name', 'id')->search(fn (string $other): bool => $plain($other) === $plain($name)) ?: null;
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
