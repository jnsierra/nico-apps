<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Trips: what a participant sends from their link. Per link, because a group on the same
        // wifi shares one IP. The looser limit per IP is for whoever tries tokens at random.
        RateLimiter::for('trip-statement', fn (Request $request) => [
            Limit::perMinute(10)->by('trip-statement:'.$request->route('token')),
            Limit::perMinute(60)->by('trip-statement-ip:'.$request->ip()),
        ]);

        // Budget: what a person of the household sends from their link. Same idea.
        RateLimiter::for('budget-link', fn (Request $request) => [
            Limit::perMinute(10)->by('budget-link:'.$request->route('token')),
            Limit::perMinute(60)->by('budget-link-ip:'.$request->ip()),
        ]);
    }
}
