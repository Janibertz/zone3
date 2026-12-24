<?php

namespace App\Http\Controllers;

use App\Models\Event;
use App\Models\TrainingPlan;
use App\Services\Triathlon\TriathlonGoal;
use App\Services\PaceFormat;
use App\Services\PeriodizationService;
use App\Services\RacePredictionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class EventController extends Controller
{
    public function index()
    {
        // Ziele ohne Rennen zuerst in ihren laufenden Block ruecken.
        \App\Console\Commands\RollOpenBlocks::rollAll([Auth::id()]);

        // Deactivate any plans whose event has already passed
        TrainingPlan::where('user_id', Auth::id())
            ->where('is_active', true)
            ->whereHas('event', fn ($q) => $q->where('event_date', '<', now()->toDateString()))
            ->update(['is_active' => false]);

        // Für die Prognose am nächsten Rennen — dieselbe Rechnung wie auf
        // Dashboard und Planseite, ohne Modellaufruf.
        $vdot = Auth::user()->runnerProfile?->vdot();

        $events = Auth::user()->events()
            ->orderByRaw("CASE priority WHEN 'A' THEN 1 WHEN 'B' THEN 2 WHEN 'C' THEN 3 ELSE 4 END")
            ->orderBy('event_date')
            ->get()
            ->map(fn (Event $e) => $this->formatEvent($e, $vdot));

        $activePlan = TrainingPlan::where('user_id', Auth::id())
            ->where('is_active', true)
            ->whereHas('event', fn ($q) => $q->where('event_date', '>=', now()->toDateString()))
            ->latest()
            ->first();

        return Inertia::render('Events/Index', [
            'events'              => $events,
            'status'              => session('status'),
            'active_plan_event_id' => $activePlan?->event_id,
            'active_plan_is_open'  => (bool) $activePlan?->event?->isOpen(),
        ]);
    }

    public function store(Request $request)
    {
        // Plan ohne Rennen: Ausrichtung, Testlauf, Start — Name und Blockende
        // ergeben sich daraus.
        if ($request->input('goal_type') === 'open') {
            $open = $this->validateOpen($request);
            Auth::user()->events()->create(Event::openAttributes(
                $open['open_focus'],
                $open['race_distance'] ?? null,
                (bool) ($open['open_test'] ?? true),
                $open['plan_start_date'] ?? null,
            ));

            return redirect()->route('events.index')->with('status', 'event-created');
        }

        // Triathlon: geschlossene Beta, nur freigeschaltete Konten (20.12.2026).
        if (TriathlonGoal::requested($request)) {
            abort_unless(TriathlonGoal::allowed(Auth::user()), 403);
            Auth::user()->events()->create(TriathlonGoal::validate($request, nameRequired: true));

            return redirect()->route('events.index')->with('status', 'event-created');
        }

        $validated = $request->validate([
            'name'                => 'required|string|max:150',
            'event_date'          => 'required|date|after:today',
            'race_distance'       => 'required|string|in:5km,10km,half_marathon,marathon,custom,backyard_ultra',
            'distance_km'         => 'nullable|numeric|min:0.1',
            'priority'            => 'required|in:A,B,C',
            'target_time_hours'   => 'required_unless:race_distance,backyard_ultra|integer|min:0|max:23',
            'target_time_minutes' => 'required_unless:race_distance,backyard_ultra|integer|min:0|max:59',
            'target_yards'        => 'required_if:race_distance,backyard_ultra|nullable|integer|min:1|max:100',
            'notes'               => 'nullable|string|max:1000',
        ]);

        Auth::user()->events()->create($validated);

        return redirect()->route('events.index')->with('status', 'event-created');
    }

    public function update(Request $request, Event $event)
    {
        abort_if($event->user_id !== Auth::id(), 403);

        // Ein Ziel ohne Rennen ändert Ausrichtung und Testlauf; der laufende
        // Block bleibt, wo er ist.
        if ($event->isOpen()) {
            $open = $this->validateOpen($request);
            $attrs = Event::openAttributes($open['open_focus'], $open['race_distance'] ?? null, (bool) ($open['open_test'] ?? true));
            $event->update([
                'open_focus'    => $attrs['open_focus'],
                'open_test'     => $attrs['open_test'],
                'race_distance' => $attrs['race_distance'],
                'name'          => $attrs['name'],
            ]);

            return redirect()->route('events.index')->with('status', 'event-updated');
        }

        // Ein Triathlon bleibt änderbar, auch wenn die Beta danach ausgeblendet wird.
        if ($event->isTriathlon() || TriathlonGoal::requested($request)) {
            abort_unless(TriathlonGoal::allowed(Auth::user(), $event), 403);
            $event->update(TriathlonGoal::validate($request, nameRequired: true, future: false));

            return redirect()->route('events.index')->with('status', 'event-updated');
        }

        $validated = $request->validate([
            'name'                => 'required|string|max:150',
            'event_date'          => 'required|date',
            'race_distance'       => 'required|string|in:5km,10km,half_marathon,marathon,custom,backyard_ultra',
            'distance_km'         => 'nullable|numeric|min:0.1',
            'priority'            => 'required|in:A,B,C',
            'target_time_hours'   => 'required_unless:race_distance,backyard_ultra|integer|min:0|max:23',
            'target_time_minutes' => 'required_unless:race_distance,backyard_ultra|integer|min:0|max:59',
            'target_yards'        => 'required_if:race_distance,backyard_ultra|nullable|integer|min:1|max:100',
            'notes'               => 'nullable|string|max:1000',
        ]);

        $event->update($validated);

        return redirect()->route('events.index')->with('status', 'event-updated');
    }

    public function destroy(Event $event)
    {
        abort_if($event->user_id !== Auth::id(), 403);
        $event->delete();

        return redirect()->route('events.index');
    }

    /** @return array<string, mixed> */
    private function validateOpen(Request $request): array
    {
        return $request->validate([
            'open_focus'      => 'required|in:base,speed,maintain',
            'race_distance'   => 'nullable|in:5km,10km',
            'open_test'       => 'boolean',
            'plan_start_date' => 'nullable|date|after_or_equal:today',
        ]);
    }

    private function formatEvent(Event $e, ?float $vdot = null): array
    {
        $plan = $e->latestPlan;

        // Alles in Sekunden — die Seite schreibt es wie eine Uhr (1:29:59).
        $prediction = ($vdot && $e->days_until >= 0 && ! $e->isBackyard() && ! $e->isOpen() && ! $e->isTriathlon())
            ? app(RacePredictionService::class)->forVdot($vdot, $e->race_distance, $e->distance_km)
            : null;
        $resultMin = $plan && ($plan->actual_time_hours || $plan->actual_time_minutes)
            ? (int) $plan->actual_time_hours * 60 + (int) $plan->actual_time_minutes
            : null;

        return [
            'id'                     => $e->id,
            'name'                   => $e->name,
            'goal_type'              => $e->goal_type ?? 'race',
            'open_focus'             => $e->open_focus,
            'open_test'              => (bool) $e->open_test,
            'block_number'           => $e->block_number,
            'event_date'             => $e->event_date->format('Y-m-d'),
            'race_distance'          => $e->race_distance,
            'distance_km'            => $e->distance_km,
            'sport'                  => $e->sport ?? Event::SPORT_RUN,
            'legs'                   => $e->triathlonLegs(),
            'distance_label'         => $e->distance_label,
            'priority'               => $e->priority,
            'target_time_hours'      => $e->target_time_hours,
            'target_time_minutes'    => $e->target_time_minutes,
            'target_yards'           => $e->target_yards,
            'target_time_formatted'  => $e->target_time_formatted,
            'notes'                  => $e->notes,
            'days_until'             => $e->days_until,
            'plan_is_active'         => (bool) $plan?->is_active && $e->days_until >= 0,
            'plan_generated_at'      => $plan?->created_at?->format('d.m.Y H:i'),
            'race_km'                => $e->race_km,
            'target_seconds'         => $e->target_minutes ? $e->target_minutes * 60 : null,
            'target_pace'            => $e->target_pace_seconds ? PaceFormat::target($e->target_pace_seconds) : null,
            'predicted_seconds'      => $prediction['total_sec'] ?? null,
            'result_seconds'         => $resultMin ? $resultMin * 60 : null,
            'progress'               => $plan && $e->days_until >= 0 ? app(PeriodizationService::class)->progress($e) : null,
            // Phasen ab Planstart für den Streifen im mutigen Kopf (Paket 6).
            'phase_track'            => $plan && $e->days_until >= 0 ? app(PeriodizationService::class)->track($e) : [],
        ];
    }
}
