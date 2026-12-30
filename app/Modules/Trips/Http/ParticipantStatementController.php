<?php

namespace App\Modules\Trips\Http;

use App\Modules\Trips\Enums\ProposalKind;
use App\Modules\Trips\Models\Participant;
use App\Modules\Trips\Models\Proposal;
use App\Modules\Trips\Support\AccountAsOf;
use App\Modules\Trips\Support\ParticipantStatement;
use App\Modules\Trips\Support\Split;
use App\Modules\Trips\Support\TripEvents;
use App\Support\Accounts\GeneralAccounts;
use App\Support\Money;
use App\Support\Receipts;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as Validation;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A participant's own page: their account, and the forms to report an expense or a payment. No login;
 * the token is the only key. Nothing sent from here touches the accounts: it becomes a Proposal the
 * owner approves in the panel. Nothing of the form is trusted: who sends comes from the token.
 */
class ParticipantStatementController
{
    private const SENT = 'Enviado. Entra a las cuentas cuando lo aprueben.';

    private const NOBODY = 'Pon al menos a una persona entre quienes se reparte.';

    public function show(Request $request, string $token): Response
    {
        $participant = $this->participant($token);

        return response()
            ->view('trips.statement', [
                'statement' => ParticipantStatement::for($participant),
                'asOf' => AccountAsOf::for($participant->trip, $request->query('corte')),
                'general' => app(GeneralAccounts::class)->forPerson($participant->person_id),
                'crossing' => app(GeneralAccounts::class)->openCrossing(TripEvents::KEY, $participant->trip_id),
            ])
            ->header('X-Robots-Tag', 'noindex, nofollow')
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }

    /** The receipt of a payment they made or received: only those their own page shows. */
    public function receipt(string $token, string $receipt): StreamedResponse
    {
        $participant = $this->participant($token);
        abort_unless(ParticipantStatement::for($participant)->hasReceipt($receipt)
            || app(GeneralAccounts::class)->forPerson($participant->person_id)?->hasReceipt($receipt), 404);

        return Receipts::response($receipt);
    }

    /** A payment of "Tu cuenta general": of a crossing, or of another event. */
    public function storeGeneralPayment(Request $request, string $token): RedirectResponse
    {
        try {
            return $this->back($token, app(GeneralAccounts::class)->reportPayment($this->person($token), $request));
        } catch (ValidationException $problem) {
            throw $problem->redirectTo(route('trips.statement', $token));
        }
    }

    public function withdrawGeneralPayment(string $token, string $report): RedirectResponse
    {
        return $this->back($token, app(GeneralAccounts::class)->withdrawPayment($this->person($token), $report) ? 'Retirado.' : null);
    }

    public function storeExpense(Request $request, string $token): RedirectResponse
    {
        $participant = $this->participant($token);
        $trip = $participant->trip;
        // id => trip weight in hundredths.
        $people = $trip->people()->pluck('weight', 'id')->map(fn ($weight): int => Money::scale($weight, 2))->all();
        $names = $trip->people()->pluck('name', 'id');
        // The fund can pay, but not share.
        $everyone = $trip->participants()->pluck('name', 'id')->all();

        $validator = Validator::make($request->all(), [
            'description' => ['required', 'string', 'max:120'],
            'paid_by' => ['required', Rule::in(array_keys($everyone))],
            'payers' => ['nullable', 'array'],
            'category' => ['required', Rule::in(array_keys($trip->categoryOptions()))],
            'split' => ['required', 'array'],
        ] + self::common(), [
            'split.required' => self::NOBODY,
        ], self::names());

        $cents = null;
        $split = $payers = [];
        $validator->after(function (Validation $v) use ($request, $participant, $people, $names, $everyone, $trip, &$cents, &$split, &$payers): void {
            $cents = $this->amount($v, $request);

            // What each one put in, when several paid. All blank = whoever is in "paid_by" paid it all.
            foreach ($everyone as $id => $name) {
                $text = ((array) $request->input('payers'))[$id] ?? null;
                if (blank($text)) {
                    continue;
                }
                $put = is_string($text) ? Money::parseLocal($text) : null;
                if ($put === null) {
                    $v->errors()->add('payers', "No entendí cuánto puso {$name}. Escríbelo solo con números, por ejemplo 60000 o 60.000,50.");
                } elseif ($put > 0) {
                    $payers[$id] = $put;
                }
            }
            if ($payers !== [] && $cents !== null && ! $v->errors()->has('payers') && array_sum($payers) !== $cents) {
                $v->errors()->add('payers', Split::payersMismatch(array_sum($payers), $cents, $trip->base_currency));
            }

            // Only the trip's people are read: the fund and ids from elsewhere never enter a split.
            foreach (array_keys($people) as $id) {
                $weight = self::weight(((array) $request->input('split'))[$id] ?? null);
                if ($weight === null) {
                    $v->errors()->add('split', "No entendí las personas de {$names[$id]}. Escribe un número como 1, 1,5 o 2,25 (0 = no participa).");
                } elseif ($weight > 0) {
                    $split[$id] = $weight;
                }
            }
            if ($split === [] && ! $v->errors()->has('split')) {
                $v->errors()->add('split', self::NOBODY);
            }
            $this->room($v, $participant);
        });

        if ($this->alreadySent($request)) {
            return $this->back($token, self::SENT);
        }
        if ($validator->fails()) {
            return $this->back($token)->withErrors($validator, 'expense')->withInput();
        }

        return $this->send($token, [
            'trip_id' => $trip->id,
            'participant_id' => $participant->id,
            'kind' => ProposalKind::Expense,
            'happened_on' => $request->input('happened_on'),
            'description' => trim($request->input('description')),
            'category' => $request->input('category'),
            'from_participant_id' => $payers === [] ? (int) $request->input('paid_by') : Split::largest($payers),
            'payers' => count($payers) > 1 ? array_map(Money::fromCents(...), $payers) : null,
            'amount' => Money::fromCents($cents),
            // Nobody changed anything = plain "everybody".
            'split' => $split == $people ? null : array_map(Money::fromCents(...), $split),
            'notes' => $request->input('notes'),
            'nonce' => $request->input('nonce'),
        ]);
    }

    public function storePayment(Request $request, string $token): RedirectResponse
    {
        $participant = $this->participant($token);
        $trip = $participant->trip;
        $others = $trip->participants()->whereKeyNot($participant->id)->pluck('id')->all();

        $validator = Validator::make($request->all(), ['to' => ['required', Rule::in($others)], 'receipt' => Receipts::RULES] + self::common(), Receipts::MESSAGES, self::names());

        $cents = null;
        $validator->after(function (Validation $v) use ($request, $participant, &$cents): void {
            $cents = $this->amount($v, $request);
            $this->room($v, $participant);

            // One notice per line: a second one would be the same money counted twice.
            if (Proposal::pending()->where('kind', ProposalKind::Payment->value)->where('from_participant_id', $participant->id)
                ->where('to_participant_id', (int) $request->input('to'))->exists()) {
                $v->errors()->add('to', 'Ya avisaste un pago a esa persona y está por aprobar. Si te equivocaste, retíralo y envíalo de nuevo.');
            }
        });

        if ($this->alreadySent($request)) {
            return $this->back($token, self::SENT);
        }
        if ($validator->fails()) {
            return $this->back($token)->withErrors($validator, 'payment')->withInput();
        }

        return $this->send($token, [
            'trip_id' => $trip->id,
            'participant_id' => $participant->id,
            'kind' => ProposalKind::Payment,
            'happened_on' => $request->input('happened_on'),
            'from_participant_id' => $participant->id,
            'to_participant_id' => (int) $request->input('to'),
            'amount' => Money::fromCents($cents),
            'notes' => $request->input('notes'),
            'receipt' => Receipts::store($request->file('receipt')),
            'nonce' => $request->input('nonce'),
        ]);
    }

    /** Takes back something of their own that nobody has approved or rejected yet. */
    public function withdraw(string $token, int $proposal): RedirectResponse
    {
        $gone = Proposal::pending()->where('participant_id', $this->participant($token)->id)->find($proposal)?->withdraw();

        return $this->back($token, $gone ? 'Retirado.' : null);
    }

    private function participant(string $token): Participant
    {
        return Participant::where('access_token', $token)->where('is_fund', false)->with('trip')->firstOrFail();
    }

    /** Who the owner of the link is in the app's list of people. */
    private function person(string $token): int
    {
        return $this->participant($token)->person_id ?? abort(404);
    }

    private static function common(): array
    {
        return [
            'happened_on' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
            'amount' => ['required', 'string', 'max:30'],
            'notes' => ['nullable', 'string', 'max:500'],
            'nonce' => ['required', 'string', 'alpha_num', 'between:16,40'],
        ];
    }

    private static function names(): array
    {
        return [
            'description' => 'descripción', 'paid_by' => 'quién pagó', 'payers' => 'cuánto puso cada uno', 'category' => 'categoría', 'split' => 'entre quiénes',
            'happened_on' => 'fecha', 'amount' => 'valor', 'notes' => 'nota', 'to' => 'a quién', 'nonce' => 'formulario',
        ];
    }

    private function amount(Validation $v, Request $request): ?int
    {
        $text = $request->input('amount');
        if (! is_string($text) || $v->errors()->has('amount')) {
            return null;
        }

        $cents = Money::parseLocal($text);
        if ($cents === null) {
            $v->errors()->add('amount', 'No entendí el valor. Escríbelo solo con números, por ejemplo 120000 o 120.000,50.');
        } elseif ($cents <= 0) {
            $v->errors()->add('amount', 'El valor debe ser mayor que cero.');
        }

        return $cents;
    }

    /** "1,5" / "1.5" / "" → hundredths of a person (150, 150, 0); null when it is not a number up to 999,99. */
    private static function weight(mixed $text): ?int
    {
        if ($text === null || $text === '') {
            return 0;
        }

        $text = is_scalar($text) ? str_replace(',', '.', trim((string) $text)) : '';

        return preg_match('/^\d{1,3}(\.\d{1,2})?$/', $text) ? Money::scale($text, 2) : null;
    }

    private function room(Validation $v, Participant $participant): void
    {
        if (Proposal::pending()->where('participant_id', $participant->id)->count() >= Proposal::MAX_PENDING) {
            $v->errors()->add('nonce', 'Tienes muchos envíos por aprobar. Espera a que los revisen antes de enviar más.');
        }
    }

    /** The same form sent twice (double tap, reload): the first one already made it. */
    private function alreadySent(Request $request): bool
    {
        $nonce = $request->input('nonce');

        return is_string($nonce) && $nonce !== '' && Proposal::where('nonce', $nonce)->exists();
    }

    private function send(string $token, array $attributes): RedirectResponse
    {
        try {
            Proposal::create($attributes);
        } catch (UniqueConstraintViolationException) {
            // Two taps racing each other: one row is enough.
            Receipts::delete($attributes['receipt'] ?? null);
        }

        return $this->back($token, self::SENT);
    }

    private function back(string $token, ?string $status = null): RedirectResponse
    {
        $redirect = redirect()->route('trips.statement', $token);

        return $status ? $redirect->with('status', $status) : $redirect;
    }
}
