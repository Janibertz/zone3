<?php

namespace App\Http\Controllers;

use App\Jobs\GenerateRacePredictionJob;
use App\Jobs\GenerateSessionReviewJob;
use App\Jobs\RegeneratePlanJob;
use App\Models\TrainingSession;
use App\Services\AI\SessionContentService;
use App\Services\Strength\StrengthCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use App\Services\WorkoutPaceResolver;

class TrainingSessionController extends Controller
{
    /**
     * Eine Einheit für das Details-Sheet (Mockup „Zone3 Details auf Heute“,
     * Jan 28.11.2026): Einheiten ohne Plan haben keine Planseite, also lädt
     * Heute, „Als Nächstes“ und der Kalender sie hier.
     */
    public function show(TrainingSession $session)
    {
        abort_if($session->user_id !== Auth::id(), 403);

        $user = Auth::user();

        return response()->json(['session' => $this->formatSession($session) + [
            'sport_type'   => $session->sport_type,
            'steps'        => $session->steps,
            'zwo_url'      => $session->goesToIndoorApp() ? route('training-sessions.zwo', $session) : null,
            'garmin_bike'  => \App\Services\Garmin\GarminBikeBuilder::supports($session),
            'watch_url'    => \App\Services\Watch\AppleWorkoutWriter::offered($session, ! $user->offersAppleWatch())
                ? route('training-sessions.apple-workout', $session) : null,
            // Der Laufclub ohne eigenes Workout: kein Uhr-Knopf (Jan, 08.12.2026).
            'fixed'        => $session->isFixedAppointment() && ! $session->carriesOwnWorkout(),
            'can_change'   => \App\Services\SessionScheduleService::canChange($session)
                && $session->planned_date->toDateString() >= today()->toDateString(),
            // Eine verpasste Einheit lässt sich nachholen: auf heute oder später legen.
            'can_move'     => \App\Services\SessionScheduleService::canMove($session)
                && ($session->status === TrainingSession::STATUS_MISSED
                    || $session->planned_date->toDateString() >= today()->toDateString()),
            // „Eingeplant · vor dem Planstart am 30.11.“
            'plan_starts_on' => $session->training_plan_id ? null : $this->laterPlanStart($user),
        ]]);
    }

    private function laterPlanStart(\App\Models\User $user): ?string
    {
        $start = $user->activeTrainingPlan?->event?->plan_start_date;

        return $start && $start->isAfter(today()) ? $start->toDateString() : null;
    }

    /**
     * Mark a session as completed and let the coach adapt the remaining plan.
     */
    public function complete(Request $request, TrainingSession $session)
    {
        abort_if($session->user_id !== Auth::id(), 403);
        // Ohne Netz abgehakt und inzwischen schon erledigt (Uhr, anderes Gerät): passt.
        if ($request->hasHeader('X-Zone3-Queued') && $session->status === 'completed') {
            return response()->json(['session' => $this->formatSession($session)]);
        }
        // Auch eine verpasste: wer ohne Uhr gelaufen ist, hakt sie nachträglich ab.
        abort_if(! $session->isOpen(), 422);

        $session->update(['status' => 'completed']);
        $this->afterCompletion($session);

        return response()->json(['session' => $this->formatSession($session)]);
    }

    /**
     * Leichter/Schwerer: eine Übung nur in dieser Einheit gegen eine andere
     * tauschen (01.12.2026). Die Einheit wird gepinnt — eine Neuberechnung
     * soll die Wahl des Athleten nicht verwerfen.
     */
    public function swapExercise(Request $request, TrainingSession $session, StrengthCatalog $catalog)
    {
        abort_if($session->user_id !== Auth::id(), 403);
        abort_unless(StrengthCatalog::canSwap($session), 422, 'Diese Einheit lässt sich nicht mehr ändern.');

        $data = $request->validate([
            'index' => 'required|integer|min:0|max:'.(StrengthCatalog::MAX_EXERCISES - 1),
            'key'   => 'required|string|max:60',
        ]);

        $list = $catalog->swap($session, $data['index'], $data['key']);
        abort_if($list === null, 422, 'Diese Übung gibt es nicht.');

        $session->update(['exercises' => $list, 'pinned_at' => $session->pinned_at ?? now()]);

        return response()->json(['session' => $this->formatSession($session->fresh())]);
    }

    /**
     * Das geführte Krafttraining ist fertig: Protokoll speichern, Einheit
     * erledigt (Jan, 01.12.2026). Eine Aktivität der Uhr vom selben Tag hängt
     * sich später an ({@see ActivityImportService::sessionFor()}).
     */
    /**
     * „Als eigene Einheit behalten“ (Mockup „Wartung und Offline“, Board I):
     * ohne Netz abgehakte Kraft, deren Einheit der Plan inzwischen gestrichen
     * hat, wird eine erledigte Einheit ohne Plan mit demselben Protokoll.
     */
    public function offlineKeep(Request $request)
    {
        $data = $request->validate([
            'type'                       => 'required|in:strength,core,mobility',
            'title'                      => 'required|string|max:120',
            'date'                       => 'required|date_format:Y-m-d|after_or_equal:'.now()->subDays(7)->toDateString().'|before_or_equal:'.now()->toDateString(),
            'exercises'                  => 'present|array|max:'.StrengthCatalog::MAX_EXERCISES,
            'exercises.*.key'            => 'required|string|max:60',
            'exercises.*.name'           => 'nullable|string|max:120',
            'exercises.*.sets'           => 'present|array|max:10',
            'exercises.*.sets.*.reps'    => 'nullable|integer|min:0|max:500',
            'exercises.*.sets.*.seconds' => 'nullable|integer|min:0|max:3600',
            'minutes'                    => 'nullable|integer|min:1|max:300',
            'recorded_at'                => 'nullable|date',
        ]);

        $log = array_map(fn ($ex) => [
            'key'  => $ex['key'],
            'name' => $ex['name'] ?? $ex['key'],
            'sets' => array_values(array_map(fn ($set) => array_filter([
                'reps'    => $set['reps'] ?? null,
                'seconds' => $set['seconds'] ?? null,
            ], fn ($v) => $v !== null), $ex['sets'])),
        ], $data['exercises']);

        $session = TrainingSession::create([
            'user_id'      => Auth::id(),
            'planned_date' => $data['date'],
            'type'         => $data['type'],
            'title'        => $data['title'],
            'intensity'    => 'low',
            'status'       => 'completed',
            'duration_min' => $data['minutes'] ?? null,
            'exercises'    => array_map(fn ($ex) => ['key' => $ex['key'], 'name' => $ex['name'], 'sets' => count($ex['sets']), 'reps' => null], $log),
            'strength_log' => [
                'finished_at' => isset($data['recorded_at']) ? \Carbon\Carbon::parse($data['recorded_at'])->toIso8601String() : now()->toIso8601String(),
                'minutes'     => $data['minutes'] ?? null,
                'exercises'   => $log,
            ],
            'pinned_at'    => now(),
        ]);
        $this->afterCompletion($session);

        return response()->json(['session' => $this->formatSession($session->fresh())], 201);
    }

    public function strengthLog(Request $request, TrainingSession $session, StrengthCatalog $catalog)
    {
        abort_if($session->user_id !== Auth::id(), 403);
        if ($request->hasHeader('X-Zone3-Queued') && $session->status === 'completed') {
            return response()->json(['session' => $this->formatSession($session)]);
        }
        abort_unless(StrengthCatalog::canSwap($session) || ($request->hasHeader('X-Zone3-Queued') && $session->isOpen()), 422, 'Diese Einheit ist schon erledigt.');

        $data = $request->validate([
            'started_at'               => 'nullable|date',
            // Ohne Netz gespeichert (28.12.2026): wann das Training fertig war.
            'recorded_at'              => 'nullable|date|after:-8 days|before_or_equal:now',
            'exercises'                => 'required|array|min:1|max:'.StrengthCatalog::MAX_EXERCISES,
            'exercises.*.key'          => 'required|string|max:60',
            'exercises.*.sets'         => 'present|array|max:10',
            'exercises.*.sets.*.reps'  => 'nullable|integer|min:0|max:500',
            'exercises.*.sets.*.seconds' => 'nullable|integer|min:0|max:3600',
        ]);

        $planned = collect($session->exercises)->keyBy('key');
        $log = [];
        foreach ($data['exercises'] as $ex) {
            if (! $planned->has($ex['key'])) {
                continue;
            }
            $log[] = [
                'key'  => $ex['key'],
                'name' => $planned[$ex['key']]['name'] ?? $ex['key'],
                'sets' => array_values(array_map(fn ($s) => array_filter([
                    'reps'    => $s['reps'] ?? null,
                    'seconds' => $s['seconds'] ?? null,
                ], fn ($v) => $v !== null), $ex['sets'])),
            ];
        }

        $finished = $request->hasHeader('X-Zone3-Queued') && isset($data['recorded_at']) ? \Carbon\Carbon::parse($data['recorded_at']) : now();
        $started = isset($data['started_at']) ? \Carbon\Carbon::parse($data['started_at']) : null;
        $minutes = $started && $started->lt($finished) ? (int) round($started->diffInSeconds($finished) / 60) : null;

        $session->update([
            'strength_log' => ['finished_at' => $finished->toIso8601String(), 'minutes' => $minutes, 'exercises' => $log],
            'status'       => 'completed',
        ]);
        $this->afterCompletion($session);

        return response()->json(['session' => $this->formatSession($session->fresh())]);
    }

    /**
     * Was nach dem Abhaken passiert — von Hand und nach dem geführten Training.
     *
     * BEWUSST KEINE Neuberechnung des Plans. Eine abgehakte Einheit ist kein
     * Anlass: der Athlet hat getan, was im Plan stand. Vorher warf genau das
     * den gesamten Restplan neu — und weil ein Sprachmodell nicht
     * deterministisch ist, kam jedes Mal etwas anderes heraus. Was die
     * Einheit an neuer Erkenntnis bringt, fliesst über den Kontext in die
     * nächste planmässige Neuberechnung ein.
     */
    private function afterCompletion(TrainingSession $session): void
    {
        $this->refreshCoachMessages();

        if ($session->trainingPlan) {
            GenerateRacePredictionJob::dispatch($session->trainingPlan->id)->delay(now()->addSeconds(15));
        }

        // Verzögert, damit eine passende Aktivität (Webhook) sich vorher
        // anhängen kann; der Job ist idempotent (reviewed_at).
        GenerateSessionReviewJob::dispatch($session->id)->delay(now()->addSeconds(120));
    }

    /**
     * Mark a session as skipped and let the coach adapt the remaining plan.
     */
    /**
     * Per Geste verschieben: lange druecken, auf einen anderen Tag ziehen.
     * Die Regeln stehen in {@see \App\Services\SessionScheduleService}.
     */
    public function move(Request $request, TrainingSession $session, \App\Services\SessionScheduleService $schedule)
    {
        abort_if($session->user_id !== Auth::id(), 403);

        $data = $request->validate([
            'date' => 'required|date_format:Y-m-d',
            // Die Seite fragt bei einem zweiten Lauf am Tag nach.
            'ask'  => 'sometimes|boolean',
            'mode' => 'sometimes|nullable|in:swap,extra',
        ]);
        // Für alle seit Jans Okay (02.01.2027); ohne `ask` bleibt es beim Verschieben.
        $mode = $data['mode'] ?? null;

        if ($mode === null && $request->boolean('ask') && ($clash = $schedule->clash($session, $data['date']))) {
            return response()->json(['clash' => $clash], 409);
        }

        // „Zusätzlich“ neben ein Rennen gibt es nicht (Jan, 02.01.2027).
        if ($mode === 'extra' && ($schedule->clash($session, $data['date'])['race'] ?? false)) {
            return response()->json(['error' => 'Am Renntag kommt kein Lauf dazu.'], 422);
        }

        try {
            \App\Models\SessionMove::as('athlet', fn () => $mode === 'swap'
                ? $schedule->swap($session, $data['date'])
                : $schedule->move($session, $data['date']));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true]);
    }

    /** Per Wischen loeschen. Ein geleerter Plantag bekommt einen Ruhetag. */
    public function destroy(TrainingSession $session, \App\Services\SessionScheduleService $schedule)
    {
        abort_if($session->user_id !== Auth::id(), 403);

        try {
            $schedule->delete($session);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json(['success' => true]);
    }

    public function skip(Request $request, TrainingSession $session)
    {
        abort_if($session->user_id !== Auth::id(), 403);
        // Auch eine verpasste: mit „Kein Training“ und einem Grund wird aus
        // „verpasst“ die Entscheidung des Athleten („ausgelassen“).
        abort_if(! $session->isOpen(), 422);

        $request->validate([
            'reason' => 'nullable|string|max:200',
        ]);

        // Ein Rennen lässt man nur aus, wenn man krank oder verletzt ist
        // (Jan, 31.12.2026: „Kein Training“ ist bei Rennen ausgeblendet, das
        // Tagesform-Banner bietet es bei Krankheit weiter an).
        if ($session->type === 'race_prep' && ! preg_match('/krank|verletzt/i', (string) $request->reason)) {
            return response()->json(['error' => 'Ein Rennen lässt sich nur wegen Krankheit oder Verletzung auslassen.'], 422);
        }

        $wasMissed = $session->status === TrainingSession::STATUS_MISSED;

        $session->update([
            'status'      => 'skipped',
            'skip_reason' => $request->reason,
        ]);

        // Ein verstrichener Tag, nachträglich als Entscheidung eingetragen:
        // am Plan ab heute ändert das nichts, also auch keine Neuberechnung.
        if ($wasMissed) {
            return response()->json(['session' => $this->formatSession($session)]);
        }

        // „Kein Training heute“ an einer Einheit ohne Plan: Heute bleibt leer.
        if (! $session->training_plan_id) {
            \App\Services\SessionScheduleService::clearTodayIfLeft($session->user, $session->planned_date->toDateString());
        }

        // Eine ausgelassene Einheit IST ein Anlass — hier fehlt dem Plan
        // etwas, und der Athlet erwartet, dass der Coach darauf eingeht.
        $this->triggerCoachReaction($session, RegeneratePlanJob::REASON_SKIP);

        return response()->json(['session' => $this->formatSession($session)]);
    }

    /**
     * Den Plan zur Neuberechnung vormerken — nur mit ausdruecklichem Anlass.
     *
     * Der Anlass wandert bis in den Job durch und entscheidet dort, wie weit
     * die Neuberechnung in die nahe Zukunft hineinreichen darf.
     */
    private function triggerCoachReaction(TrainingSession $session, string $reason): void
    {
        $plan = $session->trainingPlan;

        if ($plan) {
            $plan->update(['needs_plan_update' => true]);
            RegeneratePlanJob::dispatch($session->user_id, $reason)->delay(now()->addSeconds(10));

            if ($session->status === 'completed') {
                GenerateRacePredictionJob::dispatch($plan->id)->delay(now()->addSeconds(15));
            }
        }

        $this->refreshCoachMessages();
    }

    /**
     * Die zwischengespeicherten Coach-Texte verwerfen, damit das Dashboard
     * sie mit dem neuen Stand neu schreibt. Das hat mit der Planung nichts
     * zu tun und kostet keine Planberechnung.
     */
    private function refreshCoachMessages(): void
    {
        Auth::user()->runnerProfile?->update([
            'today_recommendation' => null,
            'recommendation_date'  => null,
        ]);
    }

    /**
     * Store the athlete's answer to the coach's review follow-up question and
     * remember it on the runner profile so future plan generation picks it up.
     */
    public function reviewFeedback(Request $request, TrainingSession $session)
    {
        abort_if($session->user_id !== Auth::id(), 403);
        abort_if(empty($session->review_question), 422);

        $request->validate([
            'feedback' => 'required|string|max:300',
        ]);

        $session->answerReview($request->input('feedback'));

        // Die Antwort fliesst ueber das Gedaechtnis des Coaches in die naechste planmaessige
        // Neuberechnung ein — sie loest keine eigene aus. Wer schreibt, dass
        // die Einheit zu hart war, meint damit die kommenden Wochen und
        // nicht den Plan fuer morgen frueh.
        $this->refreshCoachMessages();

        return response()->json(['session' => $this->formatSession($session->fresh())]);
    }

    /**
     * Save user rating + perceived effort for a completed session.
     */
    public function rate(Request $request, TrainingSession $session)
    {
        abort_if($session->user_id !== Auth::id(), 403);

        $request->validate([
            'rating'           => 'nullable|integer|min:1|max:5',
            'effort_perceived' => 'nullable|integer|min:1|max:10',
            'feeling_notes'    => 'nullable|string|max:300',
        ]);

        $session->update([
            'rating'           => $request->input('rating')           ?: null,
            'effort_perceived' => $request->input('effort_perceived') ?: null,
            'feeling_notes'    => $request->filled('feeling_notes') ? trim($request->input('feeling_notes')) : null,
        ]);

        return response()->json(['session' => $this->formatSession($session->fresh())]);
    }

    /**
     * „Nicht bewerten“: die Einheiten verschwinden aus „Wie lief's?“ und
     * bleiben ohne Bewertung. Eine oder alle offenen auf einmal (`ids`).
     */
    public function skipRating(Request $request)
    {
        $request->validate(['ids' => 'required|array|max:50', 'ids.*' => 'integer']);

        TrainingSession::where('user_id', Auth::id())
            ->whereIn('id', $request->input('ids'))
            ->whereNull('rating_skipped_at')
            ->update(['rating_skipped_at' => now()]);

        return response()->json(['ok' => true]);
    }

    /**
     * Die Radeinheit als .zwo-Datei für Zwift.
     *
     * Nur für Einheiten, deren Schritte in % FTP stehen — eine Laufstruktur
     * in eine Zwift-Datei zu schreiben, ergäbe eine Fahrt ohne Leistungsziel.
     */
    public function zwo(TrainingSession $session, \App\Services\Bike\ZwoWriter $writer)
    {
        abort_if($session->user_id !== Auth::id(), 403);

        abort_unless($session->hasBikeSteps(), 404);

        $xml  = $writer->write($session->titleWithDayPart(), (string) $session->description, $session->steps);
        $name = \Illuminate\Support\Str::slug('zone3-' . $session->planned_date->format('Y-m-d') . '-' . str_replace('×', 'x', $session->titleWithDayPart())) . '.zwo';

        return response($xml, 200, [
            'Content-Type'        => 'application/xml; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
        ]);
    }

    /**
     * Die Laufeinheit als .workout-Datei für die Apple Watch.
     *
     * Antippen auf dem iPhone öffnet die Fitness-App mit „Hinzufügen" — danach
     * steht das Training mit Abschnitten und Pace-Alarm in der Training-App.
     */
    public function appleWorkout(TrainingSession $session, \App\Services\Watch\AppleWorkoutWriter $writer)
    {
        abort_if($session->user_id !== Auth::id(), 403);

        abort_unless($writer::supports($session), 404);

        $bytes = $writer->write($session->titleWithDayPart(), $writer->stepsFor($session));
        $name  = \Illuminate\Support\Str::slug('zone3-' . $session->planned_date->format('Y-m-d') . '-' . str_replace('×', 'x', $session->titleWithDayPart())) . '.workout';

        return response($bytes, 200, [
            'Content-Type'        => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
        ]);
    }

    /**
     * Die Abschnitte einer Einheit für die Details — ohne Modellaufruf.
     *
     * Bis 29.10.2026 erfand hier ein KI-Aufruf die Struktur beim ersten
     * Öffnen, und sie passte oft nicht zu Dauer und Distanz in der Liste.
     * Neue Einheiten bringen ihren Ablauf aus dem Katalog mit; einer älteren
     * ohne Schritte baut ihn der Katalog jetzt hier nach.
     */
    public function sessionSteps(TrainingSession $session, \App\Services\Run\SessionStructure $structure, SessionContentService $sessions)
    {
        abort_if($session->user_id !== Auth::id(), 403);
        // Strength/core/mobility sessions carry their own "exercises" list.
        abort_if(in_array($session->type, ['rest', 'race_prep', 'strength', 'core', 'mobility']), 422);
        // Completed sessions show real Strava splits — no planned structure.
        abort_if($session->status === 'completed', 422);

        // Den festen Termin gestaltet der Laufclub, jede Woche anders. Ein
        // Ablauf, der früher beim Öffnen gebaut wurde, fällt dabei weg.
        // Hat der Athlet den Termin selbst gefüllt (eigenes Workout, Coach
        // mit ausdrücklichem Baustein), ist die Einheit gepinnt, und ihr
        // Ablauf bleibt: bis 08.12.2026 löschte das Öffnen der Details hier
        // Jans eigenes Workout für den Laufclub (Name blieb, Inhalt weg).
        if ($session->isFixedAppointment() && $session->carriesOwnWorkout()) {
            return $this->stepsResponse($session);
        }

        if ($session->isFixedAppointment()) {
            if ($session->steps) {
                $session->steps           = null;
                $session->workout_variant = null;
                $session->save();
            }

            return response()->json([
                'steps' => null,
                'note'  => 'Den Ablauf gibt dein Termin vor.',
                'description'  => $session->description,
                'distance_km'  => $session->distance_km,
                'duration_min' => $session->duration_min,
            ]);
        }

        if (! $session->steps) {
            if ($session->type === 'yard_simulation') {
                $session->steps = $sessions->buildYardSimulationSteps($session);
            } elseif (! $structure->apply($session)) {
                return response()->json(['error' => 'Für diese Einheit gibt es keinen Ablauf.'], 422);
            }
        }

        // Aeltere Einheiten tragen noch die Zahl aus dem Wochenbudget —
        // beim ersten Oeffnen wird sie an die Struktur angeglichen.
        $this->syncDistanceWithSteps($session, (array) $session->steps);

        return $this->stepsResponse($session);
    }

    /**
     * „Warum heute?“ (Schritt 6, nur mit Vorschau): warum die Einheit an
     * ihrem Tag so aussieht. Liest nur Gespeichertes, kein Modell.
     */
    public function why(TrainingSession $session, \App\Services\Plan\SessionReasons $reasons)
    {
        abort_if($session->user_id !== Auth::id(), 403);
        abort_unless(Auth::user()->seesPreview(), 404);

        return response()->json(['why' => $reasons->for($session)]);
    }

    /**
     * Die Verpflegung zur Einheit ({@see \App\Services\Nutrition\Fueling}):
     * feste Regeln, kein Modell; nur die Wettervorhersage wird gefragt
     * (gemerkt). `fueling` ist null, wenn nichts zu sagen ist.
     */
    public function fueling(TrainingSession $session, \App\Services\Nutrition\Fueling $fueling)
    {
        abort_if($session->user_id !== Auth::id(), 403);

        return response()->json([
            'fueling' => $fueling->forSession($session, Auth::user()),
        ]);
    }

    /**
     * Die Distanz der Einheit kommt aus ihren Abschnitten, sobald es welche gibt.
     *
     * Gemeldet: in der Liste „Tempolauf 10,7 km", in den Details 12 km. Die
     * 10,7 sind das Wochenbudget — Minuten mal eine Durchschnittspace, die
     * fuer einen lockeren Lauf stimmt, fuer 25 Minuten an der Schwelle aber
     * nicht. Die Details rechneten im Browser aus den Abschnitten nach und
     * speicherten nichts. Jetzt rechnet der Server einmal, speichert, und
     * Liste, Details, Uhr und Wochensumme lesen dieselbe Zahl.
     */
    private function syncDistanceWithSteps(TrainingSession $session, array $steps): void
    {
        $km = SessionContentService::stepsTotalKm($steps);

        if ($km !== null && abs($km - (float) $session->distance_km) >= 0.1) {
            $session->distance_km = $km;
        }

        if ($session->isDirty()) {
            $session->save();
        }
    }

    private function stepsResponse(TrainingSession $session)
    {
        return response()->json([
            'steps'        => $session->steps,
            'description'  => $session->description,
            'distance_km'  => $session->distance_km,
            'duration_min' => $session->duration_min,
        ]);
    }

    /**
     * Eine Einheit per Knopf in den Garmin-Kalender — ueber die Training API.
     *
     * Bis zum 28.10.2026 gab es daneben den alten Login ueber den Python-
     * Fit-Service (garth, Passwort im Formular). Er ist mit Schritt 6 der
     * Garmin-Integration weggefallen; ohne offizielle Verbindung gibt es
     * keinen Weg auf die Uhr.
     */
    public function sendToGarmin(TrainingSession $session)
    {
        abort_if($session->user_id !== Auth::id(), 403);

        if (! Auth::user()->sendsWorkoutsViaGarminApi()) {
            return response()->json(['error' => 'Garmin ist nicht verbunden. Verbinden kannst du es unter Ich → Geräte & Apps.'], 422);
        }

        return $this->sendViaTrainingApi($session);
    }

    /**
     * Eine Einheit per Knopf in den Garmin-Kalender. Danach pflegt der
     * Abgleich sie mit — aendert der Coach sie, zieht die Uhr nach.
     */
    private function sendViaTrainingApi(TrainingSession $session)
    {
        if (! \App\Services\Garmin\GarminWorkoutBuilder::supports($session)) {
            return response()->json(['error' => 'Auf die Garmin-Uhr gehen Läufe, Krafteinheiten, Beckenschwimmen und im Triathlonplan Rad und Koppel. Andere Radeinheiten gehen zu Zwift.'], 422);
        }

        try {
            app(\App\Services\Garmin\GarminWorkoutSync::class)->push($session);
        } catch (\Illuminate\Http\Client\RequestException $e) {
            return response()->json(['error' => self::garminApiError($e->response->status())], 422);
        } catch (\Throwable $e) {
            Log::warning('Garmin Training API: Senden fehlgeschlagen', ['session_id' => $session->id, 'error' => $e->getMessage()]);

            return response()->json(['error' => 'Garmin hat das Workout nicht angenommen. Bitte später noch einmal versuchen.'], 503);
        }

        return response()->json(['success' => true]);
    }

    /** Was ein Fehler der Training API fuer den Athleten heisst (Spezifikation 3.7). */
    public static function garminApiError(int $status): string
    {
        return match ($status) {
            401     => 'Garmin kennt die Verbindung nicht mehr. Bitte im Profil neu verbinden.',
            403, 412 => 'Zone3 darf keine Workouts an Garmin senden. Bitte in Garmin Connect die Freigabe „Workouts“ einschalten.',
            429     => 'Garmin nimmt heute keine weiteren Workouts an. Bitte morgen noch einmal versuchen.',
            default => 'Garmin hat das Workout nicht angenommen (HTTP ' . $status . ').',
        };
    }

    /**
     * Replace a planned session's content with a workout from the user's library.
     *
     * Denselben Weg gibt es vom Dashboard aus („Einheit tauschen"), und beide
     * muessen dasselbe tun. Hier stand frueher `steps => null`: die Struktur
     * des Workouts wurde verworfen und beim naechsten Aufruf vom Modell neu
     * erfunden — aus „5× 500 m" wurde, was das Modell fuer richtig hielt.
     * `WorkoutPaceResolver` uebersetzt die Bloecke stattdessen direkt, mit den
     * Paces dieses Athleten und mit den Strecken, die drinstehen.
     */
    public function applyWorkout(Request $request, TrainingSession $session, WorkoutPaceResolver $resolver)
    {
        abort_if($session->user_id !== Auth::id(), 403);
        abort_if($session->status !== 'planned', 422);
        // Ein Rennen tauscht man nicht gegen ein Workout (Jan, 31.12.2026).
        abort_if($session->type === 'race_prep', 422);

        $request->validate([
            'workout_id' => 'required|integer|exists:workouts,id',
        ]);

        $workout = \App\Models\Workout::findOrFail($request->workout_id);
        abort_if($workout->user_id !== Auth::id(), 403);

        // Dieselbe Stelle wie Einplanen und „Einheit tauschen“.
        app(\App\Services\Workouts\WorkoutSessions::class)
            ->schedule(Auth::user(), $workout, $session->planned_date->toDateString(), $session);

        return response()->json(['session' => $this->formatSession($session->fresh())]);
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    private function formatSession(TrainingSession $s): array
    {
        return [
            'id'           => $s->id,
            'planned_date' => $s->planned_date->format('Y-m-d'),
            'type'         => $s->type,
            // Die Sportart, damit die Oberflaeche "Schwimmen" zeigen kann
            // und nicht nur "Alternativtraining". Nur wo eine Sportart
            // gesetzt ist: ohne sagt sportLabel() "Lauf", und eine
            // Krafteinheit stand in den Details als "Lauf".
            'sport_label'  => $s->sport_type && ! $s->isRun() ? $s->sportLabel() : null,
            'title'        => $s->title,
            'day_part'     => $s->dayPartLabel(),
            'description'  => $s->description,
            'distance_km'  => $s->distance_km,
            'duration_min' => $s->duration_min,
            'pace_target'  => $s->pace_target,
            'zone'         => $s->zone,
            'intensity'    => $s->intensity,
            'status'       => $s->status,
            'skip_reason'  => $s->skip_reason,
            'sort_order'   => $s->sort_order,
            'activity_id'      => $s->activity_id,
            'rating'           => $s->rating,
            'effort_perceived' => $s->effort_perceived,
            'feeling_notes'    => $s->feeling_notes,
            'coach_review'     => $s->coach_review,
            'review_question'  => $s->review_question,
            'review_options'   => $s->review_options,
            'review_feedback'  => $s->review_feedback,
            'exercises'        => app(StrengthCatalog::class)->presentFor($s),
            'strength_log'     => $s->strength_log,
            'can_train'        => StrengthCatalog::canSwap($s),
        ];
    }
}
