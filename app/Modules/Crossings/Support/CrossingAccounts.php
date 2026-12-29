<?php

namespace App\Modules\Crossings\Support;

use App\Modules\Crossings\Models\Crossing;
use App\Modules\Crossings\Models\CrossingEvent;
use App\Modules\Crossings\Models\Member;
use App\Modules\Crossings\Models\Payment;
use App\Support\Accounts\EventAccount;
use App\Support\Accounts\EventSources;
use App\Support\Money;

/**
 * Where everybody stands in a crossing. Open: read from its events as they are now. Closed: what its
 * events owed when it closed, so what happens in them afterwards does not change it.
 */
final class CrossingAccounts
{
    /**
     * @param  array<string, EventAccount>  $events  "trip:5" => account; without the deleted ones
     * @param  array<int, array<string, int>>  $parts  person id => event key => cents
     * @param  array<int, int>  $balance  person id => cents, once the payments of the crossing count
     * @param  list<string>  $problems  why nobody can pay yet
     * @param  list<array{from: int, to: int, cents: int, chosen: bool}>  $transfers
     */
    private function __construct(
        public readonly array $events,
        public readonly array $parts,
        public readonly array $balance,
        public readonly array $problems,
        public readonly array $transfers,
        public readonly int $paid,
    ) {}

    public static function for(Crossing $crossing): self
    {
        $sources = app(EventSources::class);
        $events = $parts = $problems = [];

        foreach ($crossing->events()->get() as $row) {
            /** @var CrossingEvent $row */
            $event = $sources->find($row->source, $row->event_id);
            if (! $event) {
                continue;
            }
            $events[$event->key()] = $event;

            $people = Member::where('source', $row->source)->where('event_id', $row->event_id)->pluck('person_id', 'member_id');
            $cents = $crossing->isOpen()
                ? array_map(fn (array $member): int => $member['cents'], $event->members)
                : $sources->sources()[$row->source]->settled($row->event_id, $crossing->id);

            $unknown = [];
            foreach ($cents as $memberId => $amount) {
                if ($person = $people[$memberId] ?? null) {
                    $parts[$person][$event->key()] = ($parts[$person][$event->key()] ?? 0) + $amount;
                } elseif ($amount !== 0) {
                    $unknown[] = $event->members[$memberId]['name'] ?? '—';
                }
            }

            if ($crossing->isOpen()) {
                if ($event->blocked) {
                    $problems[] = "{$event->name}: {$event->blocked}";
                }
                if ($event->currency !== $crossing->currency) {
                    $problems[] = "{$event->name} está en {$event->currency} y este cruce es en {$crossing->currency}.";
                }
                if ($unknown) {
                    $problems[] = "{$event->name}: falta decir quién es ".implode(', ', $unknown).' en «Participantes por evento».';
                }
            }
        }

        $balance = array_map(array_sum(...), $parts);
        $paid = 0;
        foreach ($crossing->payments()->get() as $payment) {
            /** @var Payment $payment */
            $cents = Money::toCents($payment->amount);
            $balance[$payment->from_person_id] = ($balance[$payment->from_person_id] ?? 0) + $cents;
            $balance[$payment->to_person_id] = ($balance[$payment->to_person_id] ?? 0) - $cents;
            $paid += $cents;
        }
        ksort($balance);

        return new self(
            $events, $parts, $balance, $problems,
            $crossing->isOpen() && ! $problems ? CrossingPlan::transfers($balance, $crossing->choices()->pluck('to_person_id', 'person_id')->all()) : [],
            $paid,
        );
    }

    public function isSettled(): bool
    {
        return $this->events !== [] && ! $this->problems && array_filter($this->balance) === [];
    }

    public function pending(): int
    {
        return array_sum(array_column($this->transfers, 'cents'));
    }
}
