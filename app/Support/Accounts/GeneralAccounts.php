<?php

namespace App\Support\Accounts;

/** What a module may ask about its people beyond its own events. Implemented by Crossings. */
interface GeneralAccounts
{
    /** A person's account across events; null for a member nobody has said who they are. */
    public function forPerson(?int $personId): ?GeneralAccount;

    /** @return array{name: string, url: string}|null the open crossing an event is part of */
    public function openCrossing(string $source, int $eventId): ?array;
}
