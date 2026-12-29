<?php

namespace App\Support\Accounts;

/** Every module with events that can be crossed. */
final class EventSources
{
    /** @var array<string, EventSource> */
    private array $sources = [];

    /** @param  iterable<EventSource>  $sources */
    public function __construct(iterable $sources)
    {
        foreach ($sources as $source) {
            $this->sources[$source->key()] = $source;
        }
    }

    /** @return array<string, EventSource> */
    public function sources(): array
    {
        return $this->sources;
    }

    /** @return array<string, EventAccount> "trip:5" => account */
    public function all(): array
    {
        $events = [];
        foreach ($this->sources as $source) {
            foreach ($source->all() as $event) {
                $events[$event->key()] = $event;
            }
        }

        return $events;
    }

    /** @return array<string, EventAccount> the events of one person */
    public function of(int $personId): array
    {
        $events = [];
        foreach ($this->sources as $source) {
            foreach ($source->eventsOf($personId) as $id) {
                $event = $source->find($id);
                $events[$event->key()] = $event;
            }
        }

        return $events;
    }

    public function find(string $source, int $eventId): ?EventAccount
    {
        return ($this->sources[$source] ?? null)?->find($eventId);
    }
}
