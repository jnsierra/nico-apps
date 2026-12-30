<?php

namespace App\Support\Accounts;

use Carbon\CarbonInterface;

/** A payment somebody reported from their link, as the links of who paid and who received show it. */
final class PaymentNotice
{
    /**
     * @param  ?int  $proposalId  null once it is in the accounts
     * @param  int  $target  the event or crossing it is of
     * @param  int  $from  member of the event, or person in a crossing
     * @param  string  $status  "pending" | "rejected" | "approved"
     * @param  ?string  $receipt  see App\Support\Receipts
     */
    public function __construct(
        public readonly ?int $proposalId,
        public readonly int $target,
        public readonly int $from,
        public readonly int $to,
        public readonly CarbonInterface $on,
        public readonly int $cents,
        public readonly string $status,
        public readonly ?string $reviewNote,
        public readonly ?string $receipt,
    ) {}
}
