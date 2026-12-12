<?php

use App\Modules\Trips\Http\ParticipantStatementController;
use App\Modules\Trips\Http\TripShareController;
use Illuminate\Support\Facades\Route;

// Everything else is the Filament panel (app/Providers/Filament/AppPanelProvider.php), behind the login.

// Trips: read-only page of one trip. The token is 40 random characters; throttled against guessing.
Route::get('v/{token}', TripShareController::class)
    ->where('token', '[A-Za-z0-9]{40}')
    ->middleware('throttle:30,1')
    ->name('trips.share');

// Trips: one participant's own page. Their account, and where they report expenses and payments, which
// wait for the owner's approval. The token is the only key, so the POSTs are exempt from CSRF
// (bootstrap/app.php) and limited per link, not per IP (AppServiceProvider).
Route::prefix('p/{token}')->where(['token' => '[A-Za-z0-9]{40}', 'proposal' => '[0-9]+'])
    ->controller(ParticipantStatementController::class)->name('trips.statement')->group(function (): void {
        Route::get('/', 'show')->middleware('throttle:60,1');
        Route::middleware('throttle:trip-statement')->group(function (): void {
            Route::post('gastos', 'storeExpense')->name('.expense');
            Route::post('pagos', 'storePayment')->name('.payment');
            Route::post('retirar/{proposal}', 'withdraw')->name('.withdraw');
        });
    });
