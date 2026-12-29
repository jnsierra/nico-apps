<?php

namespace App\Modules\Crossings\Support;

use App\Models\Person;
use App\Modules\Crossings\Filament\Resources\Crossings\CrossingResource;
use App\Modules\Crossings\Models\Crossing;
use App\Modules\Crossings\Models\Payment;
use App\Support\Accounts\EventSources;
use App\Support\Accounts\GeneralAccount;
use App\Support\Accounts\GeneralAccounts;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;

/** One person across every event they are in. */
final class PersonAccounts implements GeneralAccounts
{
    public function __construct(private readonly EventSources $sources) {}

    public function forPerson(?int $personId): ?GeneralAccount
    {
        $person = $personId ? Person::find($personId) : null;

        return $person ? $this->for($person) : null;
    }

    public function openCrossing(string $source, int $eventId): ?array
    {
        $crossing = Crossing::open()->whereHas('events', fn (Builder $q) => $q->where('source', $source)->where('event_id', $eventId))->first();

        return $crossing ? ['name' => $crossing->name, 'url' => CrossingResource::getUrl('view', ['record' => $crossing])] : null;
    }

    public function for(Person $person): GeneralAccount
    {
        $names = Person::pluck('name', 'id');
        $crossings = Crossing::open()->with('events')->orderBy('id')->get();
        $crossingOf = [];
        foreach ($crossings as $crossing) {
            foreach ($crossing->events as $event) {
                $crossingOf[$event->key()] = $crossing->name;
            }
        }

        $totals = $events = $payments = $lines = [];

        foreach ($this->sources->of($person->id) as $key => $event) {
            // Usually one member per event; two when somebody also keeps the common fund.
            $mine = array_filter($event->members, fn (array $m): bool => $m['person'] === $person->id);

            $cents = array_sum(array_column($mine, 'cents'));
            $totals[$event->currency] = ($totals[$event->currency] ?? 0) + $cents;
            $events[] = [
                'key' => $key,
                'name' => $event->name,
                'about' => $event->about(),
                'detail' => implode(' · ', array_map(fn (array $m): string => ($m['fund'] ? $m['name'].': ' : '').$m['detail'], $mine)),
                'cents' => $cents,
                'amount' => Money::format(abs($cents), $event->currency),
                'crossing' => $crossingOf[$key] ?? null,
                'on' => $event->date?->timestamp ?? 0,
            ];
        }
        usort($events, fn (array $a, array $b): int => $b['on'] <=> $a['on']);

        foreach ($crossings as $crossing) {
            $accounts = CrossingAccounts::for($crossing);
            foreach ($crossing->payments()->get() as $payment) {
                /** @var Payment $payment */
                $out = $payment->from_person_id === $person->id;
                if (! $out && $payment->to_person_id !== $person->id) {
                    continue;
                }
                $cents = Money::toCents($payment->amount);
                $totals[$crossing->currency] = ($totals[$crossing->currency] ?? 0) + ($out ? $cents : -$cents);
                $payments[] = [
                    'title' => $out ? 'Le pagaste a '.$names[$payment->to_person_id] : 'Te pagó '.$names[$payment->from_person_id],
                    'detail' => $payment->paid_on->translatedFormat('j M Y').' · '.$crossing->name,
                    'amount' => Money::format($cents, $crossing->currency),
                ];
            }
            foreach ($accounts->transfers as $line) {
                if ($line['from'] === $person->id || $line['to'] === $person->id) {
                    $out = $line['from'] === $person->id;
                    $lines[] = [
                        'out' => $out,
                        'other' => $names[$out ? $line['to'] : $line['from']],
                        'amount' => Money::format($line['cents'], $crossing->currency),
                        'crossing' => $crossing->name,
                    ];
                }
            }
        }

        // A currency at zero says nothing next to another that is not.
        $totals = array_filter($totals) ?: array_slice($totals ?: ['COP' => 0], 0, 1);

        return new GeneralAccount(
            $person->name,
            array_values(array_map(fn (int $cents, string $currency): array => ['cents' => $cents, 'amount' => Money::format(abs($cents), $currency)], $totals, array_keys($totals))),
            $events, $payments, $lines,
        );
    }

    /** @return array<int, array<string, int>> person id => currency => cents, in one pass over every event */
    public function balances(): array
    {
        $balances = [];
        $add = function (int $person, string $currency, int $cents) use (&$balances): void {
            $balances[$person][$currency] = ($balances[$person][$currency] ?? 0) + $cents;
        };

        foreach ($this->sources->all() as $event) {
            foreach ($event->members as $member) {
                if ($member['person']) {
                    $add($member['person'], $event->currency, $member['cents']);
                }
            }
        }
        foreach (Crossing::open()->with('payments')->get() as $crossing) {
            foreach ($crossing->payments as $payment) {
                $add($payment->from_person_id, $crossing->currency, Money::toCents($payment->amount));
                $add($payment->to_person_id, $crossing->currency, -Money::toCents($payment->amount));
            }
        }

        return $balances;
    }
}
