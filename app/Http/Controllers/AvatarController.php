<?php

namespace App\Http\Controllers;

use App\Services\Points\AvatarShop;
use App\Services\Points\ItemUpgrades;
use App\Services\Points\Points;
use App\Services\Points\SpaceView;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Avatar-Studio und Shop (Paket P2, 23.12.2026). Nur mit Vorschau.
 */
class AvatarController extends Controller
{
    public function __construct(
        private readonly Points $points,
        private readonly AvatarShop $shop,
        private readonly SpaceView $spaces,
        private readonly ItemUpgrades $upgrades,
    ) {}

    /** Trainingsraum je Sportart (P3). */
    public function room(Request $request): Response
    {
        $user = $this->ready($request);

        return Inertia::render('More/Room', $this->spaces->room($user, $this->points) + ['sport' => $this->sport($request)]);
    }

    /** Trainingsplatz je Sportart (P3). */
    public function place(Request $request): Response
    {
        $user = $this->ready($request);

        return Inertia::render('More/Place', $this->spaces->places($user, $this->points) + ['sport' => $this->sport($request)]);
    }

    private function sport(Request $request): string
    {
        return in_array($request->query('sport'), ['run', 'bike', 'swim'], true) ? $request->query('sport') : 'run';
    }

    public function studio(Request $request): Response
    {
        $user = $this->ready($request);

        return Inertia::render('More/Avatar', $this->shop->studio($user, $this->points) + [
            'sport' => in_array($request->query('sport'), ['run', 'bike', 'swim'], true) ? $request->query('sport') : 'run',
        ]);
    }

    public function shop(Request $request): Response
    {
        $user = $this->ready($request);

        return Inertia::render('More/Shop', $this->shop->shop($user, $this->points));
    }

    public function buy(Request $request): JsonResponse
    {
        $user = $this->ready($request);
        $data = $request->validate(['item' => ['required', 'string', 'max:60']]);

        if ($error = $this->shop->buy($user, $data['item'], $this->points)) {
            return response()->json(['message' => $error], 422);
        }

        return response()->json(['ok' => true, 'summary' => $this->points->summary($user->fresh())]);
    }

    /** Seite eines Teils: vom Einsteiger zum Profi, und wie der Athlet mitwächst (P3). */
    public function item(Request $request, string $item): Response
    {
        $user   = $this->ready($request);
        $detail = $this->upgrades->detail($user, $item, $this->shop, $this->points);
        abort_unless($detail, 404);

        return Inertia::render('More/Item', $detail);
    }

    public function upgrade(Request $request): JsonResponse
    {
        $user = $this->ready($request);
        $data = $request->validate(['item' => ['required', 'string', 'max:60']]);

        if ($error = $this->upgrades->upgrade($user, $data['item'], $this->shop, $this->points)) {
            return response()->json(['message' => $error], 422);
        }

        return response()->json(['ok' => true, 'summary' => $this->points->summary($user->fresh())]);
    }

    public function wear(Request $request): JsonResponse
    {
        $user = $this->ready($request);
        $data = $request->validate(['item' => ['required', 'string', 'max:60']]);

        abort_unless($this->shop->wear($user, $data['item']), 422, 'Das gehört dir noch nicht.');

        return response()->json(['ok' => true]);
    }

    private function ready(Request $request)
    {
        $user = $request->user();
        abort_unless($this->points->enabledFor($user), 404);
        $this->points->sync($user);
        $this->shop->grantEarned($user);

        return $user;
    }
}
