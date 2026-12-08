<?php

namespace App\Services\Run;

use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingSession;
use App\Services\AI\SessionContentService;
use App\Services\PlanContextBuilder;
use App\Services\TrainingPaceService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Eine neue Zielzeit erreicht die geplanten Läufe, ohne Modell (Jan, 08.12.2026).
 *
 * Das Gerüst kennt die Zielzeit nicht: ein neues Ziel macht keinen Tag
 * veraltet, und „Plan aktualisieren" ließ die Renntempo-Abschnitte beim
 * alten Ziel. Ein Neubau dafür wäre ein voller Modellaufruf je Änderung —
 * wer das Ziel oft anpasst, hätte den Plan jedes Mal neu bauen lassen.
 *
 * Hier werden nur die Abschnitte im Renntempo nachgerechnet: `race` (auf
 * der Rampe von der Form zum Ziel, je Tag über
 * {@see PlanContextBuilder::racePaceOn()}) und `target_pace` (das Ziel
 * selbst, wenn die Form schon schneller ist). Der Ablauf bleibt; ein
 * Abschnitt nach Strecke behält seine Meter, die geschätzte Dauer folgt.
 * Läuft die Rampe nach dem neuen Ziel nicht mehr (Form schneller als das
 * Ziel), wird aus `race` wieder `target_pace`, und umgekehrt.
 *
 * Gespeichert mit Beobachtern — die Uhren bekommen die Einheiten neu.
 * Zählt nicht in die drei Neuberechnungen am Tag (ManualReplan).
 */
class RacePaceRefresh
{
    public function __construct(
        private readonly RunWorkouts $catalog,
        private readonly TrainingPaceService $paces,
    ) {}

    /** @return int  Zahl der geänderten Einheiten */
    public function forEvent(Event $event): int
    {
        if (! $event->exists || $event->isOpen() || ! $event->target_minutes) {
            return 0;
        }

        $profile = RunnerProfile::where('user_id', $event->user_id)->first();
        $info    = $profile?->vdotInfo();
        if (! $info) {
            return 0;
        }

        $table = $this->paces->forEvent($event, $info['value'], $info['label'] ?? null);
        if (! $table || empty($table['target_pace'])) {
            return 0;
        }

        $sessions = TrainingSession::where('user_id', $event->user_id)
            ->whereHas('trainingPlan', fn ($q) => $q->where('event_id', $event->id)->where('is_active', true))
            ->where('status', 'planned')
            ->whereDate('planned_date', '>=', now()->toDateString())
            ->whereNull('sport_type')
            ->whereNotNull('steps')
            ->orderBy('planned_date')
            ->get();

        $changed = DB::transaction(function () use ($sessions, $event, $table) {
            $changed = 0;
            foreach ($sessions as $session) {
                if ($this->repace($session, $event, $table)) {
                    $session->save();
                    $changed++;
                }
            }

            return $changed;
        });

        if ($changed > 0) {
            Log::info('Renntempo geplanter Läufe an die neue Zielzeit angepasst', [
                'user_id'  => $event->user_id,
                'event_id' => $event->id,
                'ziel'     => $table['target_pace'],
                'sessions' => $changed,
            ]);
        }

        return $changed;
    }

    private function repace(TrainingSession $session, Event $event, array $table): bool
    {
        if (! is_array($session->steps)) {
            return false;
        }

        $ramp = PlanContextBuilder::racePaceOn($event, $session->planned_date->toDateString(), $table);
        $pace = $ramp ?? $table['target_pace'];
        $key  = $ramp !== null ? PaceKeys::RACE : 'target_pace';

        $steps = $session->steps;
        $dirty = false;

        foreach ($steps as $i => $step) {
            $old = is_array($step) ? ($step['pace_key'] ?? null) : null;
            if (! in_array($old, [PaceKeys::RACE, 'target_pace'], true) || empty($step['pace_target'])) {
                continue;
            }
            if ($old === $key && $step['pace_target'] === $pace) {
                continue;
            }

            $steps[$i]['pace_key']    = $key;
            $steps[$i]['pace_target'] = $pace;
            if (! empty($step['distance_m'])) {
                $steps[$i]['duration_min'] = round((float) $step['distance_m'] / 1000 * PaceKeys::mid($pace) / 60, 2);
            }
            $dirty = true;
        }

        if (! $dirty) {
            return false;
        }

        $session->steps        = $steps;
        $session->duration_min = (int) round($this->catalog->totalMinutes($steps));
        $session->distance_km  = SessionContentService::stepsTotalKm($steps) ?? $session->distance_km;
        $session->pace_target  = $this->catalog->headline($session->workout_variant, $steps)['pace_target'] ?? $session->pace_target;

        return true;
    }
}
