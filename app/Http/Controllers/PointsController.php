<?php

namespace App\Http\Controllers;

use App\Services\Points\Points;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Punkte, Paket P1 (23.12.2026): die Seite „So gibt es Punkte“ und „Karte
 * gesehen“. Nur mit Vorschau, für alle anderen gibt es die Seite nicht.
 */
class PointsController extends Controller
{
    public function __construct(private readonly Points $points) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        abort_unless($this->points->enabledFor($user), 404);

        $this->points->sync($user);
        app(\App\Services\Points\AvatarShop::class)->grantEarned($user);

        return Inertia::render('More/Points', [
            'summary' => $this->points->summary($user),
            // Fahrpunkte nennt die Seite nur, wer Zone3 Ride hat (geschlossene Beta).
            'rules'   => collect(Points::RULES)->reject(fn ($r, $kind) => $kind === 'ride' && ! ($user->hasRide() && $user->seesPreview()))->map(fn ($r) => [
                'title'  => $r['title'],
                'detail' => $r['detail'],
                'points' => $r['points'],
                'color'  => $r['color'],
            ])->values(),
            'recent'  => $this->points->recent($user),
            'avatar'  => app(\App\Services\Points\AvatarShop::class)->figure($user, 'run'),
        ]);
    }

    public function seen(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($this->points->enabledFor($user), 404);
        $data = $request->validate(['session_id' => 'required|integer']);
        $this->points->markSeen($user, (int) $data['session_id']);

        return response()->json(['ok' => true]);
    }
}
