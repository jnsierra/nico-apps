<?php

namespace App\Providers\Filament;

use App\Filament\Support\InitialAvatarProvider;
use App\Support\Receipts;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * The one panel every app lives in, at the root of the site. Each module under app/Modules adds its
 * own resources here; nothing is public except what a module routes on its own (routes/web.php).
 */
class AppPanelProvider extends PanelProvider
{
    /** Bump when public/trips.css changes. */
    public const TRIPS_CSS_VERSION = 14;

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('app')
            ->path('')
            ->login() // 5 attempts per minute per IP (Filament\Auth\Pages\Login); no sign-up, no password reset
            ->brandName('Nico Apps')
            ->darkMode(false)
            ->defaultAvatarProvider(InitialAvatarProvider::class) // no request to ui-avatars.com
            ->colors([
                'primary' => Color::Teal,
            ])
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn () => new HtmlString('<link rel="stylesheet" href="'.e(asset('trips.css')).'?v='.self::TRIPS_CSS_VERSION.'">'),
            )
            ->discoverResources(in: app_path('Modules/Trips/Filament/Resources'), for: 'App\Modules\Trips\Filament\Resources')
            ->discoverResources(in: app_path('Modules/Dining/Filament/Resources'), for: 'App\Modules\Dining\Filament\Resources')
            ->discoverResources(in: app_path('Modules/Budget/Filament/Resources'), for: 'App\Modules\Budget\Filament\Resources')
            ->discoverPages(in: app_path('Modules/Budget/Filament/Pages'), for: 'App\Modules\Budget\Filament\Pages')
            ->discoverResources(in: app_path('Modules/Crossings/Filament/Resources'), for: 'App\Modules\Crossings\Filament\Resources')
            ->discoverPages(in: app_path('Modules/Crossings/Filament/Pages'), for: 'App\Modules\Crossings\Filament\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->widgets([])
            // The owner sees every receipt; who paid and who received, from their own link (routes/web.php).
            ->authenticatedRoutes(fn () => Route::get('comprobantes/{receipt}', fn (string $receipt) => Receipts::response($receipt))
                ->where('receipt', Receipts::PATTERN)->name('receipt'))
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
