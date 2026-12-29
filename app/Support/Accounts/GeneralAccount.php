<?php

namespace App\Support\Accounts;

/** One person across every event they are in, already formatted. Drawn by accounts/_general. */
final class GeneralAccount
{
    /**
     * @param  list<array{cents: int, amount: string}>  $totals  one per currency
     * @param  list<array{key: string, name: string, about: string, detail: string, cents: int, amount: string, crossing: ?string}>  $events
     * @param  list<array{title: string, detail: string, amount: string}>  $payments  already made or received in open crossings
     * @param  list<array{out: bool, other: string, amount: string, crossing: string}>  $lines  what is left to pay or to receive in open crossings
     */
    public function __construct(
        public readonly string $name,
        public readonly array $totals,
        public readonly array $events,
        public readonly array $payments,
        public readonly array $lines,
    ) {}
}
