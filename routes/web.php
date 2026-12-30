<?php

use App\Modules\Budget\Http\HouseholdLinkController;
use App\Modules\Crossings\Http\PersonLinkController;
use App\Modules\Trips\Http\ParticipantStatementController;
use App\Modules\Trips\Http\TripShareController;
use App\Support\Receipts;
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
Route::prefix('p/{token}')->where(['token' => '[A-Za-z0-9]{40}', 'proposal' => '[0-9]+', 'report' => '[a-z]+-[0-9]+', 'receipt' => Receipts::PATTERN])
    ->controller(ParticipantStatementController::class)->name('trips.statement')->group(function (): void {
        Route::get('/', 'show')->middleware('throttle:60,1');
        Route::get('comprobantes/{receipt}', 'receipt')->middleware('throttle:60,1')->name('.receipt');
        Route::middleware('throttle:trip-statement')->group(function (): void {
            Route::post('gastos', 'storeExpense')->name('.expense');
            Route::post('pagos', 'storePayment')->name('.payment');
            Route::post('retirar/{proposal}', 'withdraw')->name('.withdraw');
            // Of "Tu cuenta general", in the same page.
            Route::post('general/pagos', 'storeGeneralPayment')->name('.general');
            Route::post('general/retirar/{report}', 'withdrawGeneralPayment')->name('.general.withdraw');
        });
    });

// Budget: the household's month for one of its people (read-only), and where they send expenses, which
// wait for the owner's approval. Same rules as p/{token}: the token is the only key.
Route::prefix('h/{token}')->where(['token' => '[A-Za-z0-9]{40}', 'proposal' => '[0-9]+'])
    ->controller(HouseholdLinkController::class)->name('budget.link')->group(function (): void {
        Route::get('/', 'show')->middleware('throttle:60,1');
        Route::middleware('throttle:budget-link')->group(function (): void {
            Route::post('gastos', 'store')->name('.expense');
            Route::post('retirar/{proposal}', 'withdraw')->name('.withdraw');
        });
    });

// Crossings: one person's account across every event, and where they report payments, which wait for the
// owner's approval. Same rules as p/{token}.
Route::prefix('g/{token}')->where(['token' => '[A-Za-z0-9]{40}', 'report' => '[a-z]+-[0-9]+', 'receipt' => Receipts::PATTERN])
    ->controller(PersonLinkController::class)->name('crossings.link')->group(function (): void {
        Route::get('/', 'show')->middleware('throttle:60,1');
        Route::get('comprobantes/{receipt}', 'receipt')->middleware('throttle:60,1')->name('.receipt');
        Route::middleware('throttle:person-link')->group(function (): void {
            Route::post('pagos', 'storePayment')->name('.payment');
            Route::post('retirar/{report}', 'withdraw')->name('.withdraw');
        });
    });
