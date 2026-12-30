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

    /** @return list<int> the events a person is in, or keeps the common fund of */
    public function eventsOf(int $personId): array;

    /** Says who a member is, and gives them that person's name. */
    public function assign(int $memberId, ?int $personId): void;

    /** Puts a person's new name on every member they are. */
    public function rename(int $personId, string $name): void;

    /** Members nobody has said who they are: those of before there was a list of people. */
    public function unassigned(): int;

    /** Writes in the event the lines that leave everybody at zero, marked with the crossing. */
    public function settle(int $eventId, int $crossingId, CarbonInterface $date): void;

    /** Removes the lines settle() wrote, in every event of this source. */
    public function unsettle(int $crossingId): void;

    /** @return array<int, int> member id => the cents settle() brought to zero for that crossing */
    public function settled(int $eventId, int $crossingId): array;

    /**
     * Keeps a payment a person reported from their link until the owner approves it. Changes no account.
     *
     * @param  array{from: int, to: int, amount: string, happened_on: string, notes: ?string, receipt: ?string, nonce: string}  $payment  from, to: members of the event
     */
    public function propose(int $eventId, int $personId, array $payment): void;

    /** Takes back a payment that person reported, while it waits for approval. */
    public function withdraw(int $personId, int $proposalId): bool;

    /**
     * Payments to show on a person's link: reported by them (waiting or refused), reported as paid to them
     * (waiting), and those in the accounts, made or received, that have a receipt.
     *
     * @return list<PaymentNotice>
     */
    public function notices(int $personId): array;
}
