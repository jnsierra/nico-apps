<?php

namespace App\Modules\Trips\Support;

use App\Modules\Trips\Enums\ExpenseCategory;
use App\Modules\Trips\Enums\ProposalKind;
use App\Modules\Trips\Models\Trip;
use App\Support\Money;
use App\Support\PayerLinks;
use Illuminate\Support\Collection;

/** Everything the settlement screen and the read-only page show, already formatted. */
final class TripSummary
{
    /**
     * @param  list<array{label: string, value: string}>  $totals
     * @param  list<array{id: int, name: string, weight: string, is_me: bool, paid: string, share: string, settled: string, balance: string, cents: int, link: ?string}>  $balances
     * @param  list<array{id: int|null, fixed: bool, notice: bool, from_id: int, to_id: int, from: string, to: string, amount: string, cents: int}>  $transfers  fixed by hand first, then the automatic ones
     * @param  list<array{label: string, amount: string, percent: int}>  $categories
     */
    private function __construct(
        public readonly Trip $trip,
        public readonly array $totals,
        public readonly array $balances,
        public readonly array $transfers,
        public readonly array $categories,
        public readonly bool $hasPayments,
        public readonly Collection $expenses,
        /** @var array{name: string, cash: string, cents: int, spent: string, contributions: list<array{name: string, amount: string}>}|null */
        public readonly ?array $fund = null,
        public readonly bool $hasAdjustments = false,
        /** Expenses and payments sent by participants, waiting for the owner. */
        public readonly int $pendingProposals = 0,
        /** False when the only lines left are between somebody and whoever pays for them. */
        public readonly bool $hasTable = false,
    ) {}

    public static function for(Trip $trip): self
    {
        $currency = $trip->base_currency;
        $money = fn (int $cents): string => Money::format($cents, $currency);

        $participants = $trip->participants()->get()->keyBy('id');
        $settlement = $trip->settlement();
        $totalWeight = $trip->totalWeight();
        $expenses = $trip->expenses()->with(['paidBy', 'payers.participant'])->orderByDesc('spent_on')->orderByDesc('id')->get();

        $totals = [
            ['label' => 'Total del '.$trip->kind->noun(), 'value' => $money($settlement->total)],
            ['label' => 'Por persona', 'value' => $totalWeight > 0 ? $money(intdiv($settlement->total * 100 + intdiv($totalWeight, 2), $totalWeight)) : '—'],
            ['label' => 'Gastos registrados', 'value' => (string) $expenses->count()],
            ['label' => 'Por pagar entre todos', 'value' => $money($settlement->pendingCents())],
        ];

        $names = $participants->pluck('name', 'id')->all();
        $balances = $participants->where('is_fund', false)->map(fn ($p): array => [
            'id' => $p->id,
            'name' => $p->name,
            'weight' => Money::formatWeight(Money::scale($p->weight, 2)),
            'is_me' => $p->is_me,
            'paid' => $money($settlement->paid[$p->id]),
            'share' => $money($settlement->share[$p->id]),
            // Net of what they already handed over (+) or got back (−) in payments.
            'settled' => $money($settlement->sent[$p->id] - $settlement->received[$p->id]),
            'balance' => $money($settlement->balance[$p->id]),
            'cents' => $settlement->balance[$p->id],
            'link' => PayerLinks::note($p->id, $settlement->links, $settlement->share, $names, $money, 'Responde por'),
        ])->values()->all();

        // Payments a participant says they already made, not approved yet: "from-to" => receipt.
        $pending = $trip->proposals()->pending()->get(['kind', 'from_participant_id', 'to_participant_id', 'receipt']);
        $notices = $pending->where('kind', ProposalKind::Payment)
            ->mapWithKeys(fn ($p): array => ["{$p->from_participant_id}-{$p->to_participant_id}" => $p->receipt]);

        $transfers = array_map(fn (array $t): array => [
            'id' => $t['id'] ?? null,
            'fixed' => array_key_exists('id', $t),
            'notice' => $notices->has("{$t['from']}-{$t['to']}"),
            'receipt' => $notices->get("{$t['from']}-{$t['to']}"),
            'from_id' => $t['from'],
            'to_id' => $t['to'],
            'from' => $participants[$t['from']]->name,
            'to' => $participants[$t['to']]->name,
            'amount' => $money($t['cents']),
            'cents' => $t['cents'],
        ], [...$settlement->fixed, ...$settlement->transfers]);

        $categories = [];
        foreach ($trip->categoryTotals() as $category => $cents) {
            $categories[] = [
                'label' => $trip->kind->categoryLabel(ExpenseCategory::from($category)),
                'amount' => $money($cents),
                'percent' => $settlement->total > 0 ? (int) round($cents * 100 / $settlement->total) : 0,
            ];
        }

        $fund = null;
        if ($bag = $participants->firstWhere('is_fund', true)) {
            $payments = $trip->payments()->get();
            // In the fund's hands: what came in, less what it paid back and what it spent.
            $cash = -$settlement->balance[$bag->id];

            $fund = [
                'name' => $bag->name,
                'cash' => $money(abs($cash)),
                'cents' => $cash,
                'spent' => $money($settlement->paid[$bag->id]),
                'contributions' => $participants->where('is_fund', false)->map(fn ($p): array => [
                    'name' => $p->name,
                    'cents' => $payments->where('from_participant_id', $p->id)->where('to_participant_id', $bag->id)->sum(fn ($x): int => Money::toCents($x->amount))
                        - $payments->where('from_participant_id', $bag->id)->where('to_participant_id', $p->id)->sum(fn ($x): int => Money::toCents($x->amount)),
                ])->filter(fn (array $c): bool => $c['cents'] !== 0)
                    ->map(fn (array $c): array => ['name' => $c['name'], 'amount' => $money($c['cents'])])->values()->all(),
            ];
        }

        return new self($trip, $totals, $balances, $transfers, $categories, $trip->payments()->exists(), $expenses, $fund, $settlement->fixed !== [], $pending->count(), array_filter($settlement->groupedBalance()) !== []);
    }
}
