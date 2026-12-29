<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            // Zweiter Faktor (22.12.2026): Einrichten und Abfragen stehen
            // vor `admin.mfa`, alles andere dahinter.
            Route::middleware(['web', 'auth', 'admin'])
                ->prefix('admin/zugang')
                ->name('admin.mfa.')
                ->group(base_path('routes/admin-mfa.php'));

            Route::middleware(['web', 'auth', 'admin', 'admin.mfa'])
                ->prefix('admin')
                ->name('admin.')
                ->group(base_path('routes/admin.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Nur Coolify und Cloudflare (22.12.2026), siehe App\Http\TrustedProxies.
        $middleware->trustProxies(at: \App\Http\TrustedProxies::all());
        // Traefik überschreibt X-Forwarded-For, die echte Adresse steht in CF-Connecting-IP.
        $middleware->prepend(\App\Http\Middleware\CloudflareClientIp::class);

        // Sicherheits-Header für jede Antwort (22.12.2026).
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);

        $middleware->validateCsrfTokens(except: [
            'strava/webhook',
            'garmin/webhook/*',
            'polar/webhook',
            'whoop/webhook',
            'suunto/webhook',
            'intervals/webhook',
            'rouvy/webhook',
            'telegram/webhook',
            // Apple schickt die Anmeldung als Formular von appleid.apple.com;
            // geschützt über state + nonce im Cache.
            'auth/apple/callback',
            // Die App meldet Live-Activity-Tokens ohne Session; der Widget-Token schützt.
            'widget/*/live-activity',
            // Die App schickt ihr Start-Protokoll ohne Session (nur Ereigniszeilen).
            'wartung/app-start',
        ]);

        $middleware->web(append: [
            \App\Http\Middleware\HandleInertiaRequests::class,
            \Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets::class,
            \App\Http\Middleware\CheckMaintenanceMode::class,
            \App\Http\Middleware\EnsureAccountActive::class,
            \App\Http\Middleware\EnsureNotWaitlisted::class,
            \App\Http\Middleware\RememberSignupSource::class,
        ]);

        $middleware->alias([
            'onboarding' => \App\Http\Middleware\EnsureOnboardingComplete::class,
            'admin'      => \App\Http\Middleware\EnsureUserIsAdmin::class,
            'admin.mfa'  => \App\Http\Middleware\EnsureAdminMfa::class,
            'friends'    => \App\Http\Middleware\EnsureFriendsEnabled::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
