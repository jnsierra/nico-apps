<?php

namespace App\Modules\Crossings\Http;

use App\Modules\Crossings\Models\Person;
use App\Modules\Crossings\Support\PersonAccounts;
use Illuminate\Http\Response;

/** One person's account across every event they are in, read-only. The token of the link is the only key. */
class PersonLinkController
{
    public function __invoke(string $token, PersonAccounts $accounts): Response
    {
        return response()
            ->view('crossings.link', ['general' => $accounts->for(Person::where('access_token', $token)->firstOrFail())])
            ->header('X-Robots-Tag', 'noindex, nofollow')
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }
}
