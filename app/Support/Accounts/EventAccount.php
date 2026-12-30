<?php

namespace App\Support\Accounts;

use Carbon\CarbonInterface;

/** Where everybody stands in one event (a trip, a restaurant bill), whatever module keeps it. */
final class EventAccount
{
    /**
     * @param  string  $source  EventSource::key()
     * @param  string  $kind  "Viaje", "Evento", "Restaurante"
     * @param  array<int, array{name: string, cents: int, detail: string, fund: bool, person: ?int}>  $members  by their id in the event; cents > 0 = is owed; person: who they are, or who keeps the fund
     * @param  ?string  $blocked  why it cannot be crossed yet; null = it can
     * @param  int  $pending  movements sent by participants, waiting for approval
     * @param  string  $url  its page in the panel
     * @param  list<array{from: int, to: int, cents: int, notice: bool}>  $transfers  who should pay whom, by member; notice: one is waiting for approval
     */
    public function __construct(
        public readonly string $source,
        public readonly int $id,
        public readonly string $name,
        public readonly string $kind,
        public readonly ?CarbonInterface $date,
        public readonly string $currency,
        public readonly array $members,
        public readonly ?string $blocked,
        public readonly int $pending,
        public readonly string $url,
        public readonly array $transfers = [],
    ) {}

    /** "trip:5": what forms use to name an event. */
    public function key(): string
    {
        return $this->source.':'.$this->id;
    }

    public function isSettled(): bool
    {
        return array_filter(array_column($this->members, 'cents')) === [];
    }

    /** "Viaje · 20 dic 2026". */
    public function about(): string
    {
        return $this->kind.($this->date ? ' · '.$this->date->translatedFormat('j M Y') : '');
    }
}
