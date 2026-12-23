<?php

namespace App\Http\Controllers;

use App\Models\TrainingSession;
use App\Services\Bike\BikeWorkoutResolver;
use App\Services\Ride\RideExecution;
use App\Services\Ride\RidePlan;
use App\Services\Ride\RideRecorder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/**
 * Zone3 Ride, Paket R1 „Fahren“ (Jan, 23.12.2026): eine Radeinheit aus dem
 * Plan direkt in Zone3 fahren. Der Browser bzw. die App koppelt den
 * Smart-Trainer per Bluetooth und steuert ihn im ERG-Modus; der Server
 * liefert die Zeitachse und nimmt am Ende die Fahrt an.
 *
 * Geschlossene Beta: nur für Konten mit `users.ride_enabled`.
 */
class RideController extends Controller
{
    public function show(TrainingSession $session)
    {
        $user = Auth::user();
        abort_if($session->user_id !== $user->id, 403);
        abort_unless($user->hasRide(), 404);
        abort_unless($session->hasBikeSteps(), 404);

        // Schon gefahren: die Fahrt zeigt die Aktivitätsseite.
        if (! $session->isOpen() && $session->activity_id) {
            return redirect()->route('activities.show', $session->activity_id);
        }

        $ftp      = RidePlan::ftp($user);
        $segments = RidePlan::segments($session);
        $load     = BikeWorkoutResolver::load($session->steps ?? []);

        return Inertia::render('Ride/Show', [
            'session' => [
                'id'      => $session->id,
                'title'   => $session->title,
                'day'     => $session->planned_date->locale('de')->isoFormat('dddd, D. MMMM'),
                'today'   => $session->planned_date->isToday(),
                'seconds' => array_sum(array_column($segments, 'seconds')),
                'if'      => $load['if'],
                'tss'     => $load['tss'],
            ],
            'segments' => $segments,
            'ftp'      => $ftp,
            'refusal'  => RidePlan::refusal($user, $session),
            'coach'    => $user->coach?->only(['name', 'slug']),
            // Der Simulator fährt die Einheit ohne Trainer ab: zum Ansehen
            // und für die Browser-Tests. In der Produktion nur für Admins,
            // und dort wird eine simulierte Fahrt nie gespeichert.
            'simulator' => [
                'allowed' => ! app()->isProduction() || (bool) $user->is_admin,
                'saves'   => ! app()->isProduction(),
            ],
            'urls' => [
                'finish' => route('ride.finish', $session->id),
                'ftp'    => route('more.bike', ['feld' => 'ftp']),
                'back'   => route('dashboard'),
            ],
        ]);
    }

    public function finish(Request $request, TrainingSession $session, RideRecorder $recorder, RideExecution $execution)
    {
        $user = Auth::user();
        abort_if($session->user_id !== $user->id, 403);
        abort_unless($user->hasRide(), 404);
        abort_unless($session->hasBikeSteps(), 404);

        $data = $request->validate([
            // Nicht aus der Zukunft und höchstens zwei Tage alt (eine Fahrt,
            // die ohne Netz endete, kommt beim nächsten Öffnen nach).
            'started_at'  => ['required', 'integer', 'min:' . now()->subDays(2)->getTimestamp(), 'max:' . now()->addMinutes(5)->getTimestamp()],
            'device'      => ['nullable', 'string', 'max:120'],
            'simulated'   => ['sometimes', 'boolean'],
            // Sechs Stunden mit einem Punkt je Sekunde. Die einzelnen Punkte
            // prüft und begrenzt der RideRecorder — 100.000 Regeln je Anfrage
            // wären im Validator eine Sache von Sekunden.
            'samples'     => ['required', 'array', 'min:' . RidePlan::MIN_SECONDS, 'max:21600'],
            'laps'        => ['required', 'array', 'min:1', 'max:400'],
            'laps.*.i'    => ['required', 'integer', 'min:0', 'max:400'],
            'laps.*.from' => ['required', 'integer', 'min:0', 'max:100000'],
            'laps.*.to'   => ['required', 'integer', 'min:1', 'max:100000'],
        ], [
            'samples.min' => 'Die Fahrt war zu kurz zum Speichern.',
        ]);

        if (! RidePlan::ftp($user)) {
            return response()->json(['message' => 'Trag zuerst deine FTP ein.'], 422);
        }

        if (($data['simulated'] ?? false) && app()->isProduction()) {
            return response()->json(['message' => 'Eine simulierte Fahrt wird nicht gespeichert.'], 422);
        }

        // Die Einheit ist schon mit einer anderen Aktivität erledigt (Uhr lief
        // mit und war schneller): die Fahrt wird trotzdem gespeichert, der
        // gemeinsame Abgleich hängt sie an dieselbe Zeile.
        $activity = $recorder->save($user, $session, $data);
        $ftp      = RidePlan::ftp($user);
        $np       = $activity->weighted_average_watts;
        $if       = $np && $ftp ? $np / $ftp : null;

        return response()->json([
            'activity_id' => $activity->id,
            'url'         => route('activities.show', $activity->id),
            'execution'   => $execution->compare($activity),
            'summary'     => [
                'seconds'   => (int) $activity->moving_time,
                'heartrate' => $activity->average_heartrate ? (int) round($activity->average_heartrate) : null,
                'np'        => $np ? (int) $np : null,
                'watts'     => $activity->average_watts ? (int) round($activity->average_watts) : null,
                'tss'       => $if ? (int) round($activity->moving_time / 3600 * $if ** 2 * 100) : null,
            ],
        ]);
    }
}
