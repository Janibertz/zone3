<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Freunde gibt es nur für freigeschaltete Konten (Admin → Athlet → Werkzeuge). */
class EnsureFriendsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->hasFriends(), 404);

        return $next($request);
    }
}
