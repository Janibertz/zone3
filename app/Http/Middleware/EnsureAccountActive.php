<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Admin\AdminImpersonationController;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ein deaktiviertes Konto (`users.is_active = false`, Admin → Werkzeuge) kommt
 * nicht mehr in die App. Bis 04.12.2026 setzte der Admin nur das Feld: wer
 * angemeldet war, blieb es, und eine neue Anmeldung ging durch.
 *
 * Hängt an der ganzen `web`-Gruppe wie die Warteliste, damit keine Route es
 * vergessen kann. Während einer Übernahme durch einen Admin gilt es nicht —
 * sonst könnte er sich ein gesperrtes Konto nicht mehr ansehen.
 */
class EnsureAccountActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || $user->is_active !== false
            || $request->session()->has(AdminImpersonationController::SESSION_KEY)) {
            return $next($request);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            abort(403, 'Dieses Konto ist deaktiviert.');
        }

        return redirect()->route('login')
            ->with('status', 'Dieses Konto ist deaktiviert. Schreib uns über das Kontaktformular im Impressum, wenn das ein Versehen ist.');
    }
}
