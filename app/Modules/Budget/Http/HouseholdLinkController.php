<?php

namespace App\Modules\Budget\Http;

use App\Modules\Budget\Models\Category;
use App\Modules\Budget\Models\Member;
use App\Modules\Budget\Models\Person;
use App\Modules\Budget\Models\Proposal;
use App\Modules\Budget\Support\MonthSummary;
use App\Modules\Budget\Support\Period;
use App\Support\Money;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator as Validation;

/**
 * The household's budget for one of its people, without a login: the token of the link is the only
 * key. They see the month as the panel shows it and can send expenses. Nothing sent from here is an
 * expense: it is a Proposal until the owner approves it. Who sends comes from the token, never from
 * the form.
 */
class HouseholdLinkController
{
    private const SENT = 'Enviado. Entra al mes cuando lo aprueben.';

    public function show(Request $request, string $token): Response
    {
        $person = $this->person($token);
        $period = Period::valid($request->query('mes')) ? $request->query('mes') : Period::default();

        return response()
            ->view('budget.link', [
                'person' => $person,
                'period' => $period,
                'summary' => MonthSummary::for($period),
                'expenses' => MonthSummary::expenses($period),
                'categories' => Category::orderBy('sort_order')->orderBy('name')->pluck('name', 'id')->all(),
                'members' => Member::choices(),
                'sent' => $this->sent($person),
                'canSend' => $person->proposals()->pending()->count() < Proposal::MAX_PENDING,
            ])
            ->header('X-Robots-Tag', 'noindex, nofollow')
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function store(Request $request, string $token): RedirectResponse
    {
        $person = $this->person($token);

        $validator = Validator::make($request->all(), [
            'description' => ['required', 'string', 'max:200'],
            'spent_on' => ['required', 'date_format:Y-m-d', 'after:2000-01-01', 'before:2100-01-01'],
            'amount' => ['required', 'string', 'max:30'],
            'category' => ['required', Rule::in(Category::pluck('id')->all())],
            'members' => ['nullable', 'array'],
            'notes' => ['nullable', 'string', 'max:500'],
            'nonce' => ['required', 'string', 'alpha_num', 'between:16,40'],
        ], [], [
            'description' => 'qué fue', 'spent_on' => 'fecha', 'amount' => 'valor', 'category' => 'categoría',
            'members' => 'quiénes estaban', 'notes' => 'nota', 'nonce' => 'formulario',
        ]);

        $cents = null;
        $validator->after(function (Validation $v) use ($request, $person, &$cents): void {
            $text = $request->input('amount');
            if (is_string($text) && ! $v->errors()->has('amount')) {
                $cents = Money::parseLocal($text);
                if ($cents === null) {
                    $v->errors()->add('amount', 'No entendí el valor. Escríbelo solo con números, por ejemplo 120000 o 120.000,50.');
                } elseif ($cents <= 0) {
                    $v->errors()->add('amount', 'El valor debe ser mayor que cero.');
                }
            }

            if ($person->proposals()->pending()->count() >= Proposal::MAX_PENDING) {
                $v->errors()->add('nonce', 'Tienes muchos envíos por aprobar. Espera a que los revisen antes de enviar más.');
            }
        });

        // The same form sent twice (double tap, reload): the first one already made it.
        $nonce = $request->input('nonce');
        if (is_string($nonce) && $nonce !== '' && Proposal::where('nonce', $nonce)->exists()) {
            return $this->back($token, self::SENT);
        }
        if ($validator->fails()) {
            return $this->back($token)->withErrors($validator, 'expense')->withInput();
        }

        // Only relatives that can be ticked today: ids from elsewhere never get in.
        $members = array_values(array_intersect(array_keys(Member::choices()), array_map('intval', array_filter((array) $request->input('members'), 'is_scalar'))));

        try {
            Proposal::create([
                'person_id' => $person->id,
                'spent_on' => $request->input('spent_on'),
                // The month in use; the owner has the last word when approving.
                'period' => Period::default(),
                'description' => trim($request->input('description')),
                'category_id' => (int) $request->input('category'),
                'amount' => Money::fromCents($cents),
                'member_ids' => $members,
                'notes' => $request->input('notes'),
                'nonce' => $nonce,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Two taps racing each other: one row is enough.
        }

        return $this->back($token, self::SENT);
    }

    /** Takes back something of their own that nobody has approved or rejected yet. */
    public function withdraw(string $token, int $proposal): RedirectResponse
    {
        $gone = $this->person($token)->proposals()->pending()->whereKey($proposal)->delete();

        return $this->back($token, $gone ? 'Retirado.' : null);
    }

    private function person(string $token): Person
    {
        return Person::where('access_token', $token)->firstOrFail();
    }

    /**
     * What they sent that is still waiting, or was not approved (the last few). What was approved is
     * already among the month's expenses.
     *
     * @return list<array{id: int, title: string, detail: string, amount: string, pending: bool, review_note: ?string}>
     */
    private function sent(Person $person): array
    {
        $names = Member::pluck('name', 'id');

        return $person->proposals()->with('category')->where('status', '!=', 'approved')
            ->orderByRaw("status = 'pending' DESC")->latest('id')->limit(Proposal::MAX_PENDING + 10)->get()
            ->map(fn (Proposal $proposal): array => [
                'id' => $proposal->id,
                'title' => $proposal->description,
                'detail' => implode(' · ', array_filter([
                    $proposal->spent_on->translatedFormat('j M Y'),
                    $proposal->category?->name,
                    ($who = collect($proposal->member_ids)->map(fn ($id) => $names[$id] ?? null)->filter()->implode(', ')) === '' ? null : 'Estaban: '.$who,
                ])),
                'amount' => Money::format(Money::toCents($proposal->amount)),
                'pending' => $proposal->isPending(),
                'review_note' => $proposal->review_note,
            ])->all();
    }

    private function back(string $token, ?string $status = null): RedirectResponse
    {
        $redirect = redirect()->route('budget.link', $token);

        return $status ? $redirect->with('status', $status) : $redirect;
    }
}
