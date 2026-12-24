<?php

namespace App\Http\Controllers;

use App\Models\TrainingSession;
use App\Services\Ride\RideLive;
use App\Services\Ride\RidePlan;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Live-Ansicht am iPhone neben dem Laptop (siehe `RideLive`). Geschlossene
 * Beta wie ganz Zone3 Ride: nur mit `users.ride_enabled`.
 */
class RideLiveController extends Controller
{
    /** Der Laptop meldet seinen Stand, einmal pro Sekunde. */
    public function beat(Request $request, TrainingSession $session)
    {
        $user = $request->user();
        abort_if($session->user_id !== $user->id, 403);
        abort_unless($user->hasRide(), 404);

        $data = $request->validate([
            'phase'      => ['required', Rule::in(['riding', 'paused', 'ended'])],
            'paused_by'  => ['nullable', Rule::in(['hand', 'auto'])],
            'elapsed'    => ['required', 'integer', 'min:0', 'max:100000'],
            'power'      => ['required', 'integer', 'min:0', 'max:3000'],
            'target'     => ['required', 'integer', 'min:0', 'max:3000'],
            'heart_rate' => ['nullable', 'integer', 'min:20', 'max:250'],
            'cadence'    => ['nullable', 'integer', 'min:0', 'max:250'],
            'bias'       => ['nullable', 'numeric', 'min:0.5', 'max:1.5'],
            'grade'      => ['nullable', 'numeric', 'min:-10', 'max:20'],
            'steering'   => ['nullable', 'boolean'],
        ]);

        return response()->json(['commands' => RideLive::beat($user, $session, $data)]);
    }

    public function show(Request $request)
    {
        $user = $request->user();
        abort_unless($user->hasRide(), 404);

        return Inertia::render('Ride/Live', [
            'live'  => self::present($user, withPlan: true),
            'urls'  => [
                'state'   => route('ride.live.state'),
                'command' => route('ride.live.command'),
                'clear'   => route('ride.live.clear'),
                'back'    => route('dashboard'),
            ],
        ]);
    }

    /** Der Stand für das iPhone. `plan=1` liefert die Abschnitte mit (beim Wechsel der Einheit). */
    public function state(Request $request)
    {
        $user = $request->user();
        abort_unless($user->hasRide(), 404);

        return response()->json(['live' => self::present($user, withPlan: $request->boolean('plan'))]);
    }

    public function command(Request $request)
    {
        $user = $request->user();
        abort_unless($user->hasRide(), 404);

        $data = $request->validate(['action' => ['required', Rule::in(RideLive::COMMANDS)]]);

        if (! RideLive::command($user, $data['action'])) {
            return response()->json(['message' => 'Am Laptop läuft gerade keine Fahrt.'], 409);
        }

        return response()->json(['ok' => true]);
    }

    public function clear(Request $request)
    {
        $user = $request->user();
        abort_unless($user->hasRide(), 404);

        // Eine laufende Fahrt lässt sich vom iPhone aus nicht wegräumen.
        if ((RideLive::state($user)['phase'] ?? null) === 'done') {
            RideLive::clear($user);
        }

        return response()->json(['ok' => true]);
    }

    private static function present($user, bool $withPlan): ?array
    {
        $state = RideLive::state($user);
        if (! $state) {
            return null;
        }

        if ($withPlan && $state['phase'] !== 'done') {
            $session = TrainingSession::where('user_id', $user->id)->find($state['session_id']);
            if (! $session) {
                return null;
            }
            $ftp           = RidePlan::reference($user, $session);
            $state['ftp']  = $ftp;
            $state['plan'] = array_map(
                fn ($s) => array_intersect_key($s, array_flip(['i', 'kind', 'label', 'seconds', 'from', 'to', 'low', 'high', 'zone', 'cadence', 'block', 'blocks', 'free', 'fixed', 'test'])),
                RidePlan::segments($session, $ftp, RidePlan::ftp($user) !== null),
            );
        }

        return $state;
    }
}
