<?php

namespace App\Support\Accounts;

use Carbon\CarbonInterface;

/**
 * A module whose events can be crossed with those of the others. This is how Crossings reads trips and
 * bills without either knowing about the other. Registered in AppServiceProvider.
 */
interface EventSource
{
    /** Short and permanent: it is stored. */
    public function key(): string;

    /** @return list<EventAccount> every event, latest first */
    public function all(): array;

    public function find(int $eventId): ?EventAccount;

    /** Writes in the event the lines that leave everybody at zero, marked with the crossing. */
    public function settle(int $eventId, int $crossingId, CarbonInterface $date): void;

    /** Removes the lines settle() wrote, in every event of this source. */
    public function unsettle(int $crossingId): void;

    /** @return array<int, int> member id => the cents settle() brought to zero for that crossing */
    public function settled(int $eventId, int $crossingId): array;
}
