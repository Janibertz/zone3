<?php

namespace App\Http\Middleware;

use App\Services\Maintenance\Maintenance;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Während der Wartung sehen Athleten einen eigenen Bildschirm
 * (`resources/views/maintenance.blade.php`, ohne Vite) statt der App.
 *
 * Durch dürfen Admins, Anmelden/Abmelden (damit ein Admin hineinkommt),
 * alles ohne Sitzung (Webhooks, Widget, Kalender-Abo, Diagnose,
 * apple-app-site-association) und die Statusabfrage des Bildschirms.
 *
 * Eine Inertia-Anfrage bekommt 409 mit X-Inertia-Location: der Browser
 * lädt die Seite ganz und landet auf dem Bildschirm. Der Service Worker
 * erkennt die Antwort am Kopf `X-Zone3-Maintenance` und zeigt im
 * gespeicherten Stand die gespeicherte Seite. JSON bekommt 503 — die
 * Warteschlange im Browser behält den Eintrag dann wie ohne Netz.
 */
class CheckMaintenanceMode
{
    public const HEADER = 'X-Zone3-Maintenance';

    private const ROUTES = [
        'login', 'logout', 'maintenance.status', 'impersonate.stop', 'privacy', 'terms', 'impressum',
        'password.request', 'password.email', 'password.reset', 'password.store',
    ];

    private const PATHS = [
        '*/webhook', '*/webhook/*', 'webhook/*', 'telegram/*', 'diagnose/*', 'widget/*', 'calendar/*.ics',
        '.well-known/*', 'up', 'login/*', 'auth/*', 'admin', 'admin/*', 'wartung/*',
    ];

    public function __construct(private Maintenance $maintenance) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->maintenance->isActive() || $request->user()?->is_admin) {
            return $next($request);
        }
        if (in_array($request->route()?->getName(), self::ROUTES, true) || $request->is(...self::PATHS)) {
            return $next($request);
        }

        $state = $this->maintenance->forClient();

        if ($request->header('X-Inertia')) {
            return response('', 409, ['X-Inertia-Location' => $request->fullUrl(), self::HEADER => '1']);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message'     => 'Zone3 wird gerade gewartet.',
                'maintenance' => $state,
            ], 503, [self::HEADER => '1', 'Retry-After' => '60']);
        }

        return response()->view('maintenance', ['state' => $state], 503, [self::HEADER => '1', 'Retry-After' => '60']);
    }
}
