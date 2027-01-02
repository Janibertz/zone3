<?php

namespace App\Jobs;

use App\Models\Event;
use App\Models\TrainingPlan;
use App\Services\Plan\WeekAvailability;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\AI\TrainingPlanGenerator;
use App\Services\PlanBuildProgress;
use App\Services\PlanContextBuilder;
use App\Services\WebPushService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * User-triggered training plan generation for a specific event.
 *
 * Runs in the queue (not the web request) so the single-threaded `php artisan serve`
 * web process is never blocked by the 100s+ OpenAI reasoning call. Generation state is
 * tracked on the event via `plan_generating` / `plan_error`; the frontend polls it.
 */
class GenerateEventTrainingPlanJob implements ShouldQueue
{
    use Queueable;

    public int $tries   = 1;
    public int $timeout = 1800; // matches the queue worker timeout — the AI call can take 100s+

    public function __construct(
        public readonly int $eventId,
        public readonly int $userId,
    ) {}

    public function handle(
        TrainingPlanGenerator $planner,
        WebPushService $webPush,
        PlanContextBuilder $contextBuilder,
    ): void
    {
        $user  = User::find($this->userId);
        $event = Event::where('id', $this->eventId)->where('user_id', $this->userId)->first();

        if (! $user || ! $event) {
            return;
        }

        if ($event->days_until < 0) {
            $event->update(['plan_generating' => false, 'plan_generating_at' => null, 'plan_error' => 'Event liegt in der Vergangenheit.']);
            return;
        }

        // ── Kontext ──────────────────────────────────────────────────────────
        // Sammeln, Wochengeruest und Garmin-Zusammenfassung liegen im
        // PlanContextBuilder — die Neuberechnung nutzt denselben Weg.
        $existingPlan = TrainingPlan::where('event_id', $event->id)
            ->where('user_id', $user->id)
            ->latest()
            ->first();

        // Tagesausnahmen (Sonntagsfrage, „Spätere Wochen“, Coach) hängen am
        // Plan. Sie gehören dem Athleten, nicht dem Plan: auch die des
        // laufenden Plans eines anderen Ziels (Übergabe vom Ziel ohne Rennen)
        // gelten weiter.
        $overridePlanIds = TrainingPlan::where('user_id', $user->id)
            ->where(fn ($q) => $q->where('event_id', $event->id)->orWhere('is_active', true))
            ->pluck('id');

        $context  = $contextBuilder->build($user, $event, WeekAvailability::carryOver($overridePlanIds) ?? []);
        $skeleton = $context->skeleton;

        // Für die Schritt-Anzeige auf der Planseite (PlanBuildProgress).
        PlanBuildProgress::mark($event->id, 'form', PlanBuildProgress::formFacts($context));
        PlanBuildProgress::mark($event->id, 'weeks', PlanBuildProgress::weekFacts($context));

        $existingPlanIds   = TrainingPlan::where('event_id', $event->id)->where('user_id', $user->id)->pluck('id');
        // Auch „verpasst“: sonst hinge die Einheit an einem gelöschten Plan.
        $preservedSessions = TrainingSession::whereIn('training_plan_id', $existingPlanIds)
            ->whereIn('status', TrainingSession::SETTLED)
            ->get();

        // Der Stand vor der Erstellung. Beim ersten Plan leer, bei einer vom
        // Nutzer angestossenen Neuerstellung nicht — beides gehoert in den
        // Aenderungsverlauf.
        $sessionsBefore = TrainingSession::whereIn('training_plan_id', $existingPlanIds)
            ->where('status', 'planned')
            ->get();

        // ── Call AI ──────────────────────────────────────────────────────────
        PlanBuildProgress::mark($event->id, 'model');
        $planner->withCoach($user->coach?->personality_prompt)->forUser($user->id);
        try {
            $aiSessions = $planner->generateEventTrainingPlan($context);
        } catch (\Throwable $e) {
            Log::error('GenerateEventTrainingPlanJob: OpenAI error', ['error' => $e->getMessage(), 'event_id' => $event->id]);
            $event->update(['plan_generating' => false, 'plan_generating_at' => null, 'plan_error' => 'Der Coach konnte gerade keinen Plan erstellen. Bitte versuche es erneut.']);
            return;
        }

        if (! $aiSessions) {
            $event->update(['plan_generating' => false, 'plan_generating_at' => null, 'plan_error' => 'Plan konnte nicht erstellt werden. Bitte versuche es erneut.']);
            return;
        }

        // ── Prüfen und reparieren ────────────────────────────────────────────
        // Bis hierher war der Prompt die einzige Durchsetzung. Der Validator
        // gleicht die Antwort gegen das Gerüst ab und protokolliert, was er
        // korrigieren musste.
        $eventDateStr = $event->event_date->format('Y-m-d');

        $checked    = app(\App\Services\TrainingPlanValidator::class)
            ->validate($aiSessions, $skeleton, $eventDateStr);
        $aiSessions = $checked['sessions'];
        PlanBuildProgress::mark($event->id, 'check', ['corrections' => count($checked['report'] ?? [])]);

        if ($checked['report']) {
            Log::info('Plan validator corrected the AI output', [
                'event_id'    => $event->id,
                'corrections' => $checked['report'],
            ]);
        }

        PlanBuildProgress::mark($event->id, 'save', ['sessions' => count($aiSessions)]);

        // Alles oder nichts (seit 04.12.2026): bricht das Speichern ab, steht
        // der alte Plan unverändert da — vorher blieb ein halber Zustand
        // zurück (alter Plan gelöscht, Einheiten ohne Plan-ID).
        DB::beginTransaction();
        try {
            // Ein laufendes Ziel ohne Rennen uebergibt an das Rennen: die
            // laufende Woche bleibt, ab Montag gilt dieser Plan.
            // Vor allem anderen und frisch gelesen: eine Eingabe während des
            // Modellaufrufs soll nicht verloren gehen.
            $carriedOverrides = WeekAvailability::carryOver($overridePlanIds);

            if (! $event->isOpen() && ($open = \App\Services\Plan\OpenGoalHandover::activeOpenPlan($user->id, $event->id))) {
                app(\App\Services\Plan\OpenGoalHandover::class)->handOver($open, $event);
            }

            // Die Pläne, die dieser Plan ablöst — vor dem Abschalten
            // festgehalten. Ihre künftigen Einheiten räumt
            // RetiredPlanSessions auf, sobald der neue Plan steht.
            $replacedPlanIds = \App\Services\Plan\RetiredPlanSessions::plansReplacedBy($user->id, $event);

            // One-active-plan rule: deactivate all other plans
            TrainingPlan::where('user_id', $user->id)->update(['is_active' => false]);

            // Was der Athlet selbst gesetzt hat, ueberlebt die Neuberechnung.
            // Ohne diese Ausnahme verschwand ein im Chat bestellter Longrun
            // beim naechsten Durchlauf still wieder.
            TrainingSession::whereIn('training_plan_id', $existingPlanIds)
                ->where('status', 'planned')
                ->whereNull('pinned_at')
                ->delete();
            TrainingPlan::where('event_id', $event->id)->where('user_id', $user->id)->delete();

            $plan = TrainingPlan::create([
                'user_id'  => $user->id,
                'event_id' => $event->id,
                'sessions' => $aiSessions,
                'availability_overrides' => $carriedOverrides,
                'context'  => [
                    'activities_used'    => count($context->recentActivities),
                    'wellbeing_entries'  => count($context->wellbeing),
                    'has_runner_profile' => $context->profile !== null,
                    'days_until_event'   => $event->days_until,
                    'used_garmin'        => $context->garminText !== null,
                    'weekly_pattern'     => collect($skeleton['weeks'])
                        ->map(fn ($w) => $w['planned'])->all(),
                    'corrections'        => $checked['report'],
                ],
            ]);

            DB::table('training_plans')
                ->where('id', $plan->id)
                ->update(['is_active' => true, 'needs_plan_update' => false, 'needs_plan_update_at' => null]);

            // Der alte Plan ist geloescht; die gesetzten Einheiten haengen
            // sonst an einer Plan-ID, die es nicht mehr gibt — die Planseite
            // laedt ausschliesslich Einheiten des aktiven Plans und haette
            // sie damit nicht mehr gezeigt.
            TrainingSession::where('user_id', $user->id)
                ->where('event_id', $event->id)
                ->whereNotNull('pinned_at')
                ->where('status', 'planned')
                ->update(['training_plan_id' => $plan->id]);

            // Abgelöste Pläne verlieren ihre künftigen offenen Einheiten,
            // gepinnte ziehen hierher um (Jan, 11.12.2026). Der Planer kannte
            // sie schon (PlanContextBuilder::pinnedSessions()), sie zählen
            // wie erhaltene Einheiten.
            $carried = \App\Services\Plan\RetiredPlanSessions::settle($replacedPlanIds, $plan);
            $preservedSessions = $preservedSessions->concat($carried['moved_sessions']);

            // Erhaltene Einheiten blockieren ihren Tag nur für Läufe. Vorher
            // fiel an einem Doppel-Tag die Krafteinheit mit weg, sobald der
            // Lauf von Strava importiert und damit erhalten war.
            $preservedRunDates = $preservedSessions
                ->reject(fn ($s) => in_array($s->type, ['strength', 'core', 'mobility'], true))
                ->pluck('planned_date')
                ->map(fn ($d) => $d->format('Y-m-d'))
                ->unique()
                ->flip()
                ->toArray();

            $preservedExtraDates = $preservedSessions
                ->filter(fn ($s) => in_array($s->type, ['strength', 'core', 'mobility'], true))
                ->pluck('planned_date')
                ->map(fn ($d) => $d->format('Y-m-d'))
                ->unique()
                ->flip()
                ->toArray();

            foreach ($preservedSessions as $session) {
                $session->update(['training_plan_id' => $plan->id]);
            }

            foreach ($aiSessions as $i => $s) {
                $date  = $s['date'] ?? '';
                $extra = in_array($s['type'] ?? '', ['strength', 'core', 'mobility'], true);

                // Gleiche Sorte an diesem Tag schon erhalten → nicht doppeln.
                if ($extra ? isset($preservedExtraDates[$date]) : isset($preservedRunDates[$date])) {
                    continue;
                }

                // Ruhetag neben einer erhaltenen Einheit wäre widersprüchlich.
                if (($s['type'] ?? '') === 'rest' && (isset($preservedRunDates[$date]) || isset($preservedExtraDates[$date]))) {
                    continue;
                }
                TrainingSession::create([
                    'user_id'          => $user->id,
                    'training_plan_id' => $plan->id,
                    'event_id'         => $event->id,
                    'planned_date'     => $s['date'],
                    'type'             => $s['type'] ?? 'easy_run',
                    'title'            => $s['title'] ?? '',
                    'description'      => $s['description'] ?? '',
                    'distance_km'      => ($s['distance_km'] ?? 0) ?: null,
                    'duration_min'     => ($s['duration_min'] ?? 0) ?: null,
                    'pace_target'      => (empty($s['pace_target']) || $s['pace_target'] === 'null') ? null : $s['pace_target'],
                    'zone'             => $s['zone'] ?? null,
                    'intensity'        => $s['intensity'] ?? 'low',
                    'exercises'        => ! empty($s['exercises']) && is_array($s['exercises']) ? $s['exercises'] : null,
                    // Radeinheiten kommen fertig aus dem Gerüst (Schritte in
                    // % FTP), Laufeinheiten aus dem Katalog (RunWorkouts) —
                    // beide setzt der Validator.
                    'sport_type'       => $s['sport_type'] ?? null,
                    'steps'            => ! empty($s['steps']) && is_array($s['steps']) ? $s['steps'] : null,
                    'workout_variant'  => $s['workout'] ?? null,
                    'comeback_key'     => $context->comebackMark(),
                    'volume_step'      => $context->volumeMark(),
                    'week_feel'        => $context->weekFeelMark((string) $s['date']),
                    'start_km'         => $context->startMark((string) $s['date']),
                    'status'           => 'planned',
                    'sort_order'       => $i,
                ]);
            }

            // Der Verlauf, gegen das was wirklich geschrieben wurde.
            //
            // Er stand vorher weiter oben und verglich den vom Validator
            // geprueften Plan — was die Anlege-Schleife danach ueberspringt,
            // sah er nicht. Was der Athlet im Verlauf liest, soll das sein,
            // was in seinem Plan steht.
            app(\App\Services\PlanRevisionRecorder::class)->record(
                user:        $user,
                event:       $event,
                newPlan:     $plan,
                oldSessions: $sessionsBefore,
                newSessions: TrainingSession::where('training_plan_id', $plan->id)
                    ->where('status', 'planned')
                    ->get()
                    ->map(fn (TrainingSession $written) => [
                        'date'         => $written->planned_date->format('Y-m-d'),
                        'type'         => $written->type,
                        'title'        => $written->title,
                        'distance_km'  => $written->distance_km,
                        'duration_min' => $written->duration_min,
                    ])->all(),
                corrections: $checked['report'] ?? [],
                triggeredBy: $sessionsBefore->isEmpty() ? 'initial' : 'manual',
            );

            // ── Aktivitäten im Planfenster abgleichen ────────────────────────
            // Dieselbe Regel wie beim Import (ActivityImportService::matchWindow()):
            // mit Schnappschuss, und ohne Einheiten zu löschen, die der
            // Athlet eingeplant hat.
            $planDates = collect($aiSessions)->pluck('date')->filter();

            if ($planDates->isNotEmpty()) {
                app(\App\Services\ActivityImportService::class)
                    ->matchWindow($user, $plan, $planDates->min(), $planDates->max());
            }

            // Auf welche Krankheit der Plan jetzt eingestellt ist — damit
            // plan:auto-update morgens sieht, ob sich daran etwas geändert hat.
            \App\Models\RunnerProfile::where('user_id', $user->id)
                ->update(['plan_comeback_key' => $context->comeback['key'] ?? null]);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('GenerateEventTrainingPlanJob: database error', ['error' => $e->getMessage(), 'event_id' => $event->id]);
            // Was im Speichern am Event geändert wurde, ist zurückgerollt.
            $event->refresh();
            $event->update(['plan_generating' => false, 'plan_generating_at' => null, 'plan_error' => 'Plan konnte nicht gespeichert werden. Bitte versuche es erneut.']);
            return;
        }

        // Clear cached coaching messages so the dashboard regenerates with the new plan context
        $user->runnerProfile?->update([
            'today_recommendation' => null,
            'recommendation_date'  => null,
        ]);

        // Success — clear generation state
        $event->update(['plan_generating' => false, 'plan_generating_at' => null, 'plan_error' => null]);

        if ($user->push_notifications_enabled && $user->notify_plan_updated) {
            $coachName = $user->coach?->name ?? 'Dein Coach';
            $webPush->sendToUser(
                $user,
                "{$coachName} hat deinen Plan fertig 🗓️",
                "Dein Trainingsplan für {$event->name} ist bereit.",
                "/events/{$event->id}/plan"
            );
        }

        // Race prediction is skipped for Backyard (it uses deterministic yard readiness)
        if (! $event->isBackyard()) {
            GenerateRacePredictionJob::dispatch($plan->id)->delay(now()->addSeconds(5));
        }

        Log::info('GenerateEventTrainingPlanJob: plan generated', ['event_id' => $event->id, 'sessions' => count($aiSessions)]);
    }

    /** Reset generation state if the job fails hard (e.g. timeout). */
    public function failed(\Throwable $e): void
    {
        Event::where('id', $this->eventId)->update([
            'plan_generating'    => false,
            'plan_generating_at' => null,
            'plan_error'         => 'Plan-Erstellung fehlgeschlagen. Bitte versuche es erneut.',
        ]);
    }
}
