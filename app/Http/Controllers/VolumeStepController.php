<?php

namespace App\Http\Controllers;

use App\Jobs\RegeneratePlanJob;
use App\Models\Event;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Services\PeriodizationService;
use App\Services\Plan\ManualReplan;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

/**
 * Die Stufe der Wochenkurve (Vorsichtig · Normal · Mutig), je Rennen
 * gespeichert (`events.volume_step`). Nur in der Vorschau und nur für ein
 * Laufrennen ({@see PeriodizationService::stepApplies()}).
 *
 * Sie gilt ab der nächsten Woche: die laufende bleibt, wie sie steht. Ist
 * die nächste Woche schon geschrieben, rechnet genau sie neu und zählt wie
 * „Plan aktualisieren“ zu den drei am Tag ({@see ManualReplan}). Sind die
 * drei verbraucht, gilt die Stufe trotzdem, und der Sonntagslauf schreibt
 * die Woche damit.
 */
class VolumeStepController extends Controller
{
    public function update(Request $request, Event $event): JsonResponse
    {
        $user = Auth::user();
        abort_if($event->user_id !== $user->id, 403);

        $data = $request->validate([
            'step' => ['required', 'string', Rule::in(array_keys(Event::VOLUME_STEPS))],
        ]);

        $event->setRelation('user', $user);
        if (! PeriodizationService::stepApplies($event)) {
            return response()->json(['error' => 'Die Stufe gibt es nur für ein Laufrennen.'], 422);
        }

        $plan = TrainingPlan::where('event_id', $event->id)->where('is_active', true)->first();
        if (! $plan) {
            return response()->json(['error' => 'Für dieses Rennen läuft kein Plan.'], 422);
        }

        if ($event->volumeStep() === $data['step']) {
            return response()->json(['success' => true, 'step' => $data['step'], 'replanning' => false, 'planned_on' => null]);
        }

        $event->update(['volume_step' => $data['step']]);

        $monday     = CarbonImmutable::today()->startOfWeek()->addWeek();
        $written    = $this->weekIsPlanned($plan, $monday);
        $replanning = $written
            && ManualReplan::allowed($user)
            && RegeneratePlanJob::request(
                $user->id, RegeneratePlanJob::REASON_SETTINGS, 20, $monday->toDateString(), counts: true,
            );

        return response()->json([
            'success'    => true,
            'step'       => $data['step'],
            'replanning' => $replanning,
            // Ohne Neuberechnung schreibt der Sonntagslauf die Woche mit der Stufe.
            'planned_on' => $replanning ? null : $monday->subDay()->toDateString(),
            'limit'      => $written && ! $replanning ? ManualReplan::LIMIT_MESSAGE : null,
        ]);
    }

    private function weekIsPlanned(TrainingPlan $plan, CarbonImmutable $monday): bool
    {
        return TrainingSession::where('training_plan_id', $plan->id)
            ->where('status', 'planned')
            ->whereDate('planned_date', '>=', $monday->toDateString())
            ->whereDate('planned_date', '<=', $monday->addDays(6)->toDateString())
            ->exists();
    }
}
