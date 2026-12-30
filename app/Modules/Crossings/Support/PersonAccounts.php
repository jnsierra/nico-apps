<?php

namespace App\Modules\Crossings\Support;

use App\Models\PaymentProposal;
use App\Models\Person;
use App\Modules\Crossings\Filament\Resources\Crossings\CrossingResource;
use App\Modules\Crossings\Models\Crossing;
use App\Modules\Crossings\Models\Payment;
use App\Support\Accounts\EventSources;
use App\Support\Accounts\GeneralAccount;
use App\Support\Accounts\GeneralAccounts;
use App\Support\Accounts\PaymentNotice;
use App\Support\Money;
use App\Support\Receipts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as Validation;

/** One person across every event they are in. */
final class PersonAccounts implements GeneralAccounts
{
    public function __construct(private readonly EventSources $sources) {}

    public function forPerson(?int $personId): ?GeneralAccount
    {
        $person = $personId ? Person::find($personId) : null;

        return $person ? $this->for($person) : null;
    }

    public function openCrossing(string $source, int $eventId): ?array
    {
        $crossing = Crossing::open()->whereHas('events', fn (Builder $q) => $q->where('source', $source)->where('event_id', $eventId))->first();

        return $crossing ? ['name' => $crossing->name, 'url' => CrossingResource::getUrl('view', ['record' => $crossing])] : null;
    }

    public function for(Person $person): GeneralAccount
    {
        $names = Person::pluck('name', 'id');
        $crossings = Crossing::open()->with('events')->orderBy('id')->get();
        $crossingOf = [];
        foreach ($crossings as $crossing) {
            foreach ($crossing->events as $event) {
                $crossingOf[$event->key()] = $crossing->name;
            }
        }

        $totals = $events = $payments = $lines = $reports = [];
        $mineIn = $this->sources->of($person->id);

        foreach ($mineIn as $key => $event) {
            // Usually one member per event; two when somebody also keeps the common fund.
            $mine = array_filter($event->members, fn (array $m): bool => $m['person'] === $person->id);

            $cents = array_sum(array_column($mine, 'cents'));
            $totals[$event->currency] = ($totals[$event->currency] ?? 0) + $cents;
            $events[] = [
                'key' => $key,
                'name' => $event->name,
                'about' => $event->about(),
                'detail' => implode(' · ', array_map(fn (array $m): string => ($m['fund'] ? $m['name'].': ' : '').$m['detail'], $mine)),
                'cents' => $cents,
                'amount' => Money::format(abs($cents), $event->currency),
                'crossing' => $crossingOf[$key] ?? null,
                'on' => $event->date?->timestamp ?? 0,
            ];
        }

        // Events that are in no crossing are settled on their own.
        foreach (array_diff_key($mineIn, $crossingOf) as $key => $event) {
            foreach ($event->transfers as $t) {
                $out = $event->members[$t['from']]['person'] === $person->id;
                if ($out === ($event->members[$t['to']]['person'] === $person->id)) {
                    continue; // of others, or between them and the fund they keep
                }
                $lines[] = $this->line($key, $t, $out, $out && ! $event->members[$t['from']]['fund'], $event->members[$out ? $t['to'] : $t['from']]['name'], $event->currency, $event->name, $t['notice']);
            }
        }
        foreach ($this->sources->sources() as $source => $from) {
            foreach ($from->notices($person->id) as $notice) {
                $event = $mineIn["{$source}:{$notice->target}"] ?? null;
                if ($event && isset($event->members[$notice->from], $event->members[$notice->to])) {
                    $out = $event->members[$notice->from]['person'] === $person->id;
                    $reports[] = $this->report($source, $notice, $out, $event->members[$out ? $notice->to : $notice->from]['name'], $event->currency, $event->name);
                }
            }
        }

        usort($events, fn (array $a, array $b): int => $b['on'] <=> $a['on']);

        $sent = [];
        foreach (PaymentProposal::noticesFor(Crossing::KEY, [$person->id]) as $notice) {
            $sent[$notice->target][] = $notice;
        }

        foreach ($crossings as $crossing) {
            foreach ($sent[$crossing->id] ?? [] as $notice) {
                $out = $notice->from === $person->id;
                $reports[] = $this->report(Crossing::KEY, $notice, $out, $names[$out ? $notice->to : $notice->from] ?? '—', $crossing->currency, $crossing->name);
            }
            $waiting = PaymentProposal::pendingPairs(Crossing::KEY, $crossing->id);
            $accounts = CrossingAccounts::for($crossing);
            foreach ($crossing->payments()->get() as $payment) {
                /** @var Payment $payment */
                $out = $payment->from_person_id === $person->id;
                if (! $out && $payment->to_person_id !== $person->id) {
                    continue;
                }
                $cents = Money::toCents($payment->amount);
                $totals[$crossing->currency] = ($totals[$crossing->currency] ?? 0) + ($out ? $cents : -$cents);
                $payments[] = [
                    'title' => $out ? 'Le pagaste a '.$names[$payment->to_person_id] : 'Te pagó '.$names[$payment->from_person_id],
                    'detail' => $payment->paid_on->translatedFormat('j M Y').' · '.$crossing->name,
                    'amount' => Money::format($cents, $crossing->currency),
                    'receipt' => $payment->receipt,
                ];
            }
            foreach ($accounts->transfers as $line) {
                if ($line['from'] === $person->id || $line['to'] === $person->id) {
                    $out = $line['from'] === $person->id;
                    $lines[] = $this->line(Crossing::KEY.':'.$crossing->id, $line, $out, $out, $names[$out ? $line['to'] : $line['from']], $crossing->currency, $crossing->name, isset($waiting["{$line['from']}-{$line['to']}"]));
                }
            }
        }

        // The last payment closes a crossing: its receipts must still be there for who paid and who received.
        $closed = Crossing::whereNotNull('closed_at')->get()->keyBy('id');
        $proven = Payment::whereNotNull('receipt')->whereIn('crossing_id', $closed->modelKeys())
            ->where(fn (Builder $q) => $q->where('from_person_id', $person->id)->orWhere('to_person_id', $person->id))
            ->orderByDesc('paid_on')->orderByDesc('id')->get();
        foreach ($proven as $payment) {
            $out = $payment->from_person_id === $person->id;
            $reports[] = $this->report(Crossing::KEY, new PaymentNotice(
                null, $payment->crossing_id, $payment->from_person_id, $payment->to_person_id, $payment->paid_on, Money::toCents($payment->amount), 'approved', null, $payment->receipt,
            ), $out, $names[$out ? $payment->to_person_id : $payment->from_person_id], $closed[$payment->crossing_id]->currency, $closed[$payment->crossing_id]->name);
        }

        // A currency at zero says nothing next to another that is not.
        $totals = array_filter($totals) ?: array_slice($totals ?: ['COP' => 0], 0, 1);

        return new GeneralAccount(
            $person->name,
            array_values(array_map(fn (int $cents, string $currency): array => ['cents' => $cents, 'amount' => Money::format(abs($cents), $currency)], $totals, array_keys($totals))),
            $events, $payments, $lines, $reports,
        );
    }

    /** @param  array{from: int, to: int, cents: int}  $transfer */
    private function line(string $target, array $transfer, bool $out, bool $payable, string $other, string $currency, string $about, bool $notice): array
    {
        return [
            'key' => "{$target}:{$transfer['from']}:{$transfer['to']}",
            'target' => $target,
            'out' => $out,
            'payable' => $payable,
            'other' => $other,
            'amount' => Money::format($transfer['cents'], $currency),
            'plain' => Money::plain($transfer['cents']),
            'currency' => $currency,
            'about' => $about,
            'notice' => $notice,
        ];
    }

    private function report(string $source, PaymentNotice $notice, bool $out, string $other, string $currency, string $about): array
    {
        return [
            'key' => $out && $notice->status === 'pending' ? "{$source}-{$notice->proposalId}" : null,
            'target' => "{$source}:{$notice->target}",
            'title' => ($out ? 'Pago a ' : 'Pago de ').$other,
            'detail' => $notice->on->translatedFormat('j M Y').' · '.$about,
            'amount' => Money::format($notice->cents, $currency),
            'status' => $notice->status,
            'note' => $notice->reviewNote,
            'receipt' => $notice->receipt,
        ];
    }

    public function reportPayment(int $personId, Request $request): string
    {
        // Nothing of the form is trusted: it can only name a line this person has to pay right now.
        $line = collect($this->forPerson($personId)?->lines)
            ->first(fn (array $line): bool => $line['payable'] && $line['key'] === $request->input('line'));
        if ($line && $line['notice']) {
            return 'Ya enviaste ese pago y está por aprobar. Si te equivocaste, retíralo y envíalo de nuevo.';
        }

        $cents = null;
        $data = Validator::make($request->all(), [
            'happened_on' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
            'amount' => ['required', 'string', 'max:30'],
            'notes' => ['nullable', 'string', 'max:255'],
            'nonce' => ['required', 'string', 'alpha_num', 'between:16,40'],
            'receipt' => Receipts::RULES,
        ], Receipts::MESSAGES, ['happened_on' => 'fecha', 'amount' => 'valor', 'notes' => 'nota', 'nonce' => 'formulario'])
            ->after(function (Validation $v) use ($request, $line, &$cents): void {
                if (! $line) {
                    $v->errors()->add('line', 'Tus cuentas cambiaron y ese pago ya no está pendiente. Revisa cómo quedaron.');
                }
                if (! $v->errors()->has('amount')) {
                    $cents = Money::parseLocal($request->input('amount'));
                    if (! $cents) {
                        $v->errors()->add('amount', 'No entendí el valor. Escríbelo solo con números, por ejemplo 120000 o 120.000,50.');
                    }
                }
            })->validateWithBag('general');

        [$source, $target, $from, $to] = explode(':', $line['key']);
        $payment = [
            'from' => (int) $from, 'to' => (int) $to,
            'amount' => Money::fromCents($cents),
            'happened_on' => $data['happened_on'],
            'notes' => $data['notes'] ?? null,
            'receipt' => Receipts::store($request->file('receipt')),
            'nonce' => $data['nonce'],
        ];

        try {
            $source === Crossing::KEY
                ? PaymentProposal::create(['source' => $source, 'target_id' => (int) $target, 'person_id' => $personId, 'from_id' => (int) $from, 'to_id' => (int) $to] + $payment)
                : $this->sources->sources()[$source]->propose((int) $target, $personId, $payment);
        } catch (UniqueConstraintViolationException) {
            // The same form sent twice: one row is enough.
            Receipts::delete($payment['receipt']);
        }

        return 'Pago enviado. Las cuentas cambian cuando lo aprueben.';
    }

    public function withdrawPayment(int $personId, string $key): bool
    {
        [$source, $id] = explode('-', $key);

        return $source === Crossing::KEY
            ? PaymentProposal::withdraw($source, (int) $id, $personId)
            : (bool) ($this->sources->sources()[$source] ?? null)?->withdraw($personId, (int) $id);
    }

    /** @return array<int, array<string, int>> person id => currency => cents, in one pass over every event */
    public function balances(): array
    {
        $balances = [];
        $add = function (int $person, string $currency, int $cents) use (&$balances): void {
            $balances[$person][$currency] = ($balances[$person][$currency] ?? 0) + $cents;
        };

        foreach ($this->sources->all() as $event) {
            foreach ($event->members as $member) {
                if ($member['person']) {
                    $add($member['person'], $event->currency, $member['cents']);
                }
            }
        }
        foreach (Crossing::open()->with('payments')->get() as $crossing) {
            foreach ($crossing->payments as $payment) {
                $add($payment->from_person_id, $crossing->currency, Money::toCents($payment->amount));
                $add($payment->to_person_id, $crossing->currency, -Money::toCents($payment->amount));
            }
        }

        return $balances;
    }
}
