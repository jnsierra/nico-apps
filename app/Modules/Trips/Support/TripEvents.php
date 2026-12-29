<?php

namespace App\Modules\Trips\Support;

use App\Modules\Trips\Enums\TripKind;
use App\Modules\Trips\Filament\Resources\Trips\TripResource;
use App\Modules\Trips\Models\Participant;
use App\Modules\Trips\Models\Payment;
use App\Modules\Trips\Models\Trip;
use App\Support\Accounts\EventAccount;
use App\Support\Accounts\EventSource;
use App\Support\Money;
use Carbon\CarbonInterface;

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
            ]])->all(),
            null,
            $trip->proposals()->pending()->count(),
            TripResource::getUrl('settlement', ['record' => $trip]),
        );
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
}
