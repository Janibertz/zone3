<?php

namespace App\Http\Middleware;

use App\Services\Auth\AdminMfa;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Der zweite Faktor vor jeder Admin-Seite (22.12.2026). Läuft nach `admin`,
 * also nur für Admins. Ohne Einrichtung geht es zur Einrichtung, sonst zur
 * Code-Abfrage; danach zurück zur gewünschten Seite.
 */
class EnsureAdminMfa
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! AdminMfa::enabled() || ! $user || AdminMfa::trusted($request, $user)) {
            return $next($request);
        }

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => 'Bitte bestätige zuerst deinen Admin-Code.'], 403);
        }

        if ($request->isMethod('GET')) {
            $request->session()->put(AdminMfa::INTENDED_KEY, $request->fullUrl());
        }

        return redirect()->route(AdminMfa::isSetUp($user) ? 'admin.mfa.challenge' : 'admin.mfa.setup');
    }
}
