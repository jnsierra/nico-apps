<?php

namespace App\Modules\Dining\Support;

use App\Support\PayerLinks;

/**
 * Where everybody stands once money has moved. Pure arithmetic on integer cents: no database.
 *
 * - balance = paid to the restaurant − their part + given to other diners − received from them.
 *   Positive: they put up more than their part and are owed. Negative: they still owe.
 * - What the restaurant has not been paid yet is one more creditor, so the suggested payments always
 *   say where every peso still owed should go: first to the diners who put money up, the rest to
 *   the restaurant.
 * - Somebody with a link (see PayerLinks) settles only with whoever puts up the money for them, who
 *   deals with the restaurant and the others for both.
 */
final class BillAccounts
{
    /** Stands for the restaurant where a diner id is expected. */
    public const RESTAURANT = 0;

    /**
     * @param  array<int, array{due: int, paid: int, given: int, received: int, balance: int}>  $rows  diner id => their part, paid to the restaurant, given to and received from other diners, balance
     * @param  int  $paid  cents the restaurant has received
     * @param  int  $left  cents the restaurant is still owed (negative: it was paid too much)
     * @param  list<array{from: int, to: int, cents: int}>  $transfers  payments that would settle everything; to = RESTAURANT or a diner
     */
    private function __construct(
        public readonly int $total,
        public readonly array $rows,
        public readonly int $paid,
        public readonly int $left,
        public readonly array $transfers,
    ) {}

    /**
     * @param  array<int, int>  $due  diner id => cents that are theirs to pay, in display order
     * @param  list<array{from: int, to: ?int, cents: int}>  $payments  to null = the restaurant
     * @param  array<int, int>  $links  diner id => who puts up the money for them, as given by PayerLinks::valid()
     */
    public static function compute(int $total, array $due, array $payments, array $links = []): self
    {
        $rows = array_map(fn (int $cents): array => ['due' => $cents, 'paid' => 0, 'given' => 0, 'received' => 0, 'balance' => 0], $due);
        $paid = 0;

        foreach ($payments as $payment) {
            ['from' => $from, 'to' => $to, 'cents' => $cents] = $payment;

            if ($cents <= 0 || ! isset($rows[$from]) || $from === $to || ($to !== null && ! isset($rows[$to]))) {
                continue;
            }

            if ($to === null) {
                $rows[$from]['paid'] += $cents;
                $paid += $cents;
            } else {
                $rows[$from]['given'] += $cents;
                $rows[$to]['received'] += $cents;
            }
        }

        $balance = [];
        foreach ($rows as $id => $row) {
            $rows[$id]['balance'] = $balance[$id] = $row['paid'] - $row['due'] + $row['given'] - $row['received'];
        }

        $debtors = $creditors = [];
        foreach (PayerLinks::fold($balance, $links) as $id => $cents) {
            if ($cents < 0) {
                $debtors[$id] = -$cents;
            } elseif ($cents > 0) {
                $creditors[$id] = $cents;
            }
        }

        // Largest first, and the order of the table on a tie: the result is the same on every load.
        arsort($debtors);
        arsort($creditors);
        $left = $total - $paid;
        if ($left > 0) {
            $creditors[self::RESTAURANT] = $left;
        }

        $transfers = [];
        foreach ($debtors as $from => $owed) {
            foreach ($creditors as $to => $open) {
                if ($owed === 0) {
                    break;
                }
                if ($open === 0) {
                    continue;
                }

                $cents = min($owed, $open);
                $transfers[] = ['from' => $from, 'to' => $to, 'cents' => $cents];
                $owed -= $cents;
                $creditors[$to] -= $cents;
            }
        }

        return new self($total, $rows, $paid, $left, [...$transfers, ...PayerLinks::transfers($balance, $links)]);
    }
}
