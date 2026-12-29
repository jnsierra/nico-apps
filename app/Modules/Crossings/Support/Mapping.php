<?php

namespace App\Modules\Crossings\Support;

use App\Models\Person;
use App\Support\Accounts\EventAccount;
use App\Support\Accounts\EventSources;
use Illuminate\Support\Facades\DB;

/** Says who the participants of an event are, for those from before there was a list of people. */
final class Mapping
{
    /** What a form sends instead of a person's id: a new person with the name used in the event. */
    public const NEW = 'new';

    /** @param  array<int, mixed>  $choices  member id => person id, NEW, or blank for nobody */
    public static function save(EventAccount $event, array $choices): void
    {
        DB::transaction(function () use ($event, $choices): void {
            foreach ($event->members as $id => $member) {
                if (! array_key_exists($id, $choices)) {
                    continue;
                }

                $person = $choices[$id] === self::NEW
                    ? Person::byName($member['name']) ?? Person::create(['name' => trim($member['name'])])->id
                    : (filled($choices[$id]) ? (int) $choices[$id] : null);

                if ($person !== $member['person']) {
                    app(EventSources::class)->sources()[$event->source]->assign($id, $person);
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
            $taken = array_filter(array_column($event->members, 'person'));
            $missing = [];
            foreach ($event->members as $id => $member) {
                // Two people with the same name in one event are not the same person: only the first is guessed.
                $key = Person::byName($member['name']) ?? mb_strtolower($member['name']);
                if (! $member['fund'] && ! $member['person'] && ! in_array($key, $taken, true)) {
                    $missing[$id] = $member;
                    $taken[] = $key;
                }
            }
            self::save($event, array_map(fn (): string => self::NEW, $missing));
            $count += count($missing);
        }

        return $count;
    }
}
