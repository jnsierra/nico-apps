<?php

namespace App\Support\Accounts;

/** What a module may ask about its people beyond its own events. Implemented by Crossings. */
interface GeneralAccounts
{
    /** The account across events of whoever that member is; null when nobody has said who they are. */
    public function forMember(string $source, int $memberId): ?GeneralAccount;

    /** @return array{name: string, url: string}|null the open crossing an event is part of */
    public function openCrossing(string $source, int $eventId): ?array;
}
