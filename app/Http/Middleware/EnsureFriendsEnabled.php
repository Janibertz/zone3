<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Freunde sind für alle offen (19.12.2026); ein Admin kann sie je Konto ausblenden (Athlet → Werkzeuge). */
class EnsureFriendsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->hasFriends(), 404);

        return $next($request);
    }
}
