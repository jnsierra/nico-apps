<?php

namespace App\Modules\Crossings\Support;

use App\Modules\Crossings\Models\Member;
use App\Modules\Crossings\Models\Person;
use App\Support\Accounts\EventAccount;
use App\Support\Accounts\EventSources;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Who each participant of each event is. */
final class Mapping
{
    /** What a form sends instead of a person's id: a new person with the name used in the event. */
    public const NEW = 'new';

    /** @return array<int, int> member id => person id */
    public static function of(EventAccount $event): array
    {
        return Member::where('source', $event->source)->where('event_id', $event->id)->pluck('person_id', 'member_id')->all();
    }

    /** The person with that name, whatever the accents and capitals. */
    public static function byName(string $name): ?int
    {
        return Person::pluck('name', 'id')->search(fn (string $other): bool => self::plain($other) === self::plain($name)) ?: null;
    }

    private static function plain(string $name): string
    {
        return Str::of($name)->ascii()->lower()->squish()->toString();
    }

    /** @param  array<int, mixed>  $choices  member id => person id, NEW, or blank for nobody */
    public static function save(EventAccount $event, array $choices): void
    {
        DB::transaction(function () use ($event, $choices): void {
            foreach ($event->members as $id => $member) {
                if (! array_key_exists($id, $choices)) {
                    continue;
                }

                $person = $choices[$id] === self::NEW
                    ? self::byName($member['name']) ?? Person::create(['name' => trim($member['name'])])->id
                    : $choices[$id];

                if (blank($person)) {
                    Member::where('source', $event->source)->where('member_id', $id)->delete();
                } else {
                    Member::updateOrCreate(['source' => $event->source, 'member_id' => $id], ['event_id' => $event->id, 'person_id' => (int) $person]);
                }
            }
        });
    }

    /**
     * Everybody nobody has mapped yet, to the person with their name, created if there is none. The
     * common fund is left out: who keeps its money cannot be guessed.
     *
     * @return int how many were mapped
     */
    public static function byNames(): int
    {
        $count = 0;
        foreach (app(EventSources::class)->all() as $event) {
            $missing = array_filter(array_diff_key($event->members, self::of($event)), fn (array $m): bool => ! $m['fund']);
            self::save($event, array_map(fn (): string => self::NEW, $missing));
            $count += count($missing);
        }

        return $count;
    }
}
