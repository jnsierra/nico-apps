<?php

namespace App\Modules\Dining\Support;

use App\Models\PaymentProposal;
use App\Modules\Dining\Filament\Resources\Bills\BillResource;
use App\Modules\Dining\Models\Bill;
use App\Modules\Dining\Models\Diner;
use App\Modules\Dining\Models\Payment;
use App\Support\Accounts\EventAccount;
use App\Support\Accounts\EventSource;
use App\Support\Accounts\PaymentNotice;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/** Restaurant bills, as Crossings sees them. */
final class DiningEvents implements EventSource
{
    public const KEY = 'dining';

    public function key(): string
    {
        return self::KEY;
    }

    public function all(): array
    {
        return Bill::orderByDesc('eaten_on')->orderByDesc('id')->get()->map($this->account(...))->all();
    }

    public function find(int $eventId): ?EventAccount
    {
        $bill = Bill::find($eventId);

        return $bill ? $this->account($bill) : null;
    }

    private function account(Bill $bill): EventAccount
    {
        $split = $bill->split();
        $accounts = $bill->accounts($split);
        $notices = PaymentProposal::pendingPairs(self::KEY, $bill->id);

        return new EventAccount(
            self::KEY,
            $bill->id,
            $bill->name,
            'Restaurante',
            $bill->eaten_on,
            'COP',
            $bill->diners->mapWithKeys(fn (Diner $diner): array => [$diner->id => [
                'name' => $diner->name,
                'cents' => $accounts->rows[$diner->id]['balance'],
                'detail' => 'Pagado: '.Money::format($accounts->rows[$diner->id]['paid']).' · Parte: '.Money::format($accounts->rows[$diner->id]['due']),
                'fund' => false,
                'person' => $diner->person_id,
            ]])->all(),
            // Only debts between people can be crossed: until the restaurant is paid, part of it is owed to it.
            match (true) {
                $split->unassigned !== 0 => 'La cuenta no cuadra todavía: revisa el reparto.',
                $accounts->left > 0 => 'Falta pagarle '.Money::format($accounts->left).' al restaurante.',
                $accounts->left < 0 => 'Al restaurante se le pagó '.Money::format(-$accounts->left).' de más: revisa los pagos.',
                default => null,
            },
            count($notices),
            BillResource::getUrl('split', ['record' => $bill]),
            // A bill that does not add up says nothing yet; what is owed to the restaurant is not between people.
            $split->unassigned !== 0 ? [] : array_values(array_map(
                fn (array $t): array => $t + ['notice' => isset($notices["{$t['from']}-{$t['to']}"])],
                array_filter($accounts->transfers, fn (array $t): bool => $t['to'] !== BillAccounts::RESTAURANT),
            )),
        );
    }

    public function eventsOf(int $personId): array
    {
        return Diner::where('person_id', $personId)->distinct()->pluck('bill_id')->all();
    }

    public function assign(int $memberId, ?int $personId): void
    {
        // The model takes the name from the person.
        Diner::findOrFail($memberId)->update(['person_id' => $personId]);
    }

    public function rename(int $personId, string $name): void
    {
        Diner::where('person_id', $personId)->update(['name' => $name]);
    }

    public function unassigned(): int
    {
        return Diner::whereNull('person_id')->count();
    }

    public function settle(int $eventId, int $crossingId, CarbonInterface $date): void
    {
        foreach (Bill::findOrFail($eventId)->accounts()->transfers as $transfer) {
            (new Payment([
                'bill_id' => $eventId,
                'diner_id' => $transfer['from'],
                'to_diner_id' => $transfer['to'],
                'amount' => Money::fromCents($transfer['cents']),
                'paid_on' => $date,
                'note' => 'Cruce de cuentas',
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
        foreach (Payment::where('bill_id', $eventId)->where('crossing_id', $crossingId)->get() as $payment) {
            $amount = Money::toCents($payment->amount);
            $cents[$payment->diner_id] = ($cents[$payment->diner_id] ?? 0) - $amount;
            $cents[$payment->to_diner_id] = ($cents[$payment->to_diner_id] ?? 0) + $amount;
        }

        return $cents;
    }

    public function propose(int $eventId, int $personId, array $payment): void
    {
        PaymentProposal::create([
            'source' => self::KEY, 'target_id' => $eventId, 'person_id' => $personId,
            'from_id' => $payment['from'], 'to_id' => $payment['to'],
        ] + $payment);
    }

    public function withdraw(int $personId, int $proposalId): bool
    {
        return PaymentProposal::withdraw(self::KEY, $proposalId, $personId);
    }

    public function notices(int $personId): array
    {
        $ids = Diner::where('person_id', $personId)->pluck('id')->all();

        $paid = Payment::whereNotNull('receipt')->whereNotNull('to_diner_id')
            ->where(fn (Builder $q) => $q->whereIn('diner_id', $ids)->orWhereIn('to_diner_id', $ids))
            ->orderByDesc('paid_on')->orderByDesc('id')->get()
            ->map(fn (Payment $p): PaymentNotice => new PaymentNotice(
                null, $p->bill_id, $p->diner_id, $p->to_diner_id, $p->paid_on, Money::toCents($p->amount), 'approved', null, $p->receipt,
            ));

        return [...PaymentProposal::noticesFor(self::KEY, $ids), ...$paid];
    }
}
