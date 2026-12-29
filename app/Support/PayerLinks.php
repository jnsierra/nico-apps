<?php

namespace App\Support;

/**
 * "Nicolás puts up the money for Diana": one person deals with everybody else on behalf of others, and
 * those settle only with that person. Pure arithmetic on integer cents, shared by trips and restaurant bills.
 *
 * A link never changes what is anybody's part, nor their balance: only who pays whom.
 */
final class PayerLinks
{
    /**
     * The links that mean something. Nobody pays for themselves, both ends must be in the list, and there
     * are no chains: whoever has somebody paying for them pays for nobody.
     *
     * @param  array<int, int|null>  $payers  everybody who can be linked: id => who pays for them (null = themselves)
     * @return array<int, int> id => who pays for them
     */
    public static function valid(array $payers): array
    {
        return array_filter($payers, fn (?int $payer, int $id): bool => $payer !== null && $payer !== $id
            && array_key_exists($payer, $payers) && $payers[$payer] === null, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Moves the balance of everybody linked to whoever pays for them.
     *
     * @param  array<int, int>  $balance  id => cents (positive = is owed)
     * @param  array<int, int>  $links  as given by valid()
     * @return array<int, int> same ids; the linked ones at zero
     */
    public static function fold(array $balance, array $links): array
    {
        foreach ($links as $id => $payer) {
            $balance[$payer] += $balance[$id];
            $balance[$id] = 0;
        }

        return $balance;
    }

    /**
     * What each linked person and whoever pays for them settle between the two.
     *
     * @param  array<int, int>  $balance  before fold()
     * @param  array<int, int>  $links
     * @return list<array{from: int, to: int, cents: int}>
     */
    public static function transfers(array $balance, array $links): array
    {
        $transfers = [];
        foreach ($links as $id => $payer) {
            if ($balance[$id] < 0) {
                $transfers[] = ['from' => $id, 'to' => $payer, 'cents' => -$balance[$id]];
            } elseif ($balance[$id] > 0) {
                $transfers[] = ['from' => $payer, 'to' => $id, 'cents' => $balance[$id]];
            }
        }

        return $transfers;
    }

    /**
     * How a link reads next to somebody's name: "Lo paga Nicolás", or "Pone $ 200.000: lo suyo y lo de
     * Diana". Null when they are in no link.
     *
     * @param  array<int, int>  $links
     * @param  array<int, int>  $parts  id => cents that are theirs
     * @param  array<int, string>  $names
     * @param  callable(int): string  $money
     * @param  string  $verb  on a trip part of it may be paid already: there it is "Responde por"
     * @param  string  $own  "lo tuyo" on a page that talks to them
     */
    public static function note(int $id, array $links, array $parts, array $names, callable $money, string $verb = 'Pone', string $own = 'lo suyo'): ?string
    {
        if (isset($links[$id])) {
            return 'Lo paga '.$names[$links[$id]];
        }

        $others = array_keys($links, $id, true);
        if ($others === []) {
            return null;
        }

        $total = $parts[$id] + array_sum(array_map(fn (int $other): int => $parts[$other], $others));
        $list = array_map(fn (int $other): string => 'lo de '.$names[$other], $others);
        $last = array_pop($list);

        return $verb.' '.$money($total).': '.implode(', ', [$own, ...$list]).' y '.$last;
    }
}
