<?php

namespace App\Support\Accounts;

/** One person across every event they are in, already formatted. Drawn by accounts/_general. */
final class GeneralAccount
{
    /**
     * @param  list<array{cents: int, amount: string}>  $totals  one per currency
     * @param  list<array{key: string, name: string, about: string, detail: string, cents: int, amount: string, crossing: ?string}>  $events
     * @param  list<array{title: string, detail: string, amount: string, receipt: ?string}>  $payments  already made or received in open crossings
     * @param  list<array{key: string, target: string, out: bool, payable: bool, other: string, amount: string, plain: string, currency: string, about: string, notice: bool}>  $lines  what is left to pay or to receive, in open crossings and in events that are in none; payable: this person can report it
     * @param  list<array{key: ?string, target: string, title: string, detail: string, amount: string, status: string, note: ?string, receipt: ?string}>  $reports  payments sent from links; key: what they can still take back
     */
    public function __construct(
        public readonly string $name,
        public readonly array $totals,
        public readonly array $events,
        public readonly array $payments,
        public readonly array $lines,
        public readonly array $reports,
    ) {}

    /** Whether the receipt is of a payment this person made or received. */
    public function hasReceipt(string $name): bool
    {
        return in_array($name, array_column([...$this->payments, ...$this->reports], 'receipt'), true);
    }
}
