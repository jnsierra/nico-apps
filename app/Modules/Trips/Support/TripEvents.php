<?php

namespace App\Modules\Trips\Support;

use App\Modules\Trips\Enums\ProposalKind;
use App\Modules\Trips\Enums\ProposalStatus;
use App\Modules\Trips\Enums\TripKind;
use App\Modules\Trips\Filament\Resources\Trips\TripResource;
use App\Modules\Trips\Models\Participant;
use App\Modules\Trips\Models\Payment;
use App\Modules\Trips\Models\Proposal;
use App\Modules\Trips\Models\Trip;
use App\Support\Accounts\EventAccount;
use App\Support\Accounts\EventSource;
use App\Support\Accounts\PaymentNotice;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/** Trips and events, as Crossings sees them. */
final class TripEvents implements EventSource
{
    public const KEY = 'trip';

    public function key(): string
    {
        return self::KEY;
    }

    public function all(): array
    {
        return Trip::orderByDesc('start_date')->orderByDesc('id')->get()->map($this->account(...))->all();
    }

    public function find(int $eventId): ?EventAccount
    {
        $trip = Trip::find($eventId);

        return $trip ? $this->account($trip) : null;
    }

    private function account(Trip $trip): EventAccount
    {
        $settlement = $trip->settlement();
        $proposals = $trip->proposals()->pending()->get();
        $notices = $proposals->where('kind', ProposalKind::Payment)
            ->mapWithKeys(fn (Proposal $p): array => ["{$p->from_participant_id}-{$p->to_participant_id}" => true]);
        $money = fn (int $cents): string => Money::format($cents, $trip->base_currency);

        return new EventAccount(
            self::KEY,
            $trip->id,
            $trip->name,
            $trip->kind === TripKind::Event ? 'Evento' : 'Viaje',
            $trip->start_date,
            $trip->base_currency,
            $trip->participants()->get()->mapWithKeys(fn (Participant $p): array => [$p->id => [
                'name' => $p->name,
                'cents' => $settlement->balance[$p->id],
                'detail' => 'Pagado: '.$money($settlement->paid[$p->id]).' · Parte: '.$money($settlement->share[$p->id]),
                'fund' => $p->is_fund,
                'person' => $p->person_id,
            ]])->all(),
            null,
            $proposals->count(),
            TripResource::getUrl('settlement', ['record' => $trip]),
            array_map(fn (array $t): array => [
                'from' => $t['from'], 'to' => $t['to'], 'cents' => $t['cents'], 'notice' => $notices->has("{$t['from']}-{$t['to']}"),
            ], [...$settlement->fixed, ...$settlement->transfers]),
        );
    }

    public function eventsOf(int $personId): array
    {
        return Participant::where('person_id', $personId)->distinct()->pluck('trip_id')->all();
    }

    public function assign(int $memberId, ?int $personId): void
    {
        // The model takes the name from the person.
        Participant::findOrFail($memberId)->update(['person_id' => $personId]);
    }

    public function rename(int $personId, string $name): void
    {
        Participant::where('person_id', $personId)->where('is_fund', false)->update(['name' => $name]);
    }

    public function unassigned(): int
    {
        return Participant::whereNull('person_id')->where('is_fund', false)->count();
    }

    public function settle(int $eventId, int $crossingId, CarbonInterface $date): void
    {
        // Read before writing: a payment uses up the lines agreed by hand (Payment::booted).
        $settlement = Trip::findOrFail($eventId)->settlement();

        foreach ([...$settlement->fixed, ...$settlement->transfers] as $transfer) {
            (new Payment([
                'trip_id' => $eventId,
                'paid_on' => $date,
                'from_participant_id' => $transfer['from'],
                'to_participant_id' => $transfer['to'],
                'amount' => Money::fromCents($transfer['cents']),
                'notes' => 'Cruce de cuentas',
            ]))->forceFill(['crossing_id' => $crossingId])->save();
        }
    }

    public function unsettle(int $crossingId): void
    {
        Payment::where('crossing_id', $crossingId)->delete();
    }

    public function settled(int $eventId, int $crossingId): array
    {
        $cents = [];
        foreach (Payment::where('trip_id', $eventId)->where('crossing_id', $crossingId)->get() as $payment) {
            $amount = Money::toCents($payment->amount);
            $cents[$payment->from_participant_id] = ($cents[$payment->from_participant_id] ?? 0) - $amount;
            $cents[$payment->to_participant_id] = ($cents[$payment->to_participant_id] ?? 0) + $amount;
        }

        return $cents;
    }

    public function propose(int $eventId, int $personId, array $payment): void
    {
        Proposal::create([
            'trip_id' => $eventId,
            'participant_id' => $payment['from'],
            'kind' => ProposalKind::Payment,
            'from_participant_id' => $payment['from'],
            'to_participant_id' => $payment['to'],
        ] + $payment);
    }

    public function withdraw(int $personId, int $proposalId): bool
    {
        return (bool) Proposal::pending()->where('kind', ProposalKind::Payment->value)
            ->whereHas('participant', fn (Builder $q) => $q->where('person_id', $personId)->where('is_fund', false))
            ->find($proposalId)?->withdraw();
    }

    public function notices(int $personId): array
    {
        $ids = Participant::where('person_id', $personId)->pluck('id')->all();
        $notice = fn (Proposal|Payment $p, ?int $id, CarbonInterface $on, string $status, ?string $note): PaymentNotice => new PaymentNotice(
            $id, $p->trip_id, $p->from_participant_id, $p->to_participant_id, $on, Money::toCents($p->amount), $status, $note, $p->receipt,
        );

        $reported = Proposal::where('kind', ProposalKind::Payment->value)
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $mine) => $mine->whereIn('from_participant_id', $ids)->whereIn('status', [ProposalStatus::Pending->value, ProposalStatus::Rejected->value]))
                ->orWhere(fn (Builder $toMe) => $toMe->whereIn('to_participant_id', $ids)->where('status', ProposalStatus::Pending->value)))
            ->orderByDesc('id')->get()
            ->map(fn (Proposal $p): PaymentNotice => $notice($p, $p->id, $p->happened_on, $p->status->value, $p->review_note));

        $paid = Payment::whereNotNull('receipt')
            ->where(fn (Builder $q) => $q->whereIn('from_participant_id', $ids)->orWhereIn('to_participant_id', $ids))
            ->orderByDesc('paid_on')->orderByDesc('id')->get()
            ->map(fn (Payment $p): PaymentNotice => $notice($p, null, $p->paid_on, 'approved', null));

        return [...$reported, ...$paid];
    }
}
