<?php

namespace App\Support\Accounts;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** What a module may ask about its people beyond its own events. Implemented by Crossings. */
interface GeneralAccounts
{
    /** A person's account across events; null for a member nobody has said who they are. */
    public function forPerson(?int $personId): ?GeneralAccount;

    /** @return array{name: string, url: string}|null the open crossing an event is part of */
    public function openCrossing(string $source, int $eventId): ?array;

    /**
     * A payment sent from a link, of one of the lines of the general account. It waits for the owner's
     * approval and changes nothing until then. Returns what to tell whoever sent it.
     *
     * @throws ValidationException in the "general" bag
     */
    public function reportPayment(int $personId, Request $request): string;

    /** Takes back a payment not reviewed yet; $key as in GeneralAccount::$reports. */
    public function withdrawPayment(int $personId, string $key): bool;
}
