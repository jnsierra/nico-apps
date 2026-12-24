<?php

namespace App\Modules\Trips\Support;

use App\Modules\Trips\Models\Participant;
use App\Modules\Trips\Models\Trip;
use App\Support\Money;
use Carbon\CarbonImmutable;

/**
 * The accounts of a trip as they stood at the end of one day, already formatted: who was settled up and
 * who was not. Only expenses and payments dated up to that day count, whenever they were written down.
 */
final class AccountAsOf
{
    /**
     * @param  bool  $empty  nothing dated up to that day: nobody owed, but there was nothing to owe either
     * @param  array<int, array{name: string, cents: int, amount: string}>  $people  by participant id; cents > 0 = was owed
     * @param  list<array{from_id: int, to_id: int, from: string, to: string, amount: string}>  $transfers  what was still to be paid
     * @param  int  $debtors  people who owed something
     * @param  string  $owed  what they owed together
     */
    private function __construct(
        public readonly CarbonImmutable $date,
        public readonly string $day,
        public readonly bool $empty,
        public readonly array $people,
        public readonly array $transfers,
        public readonly int $debtors,
        public readonly string $owed,
    ) {}

    /** @param  mixed  $date  as typed or as it came in the URL; see date() */
    public static function for(Trip $trip, mixed $date): self
    {
        $date = self::date($date, $trip);
        $settlement = $trip->settlement($date);
        $money = fn (int $cents): string => Money::format($cents, $trip->base_currency);
        $names = $trip->participants()->pluck('name', 'id');

        $people = $trip->people()->get()->mapWithKeys(fn (Participant $p): array => [$p->id => [
            'name' => $p->name,
            'cents' => $settlement->balance[$p->id],
            'amount' => $money(abs($settlement->balance[$p->id])),
        ]])->all();
        $debts = array_filter(array_column($people, 'cents'), fn (int $cents): bool => $cents < 0);

        return new self(
            $date,
            $date->translatedFormat('j M Y'),
            $settlement->total === 0 && array_sum($settlement->sent) === 0,
            $people,
            array_map(fn (array $t): array => [
                'from_id' => $t['from'],
                'to_id' => $t['to'],
                'from' => $names[$t['from']],
                'to' => $names[$t['to']],
                'amount' => $money($t['cents']),
            ], $settlement->transfers),
            count($debts),
            $money(-array_sum($debts)),
        );
    }

    /** "2026-12-20" to a date; anything else is the first day of the trip, or today when it has none. */
    public static function date(mixed $text, Trip $trip): CarbonImmutable
    {
        if (is_string($text) && preg_match('/^(20\d\d)-(\d\d)-(\d\d)$/', $text, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return CarbonImmutable::parse($text);
        }

        return CarbonImmutable::parse($trip->start_date ?? today())->startOfDay();
    }

    /** @return list<array{from_id: int, to_id: int, from: string, to: string, amount: string}> */
    public function transfersOf(int $participantId): array
    {
        return array_values(array_filter($this->transfers, fn (array $t): bool => in_array($participantId, [$t['from_id'], $t['to_id']], true)));
    }
}
