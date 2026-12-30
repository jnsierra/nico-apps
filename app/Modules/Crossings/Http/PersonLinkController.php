<?php

namespace App\Modules\Crossings\Http;

use App\Models\Person;
use App\Modules\Crossings\Support\PersonAccounts;
use App\Support\Receipts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * One person's account across every event they are in, and where they report the payments they made. The
 * token of the link is the only key. Nothing sent from here touches the accounts: the owner approves it.
 */
class PersonLinkController
{
    public function __construct(private readonly PersonAccounts $accounts) {}

    public function show(string $token): Response
    {
        return response()
            ->view('crossings.link', ['general' => $this->accounts->for($this->person($token)), 'token' => $token])
            ->header('X-Robots-Tag', 'noindex, nofollow')
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }

    /** The receipt of a payment they made or received: only those their own page shows. */
    public function receipt(string $token, string $receipt): StreamedResponse
    {
        abort_unless($this->accounts->for($this->person($token))->hasReceipt($receipt), 404);

        return Receipts::response($receipt);
    }

    public function storePayment(Request $request, string $token): RedirectResponse
    {
        try {
            return $this->back($token, $this->accounts->reportPayment($this->person($token)->id, $request));
        } catch (ValidationException $problem) {
            throw $problem->redirectTo(route('crossings.link', $token));
        }
    }

    public function withdraw(string $token, string $report): RedirectResponse
    {
        return $this->back($token, $this->accounts->withdrawPayment($this->person($token)->id, $report) ? 'Retirado.' : null);
    }

    private function person(string $token): Person
    {
        return Person::where('access_token', $token)->firstOrFail();
    }

    private function back(string $token, ?string $status): RedirectResponse
    {
        $redirect = redirect()->route('crossings.link', $token);

        return $status ? $redirect->with('status', $status) : $redirect;
    }
}
