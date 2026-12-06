<?php

namespace App\Providers\Filament;

use App\Filament\Doctor\Pages\Auth\Login;
use App\Http\Middleware\SetUserLocale;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * The doctor's dashboard: the clinic's owner sees their clinic across all its
 * branches — bookings, revenue, patients and the day-to-day — in one place.
 * Read only; the work itself stays in the clinic app.
 */
class DoctorPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('doctor')
            ->authGuard('doctor')
            ->path(config('clinic.doctor_panel.path'))
            ->login(Login::class)
            // One page: no sidebar to hold a single link.
            ->navigation(false)
            ->brandName(config('clinic.brand.name'))
            ->brandLogo(fn () => asset(config('clinic.brand.logo')))
            ->brandLogoHeight('2.25rem')
            ->favicon(asset(config('clinic.brand.favicon')))
            ->colors([
                'primary' => Color::hex(config('clinic.brand.color')),
            ])
            ->discoverPages(in: app_path('Filament/Doctor/Pages'), for: 'App\Filament\Doctor\Pages')
            ->discoverWidgets(in: app_path('Filament/Doctor/Widgets'), for: 'App\Filament\Doctor\Widgets')
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                SetUserLocale::class,
            ], isPersistent: true);
    }
}
