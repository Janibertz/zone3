<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sicherheits-Header für jede Antwort (22.12.2026, Sicherheitsprüfung).
 *
 * - nosniff: der Browser rät keinen Dateityp (eine hochgeladene Datei wird
 *   nie als Skript ausgeführt).
 * - Kein Einbetten in fremde Seiten (Clickjacking): X-Frame-Options und
 *   `frame-ancestors` — die eigene Seite darf sich einbetten.
 * - Referrer: fremde Seiten erfahren nur die Domain, nie einen Pfad mit Token
 *   (Kalender-Abo, Widget, offener Lauf).
 * - HSTS nur über HTTPS, ein Jahr, bewusst ohne Subdomains und ohne preload:
 *   beides lässt sich nicht schnell zurücknehmen.
 *
 * Bewusst keine volle Content-Security-Policy: Inertia, Vite und die
 * Inline-Skripte im Blade (Theme, Startbild) bräuchten Nonces überall.
 */
class SecurityHeaders
{
    public const HSTS = 'max-age=31536000';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = $response->headers;

        $defaults = [
            'X-Content-Type-Options'  => 'nosniff',
            'X-Frame-Options'         => 'SAMEORIGIN',
            'Referrer-Policy'         => 'strict-origin-when-cross-origin',
            'Content-Security-Policy' => "frame-ancestors 'self'",
        ];
        if ($request->isSecure()) {
            $defaults['Strict-Transport-Security'] = self::HSTS;
        }

        // Was eine Antwort selbst setzt, bleibt.
        foreach ($defaults as $name => $value) {
            if (! $headers->has($name)) {
                $headers->set($name, $value);
            }
        }

        return $response;
    }
}
