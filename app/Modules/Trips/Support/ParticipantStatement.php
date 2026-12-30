<?php

namespace App\Modules\Trips\Support;

use App\Modules\Trips\Enums\ProposalKind;
use App\Modules\Trips\Enums\ProposalStatus;
use App\Modules\Trips\Models\Participant;
use App\Modules\Trips\Models\Proposal;
use App\Modules\Trips\Models\Trip;
use App\Support\Money;
use App\Support\PayerLinks;

/** Everything a participant's own page (/p/{token}) shows, already formatted. */
final class ParticipantStatement
{
    /**
     * @param  array{cents: int, amount: string, paid: string, share: string, sent: string, received: string, link: ?string}  $account
     * @param  list<array{out: bool, other_id: int, other: string, amount: string, plain: string, notice: bool, receipt: ?string}>  $lines  settlement transfers this participant is part of
     * @param  list<array{id: int, pending: bool, title: string, detail: string, amount: string, review_note: ?string, receipt: ?string}>  $sent  what they reported: waiting or rejected
     * @param  list<array{title: string, detail: string, amount: string, receipt: ?string}>  $movements  expenses they paid and payments they made or got
     * @param  array<int, array{name: string, weight: string}>  $people  id => who an expense can be split among, with their trip weight written the local way ("2,25")
     * @param  array<int, string>  $payers  id => name, who can have paid (people and the fund)
     */
    private function __construct(
        public readonly Participant $participant,
        public readonly Trip $trip,
        public readonly TripSummary $summary,
        public readonly array $account,
        public readonly array $lines,
        public readonly array $sent,
        public readonly array $movements,
        public readonly array $people,
        public readonly array $payers,
        public readonly bool $canSend,
    ) {}

    public static function for(Participant $participant): self
    {
        $trip = $participant->trip;
        $id = $participant->id;
        $money = fn (int $cents): string => Money::format($cents, $trip->base_currency);
        $date = fn ($day): string => $day->translatedFormat('j M Y');

        $summary = TripSummary::for($trip);
        $settlement = $trip->settlement();
        $names = $trip->participants()->pluck('name', 'id');

        $account = [
            'cents' => $settlement->balance[$id],
            'amount' => $money(abs($settlement->balance[$id])),
            'paid' => $money($settlement->paid[$id]),
            'share' => $money($settlement->share[$id]),
            'sent' => $money($settlement->sent[$id]),
            'received' => $money($settlement->received[$id]),
            'link' => PayerLinks::note($id, $settlement->links, $settlement->share, $names->all(), $money, 'Respondes por', 'lo tuyo'),
        ];

        $lines = [];
        foreach ($summary->transfers as $transfer) {
            if ($transfer['from_id'] !== $id && $transfer['to_id'] !== $id) {
                continue;
            }
            $out = $transfer['from_id'] === $id;
            $lines[] = [
                'out' => $out,
                'other_id' => $out ? $transfer['to_id'] : $transfer['from_id'],
                'other' => $out ? $transfer['to'] : $transfer['from'],
                'amount' => $transfer['amount'],
                'plain' => Money::plain($transfer['cents']),
                'notice' => $transfer['notice'],
                'receipt' => $transfer['receipt'],
            ];
        }

        $proposals = $trip->proposals()->where('participant_id', $id)
            ->whereIn('status', [ProposalStatus::Pending->value, ProposalStatus::Rejected->value])
            ->orderByDesc('id')->limit(40)->get();

        $sent = $proposals->map(fn (Proposal $p): array => [
            'id' => $p->id,
            'pending' => $p->isPending(),
            'title' => $p->kind === ProposalKind::Payment
                ? 'Pago a '.($names[$p->to_participant_id] ?? '—')
                : (string) $p->description,
            'detail' => $date($p->happened_on).($p->kind === ProposalKind::Expense
                ? ' · pagó '.self::paidBy($p, $names->all()).' · '.self::among($p->split, $names->all())
                : ''),
            'amount' => $money(Money::toCents($p->amount)),
            'review_note' => $p->review_note,
            'receipt' => $p->receipt,
        ])->all();

        // The owner's notes on expenses and payments are theirs: not shown here.
        $movements = [];
        foreach ($summary->expenses as $expense) {
            $put = $expense->paidCents()[$id] ?? null;
            if ($put === null) {
                continue;
            }
            $movements[] = [
                'on' => $expense->spent_on,
                'title' => $expense->description,
                'detail' => $date($expense->spent_on).($expense->payers->isEmpty()
                    ? ' · gasto que pagaste'
                    : ' · pusiste '.$money($put).' de '.$money(Money::toCents($expense->base_amount))),
                'amount' => $money($put),
                'receipt' => null,
            ];
        }
        foreach ($trip->payments()->get() as $payment) {
            if ($payment->from_participant_id !== $id && $payment->to_participant_id !== $id) {
                continue;
            }
            $gave = $payment->from_participant_id === $id;
            $movements[] = [
                'on' => $payment->paid_on,
                'title' => $payment->crossing_id ? 'Cruce de cuentas con '.$names[$gave ? $payment->to_participant_id : $payment->from_participant_id]
                    : ($gave ? 'Le pagaste a '.$names[$payment->to_participant_id] : 'Te pagó '.$names[$payment->from_participant_id]),
                'detail' => $date($payment->paid_on).($payment->crossing_id ? ' · se saldó junto con otros eventos' : ' · pago'),
                'amount' => $money(Money::toCents($payment->amount)),
                'receipt' => $payment->receipt,
            ];
        }
        usort($movements, fn (array $a, array $b): int => $b['on'] <=> $a['on']);

        return new self(
            $participant, $trip, $summary, $account, $lines, $sent,
            array_map(fn (array $m): array => array_diff_key($m, ['on' => 0]), $movements),
            $trip->people()->get()->mapWithKeys(fn (Participant $p): array => [$p->id => [
                'name' => $p->name,
                'weight' => Money::formatWeight(Money::scale($p->weight, 2)),
            ]])->all(),
            $names->all(),
            $proposals->where('status', ProposalStatus::Pending)->count() < Proposal::MAX_PENDING,
        );
    }

    /** Whether the receipt is of a payment this participant made or received. */
    public function hasReceipt(string $name): bool
    {
        return in_array($name, array_column([...$this->lines, ...$this->sent, ...$this->movements], 'receipt'), true);
    }

    /** Who paid a reported expense: "Diana" or "Diana $ 60.000, Carol $ 40.000". */
    public static function paidBy(Proposal $proposal, array $names): string
    {
        if (! $proposal->payers) {
            return $names[$proposal->from_participant_id] ?? '—';
        }

        $parts = [];
        foreach ($proposal->payers as $id => $amount) {
            $parts[] = ($names[$id] ?? '—').' '.Money::format(Money::toCents($amount), $proposal->trip->base_currency);
        }

        return implode(', ', $parts);
    }

    /**
     * "entre Nicolás (1,5), Diana (1,25)".
     *
     * @param  array<int, string>|null  $split  participant id => people they pay for in the expense
     */
    public static function among(?array $split, array $names): string
    {
        if ($split === null) {
            return 'entre todos';
        }

        $parts = [];
        foreach ($split as $id => $weight) {
            $parts[] = ($names[$id] ?? '—').' ('.Money::formatWeight(Money::scale($weight, 2)).')';
        }

        return 'entre '.implode(', ', $parts);
    }
}
