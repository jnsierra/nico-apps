<?php

namespace App\Modules\Trips\Http;

use App\Modules\Trips\Models\Trip;
use App\Modules\Trips\Support\TripSummary;
use Illuminate\Http\Response;

/** Read-only page of a trip for whoever has its link. No login; the token is the only key. */
class TripShareController
{
    public function __invoke(string $token): Response
    {
        $trip = Trip::where('share_token', $token)->firstOrFail();

        return response()
            ->view('trips.share', ['summary' => TripSummary::for($trip)])
            ->header('X-Robots-Tag', 'noindex, nofollow')
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }
}
