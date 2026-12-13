<?php

namespace App\Modules\Budget\Support;

use App\Support\Allocation;

/**
 * What each relative accounts for in a month. An expense is divided in equal parts among the
 * relatives ticked on it; one with nobody ticked is counted apart. Pure arithmetic on integer cents.
 */
final class MemberShares
{
    /**
     * @param  list<array{id: int, name: string, cents: int, count: int}>  $rows  only relatives with an expense, in their order
     * @param  int  $untagged  cents of the expenses with nobody ticked
     */
    private function __construct(
        public readonly array $rows,
        public readonly int $tagged,
        public readonly int $untagged,
    ) {}

    /**
     * @param  array<int, string>  $members  id => name, in order
     * @param  list<array{cents: int, members?: list<int>}>  $expenses
     */
    public static function compute(array $members, array $expenses): self
    {
        $order = array_flip(array_keys($members));
        $cents = $count = [];
        $tagged = $untagged = 0;

        foreach ($expenses as $expense) {
            // A relative that is not in the list (deleted meanwhile) takes no part.
            $present = array_values(array_unique(array_filter($expense['members'] ?? [], fn (int $id): bool => isset($members[$id]))));

            if ($present === []) {
                $untagged += $expense['cents'];

                continue;
            }

            $tagged += $expense['cents'];
            // A cent that cannot be divided goes to whoever comes first in the list.
            foreach (Allocation::byWeight($expense['cents'], array_fill_keys($present, 100), $order) as $id => $part) {
                $cents[$id] = ($cents[$id] ?? 0) + $part;
                $count[$id] = ($count[$id] ?? 0) + 1;
            }
        }

        $rows = [];
        foreach ($members as $id => $name) {
            if (isset($count[$id])) {
                $rows[] = ['id' => $id, 'name' => $name, 'cents' => $cents[$id], 'count' => $count[$id]];
            }
        }

        return new self($rows, $tagged, $untagged);
    }
}
