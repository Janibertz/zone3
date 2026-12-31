<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\TrainingSession;
use App\Services\ActivityDeletionService;
use App\Services\ActivityImportService;
use App\Services\Fit\FitArchive;
use App\Services\Fit\FitUploadService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class ActivityController extends Controller
{
    /**
     * Eine Fahrt aus Zone3 Ride als FIT-Datei. Garmin nimmt von Partnern
     * keine Aktivitäten an, also lädt der Athlet die Datei und importiert
     * sie dort selbst ({@see \App\Services\Ride\RideFitFile}).
     */
    public function rideFit(Activity $activity)
    {
        abort_if($activity->user_id !== Auth::id(), 403);

        $bytes = \App\Services\Ride\RideFitFile::for($activity);
        abort_if($bytes === null, 404);

        return response($bytes, 200, [
            'Content-Type'        => 'application/vnd.ant.fit',
            'Content-Disposition' => 'attachment; filename="'.\App\Services\Ride\RideFitFile::filename($activity).'"',
            'Cache-Control'       => 'private, no-store',
        ]);
    }

    /**
     * Eine Aktivität löschen.
     *
     * Bis hierher ging das nirgends — auch nicht im Admin-Bereich. Wer eine
     * Einheit versehentlich aufgezeichnet oder zum Ausprobieren angelegt
     * hatte, wurde sie nicht mehr los, und sie zaehlte weiter in
     * Wochenumfang, Belastung und Schwellenpace.
     *
     * Das Aufraeumen macht {@see ActivityDeletionService} — es haengt mehr
     * daran als die Zeile selbst.
     */
    public function destroy(Activity $activity, ActivityDeletionService $deletion)
    {
        abort_if($activity->user_id !== Auth::id(), 403);

        $result = $deletion->delete($activity);

        return response()->json([
            'success'  => true,
            'restored' => $result['sessions_restored'],
            'deleted'  => $result['sessions_deleted'],
        ]);
    }

    /**
     * Eine FIT-Datei hochladen (Jan, 08.11.2026): für Fahrten, die keine
     * Quelle liefert — vor allem Zwift ohne Strava. Danach geht es direkt in
     * die Aktivität; war sie schon da, in die vorhandene.
     */
    public function upload(Request $request, FitUploadService $uploads)
    {
        $request->validate([
            'file' => ['required', 'file', 'max:20480', 'extensions:fit'],
        ], [
            'file.extensions' => 'Bitte eine .fit-Datei wählen.',
            'file.max'        => 'Die Datei ist größer als 20 MB.',
        ]);

        $result = $uploads->import($request->user(), (string) file_get_contents($request->file('file')->getRealPath()));

        return match ($result['result']) {
            FitUploadService::RESULT_IMPORTED,
            FitUploadService::RESULT_KNOWN      => redirect()->route('activities.show', $result['activity']),
            FitUploadService::RESULT_TOMBSTONED => back()->withErrors(['file' => 'Diese Aktivität hast du gelöscht. Sie bleibt draußen.']),
            default                             => back()->withErrors(['file' => 'Die Datei ließ sich nicht lesen. Ist es eine FIT-Datei einer Aktivität?']),
        };
    }

    /**
     * Der Verlauf vor Zone3, im Onboarding (13.11.2026): eine FIT-Datei oder
     * eine ZIP mit FIT-Dateien je Aufruf. Die Seite schickt mehrere Dateien
     * nacheinander, damit kein einzelner Request den Webprozess lange hält,
     * und zeigt den Fortschritt. Nur speichern — siehe FitUploadService.
     */
    public function uploadHistory(Request $request, FitUploadService $uploads)
    {
        $request->validate([
            'file' => ['required', 'file', 'max:51200', 'extensions:fit,zip'],
        ], [
            'file.extensions' => 'Bitte eine .fit- oder .zip-Datei wählen.',
            'file.max'        => 'Die Datei ist größer als 50 MB.',
        ]);

        $file    = $request->file('file');
        $archive = FitArchive::extract($file->getRealPath(), (string) $file->getClientOriginalName());

        $counts = ['imported' => 0, 'known' => 0, 'skipped' => 0, 'unreadable' => 0];

        if ($archive === null) {
            $counts['unreadable'] = 1;

            return response()->json($counts);
        }

        $counts['skipped'] = $archive['skipped'];

        foreach ($archive['files'] as $bytes) {
            $result = $uploads->import($request->user(), $bytes, history: true)['result'];

            match ($result) {
                FitUploadService::RESULT_IMPORTED   => $counts['imported']++,
                FitUploadService::RESULT_KNOWN      => $counts['known']++,
                FitUploadService::RESULT_TOMBSTONED => $counts['skipped']++,
                default                             => $counts['unreadable']++,
            };
        }

        if ($archive['files'] === []) {
            $counts['unreadable'] = max(1, $counts['unreadable']);
        }

        return response()->json($counts);
    }

    /**
     * Nach dem letzten Verlauf-Upload: die Schwelle aus den neuen Läufen
     * rechnen lassen — einmal, nicht nach jeder Datei mit halbem Stand.
     */
    public function uploadHistoryDone(Request $request, ActivityImportService $activities)
    {
        $user = $request->user();

        if ($user->activities()->paceRuns()->exists()) {
            $activities->dispatchCalculationIfDue($user->id, 1);
        }

        return response()->json(['ok' => true]);
    }

    public function show(Activity $activity)
    {
        abort_if($activity->user_id !== Auth::id(), 403);

        $paceZones = Auth::user()->runnerProfile?->pace_zones;

        // Find training session linked to this activity (for rating)
        $linkedSession = TrainingSession::where('activity_id', $activity->id)
            ->where('user_id', Auth::id())
            ->first();

        $stream    = $activity->stream;
        $chart     = app(\App\Services\Run\ActivityChart::class);
        // Triathlon: eine Koppel hat Rad und Lauf in zwei Aktivitäten, Soll/Ist steht im Koppel-Block.
        $brick     = \App\Services\Triathlon\BrickSummary::forActivity($activity);
        $execution = $this->executionFor($activity, $linkedSession, $paceZones, $stream, $brick);

        return Inertia::render('Activities/Show', [
            'activity' => [
                'id'                   => $activity->id,
                // Als Text: Strava vergibt ab Juni 2027 64-Bit-IDs, und eine
                // JS-Zahl ist nur bis 2^53 genau — der Link zeigte sonst auf
                // eine fremde Aktivität.
                'strava_id'            => $activity->strava_id !== null ? (string) $activity->strava_id : null,
                'garmin_activity_id'   => $activity->garmin_activity_id,
                'coros_label_id'       => $activity->coros_label_id ? (string) $activity->coros_label_id : null,
                'from_polar'           => $activity->polar_start !== null,
                'from_whoop'           => $activity->whoop_start !== null,
                'from_suunto'          => $activity->suunto_start !== null,
                'intervals_activity_id' => $activity->intervals_activity_id,
                'from_ride'            => $activity->ride_start !== null,
                'from_rouvy'           => $activity->rouvy_start !== null,
                // Fahrt aus Zone3 Ride: als FIT-Datei für andere Trainings-Apps.
                'ride_fit_url'         => \App\Services\Ride\RideFitFile::available($activity) ? route('activities.ride-fit', $activity->id) : null,
                'device_name'          => $activity->device_name,
                'name'                 => $activity->display_name,
                'description'          => $activity->description,
                'type'                 => $activity->type,
                'distance'             => $activity->distance,
                'moving_time'          => $activity->moving_time,
                'elapsed_time'         => $activity->elapsed_time,
                'total_elevation_gain' => $activity->total_elevation_gain,
                'average_speed'        => $activity->average_speed,
                'average_watts'        => $activity->average_watts,
                'weighted_average_watts' => $activity->weighted_average_watts,
                'max_speed'            => $activity->max_speed,
                'average_heartrate'    => $activity->average_heartrate,
                'max_heartrate'        => $activity->max_heartrate,
                'start_date'           => $activity->start_date->format('Y-m-d H:i:s'),
                'location_city'        => $activity->location_city,
                'location_state'       => $activity->location_state,
                'location_country'     => $activity->location_country,
                'polyline'             => $activity->polyline['polyline'] ?? null,
                'laps'                 => $activity->laps ?? null,
                // Fürs Teilen-Bild „Mit Details“ (Vorschau): Temperatur und Wetter.
                'weather'              => self::weatherLine($activity),
            ],
            'paceZones'     => $paceZones,
            'strength'      => ($strength = app(\App\Services\Strength\StrengthSets::class)->present($activity->strength_sets, $linkedSession))
                ? ['edited' => $activity->strength_sets_edited_at !== null] + $strength
                : null,
            'muscleLabels'  => $activity->strength_sets ? \App\Services\Strength\Muscles::LABELS : null,
            // Für „Sätze bearbeiten“: dieselbe Auswahl wie im Workout-Builder.
            'strengthEquipment' => $activity->strength_sets ? (Auth::user()->runnerProfile?->strength_equipment ?? []) : null,
            'exerciseGroups'    => $activity->strength_sets ? \App\Models\StrengthExercise::GROUPS : null,
            'ftpHint'       => app(\App\Services\Bike\FtpCheck::class)
                ->forActivity($activity, Auth::user()->runnerProfile?->ftp),
            // Soll und Ist je Block mit Umsetzungswert (Mockup 25.11.2026),
            // aus den Runden der Uhr, ohne Modellaufruf.
            'execution'     => $execution,
            // „Koppel erkannt“ (T1-Mockup, Bildschirm 6): Rad + Lauf als ein Strang.
            'brick'         => $brick,
            // Verlaufskurve (Etappe 4): Messpunkte der Uhr, Zielband aus
            // `execution.windows`, gestrichelt die letzte gleiche Einheit.
            'chart'         => $chart->series($stream, $activity->isRun()),
            'powerWindows'  => $activity->ride_start !== null ? $chart->powerWindows($activity) : [],
            'comparison'    => $linkedSession && ! $linkedSession->was_unplanned && ! $brick && $stream ? $chart->comparison($linkedSession, $activity) : null,
            // Von Hand verbinden (28.11.2026): offene Einheiten rund um den Tag,
            // solange die Aktivität keiner geplanten Einheit gehört.
            'linkable'      => ! $brick && (! $linkedSession || $linkedSession->was_unplanned)
                ? $this->linkableSessions($activity)
                : [],
            'linkedSession' => $linkedSession ? [
                'id'               => $linkedSession->id,
                'title'            => $linkedSession->title,
                'type'             => $linkedSession->type,
                'sport_type'       => $linkedSession->sport_type,
                'rating'           => $linkedSession->rating,
                'effort_perceived' => $linkedSession->effort_perceived,
                'feeling_notes'    => $linkedSession->feeling_notes,
                'coach_review'     => $linkedSession->coach_review,
                'reviewed_at'      => $linkedSession->reviewed_at?->toIso8601String(),
                // Entscheidet, was die Loesch-Rueckfrage ueber den Plan sagt.
                'was_unplanned'    => (bool) $linkedSession->was_unplanned,
            ] : null,
        ]);
    }

    /**
     * Was das Teilen-Bild „Mit Details“ braucht, wenn es aus den Details einer
     * erledigten Einheit kommt (dort gibt es die Seite der Aktivität nicht).
     * Dieselben Felder und dieselben Rechnungen wie {@see show()}, nur lesend,
     * kein Modell. JSON statt Inertia, damit der Service Worker die Antwort
     * nicht als gespeicherte Seite der Aktivität ablegt.
     */
    public function shareDetail(Activity $activity)
    {
        abort_if($activity->user_id !== Auth::id(), 403);

        $paceZones     = Auth::user()->runnerProfile?->pace_zones;
        $linkedSession = TrainingSession::where('activity_id', $activity->id)
            ->where('user_id', Auth::id())
            ->first();
        $stream = $activity->stream;
        $brick  = \App\Services\Triathlon\BrickSummary::forActivity($activity);

        return response()->json([
            'activity' => [
                'id'                   => $activity->id,
                'name'                 => $activity->display_name,
                'type'                 => $activity->type,
                'distance'             => $activity->distance,
                'moving_time'          => $activity->moving_time,
                'elapsed_time'         => $activity->elapsed_time,
                'total_elevation_gain' => $activity->total_elevation_gain,
                'average_speed'        => $activity->average_speed,
                'average_watts'        => $activity->average_watts,
                'average_heartrate'    => $activity->average_heartrate,
                'start_date'           => $activity->start_date->format('Y-m-d H:i:s'),
                'location_city'        => $activity->location_city,
                'polyline'             => $activity->polyline['polyline'] ?? null,
                'laps'                 => $activity->laps ?? null,
                'weather'              => self::weatherLine($activity),
            ],
            'paceZones'     => $paceZones,
            'execution'     => $this->executionFor($activity, $linkedSession, $paceZones, $stream, $brick),
            'chart'         => app(\App\Services\Run\ActivityChart::class)->series($stream, $activity->isRun()),
            'linkedSession' => $linkedSession ? [
                'id'            => $linkedSession->id,
                'title'         => $linkedSession->title,
                'type'          => $linkedSession->type,
                'sport_type'    => $linkedSession->sport_type,
                'was_unplanned' => (bool) $linkedSession->was_unplanned,
            ] : null,
        ]);
    }

    /** Soll und Ist je Block, nur für eine geplante, verknüpfte Einheit (keine Koppel). */
    private function executionFor(Activity $activity, ?TrainingSession $linkedSession, $paceZones, $stream, $brick): ?array
    {
        return $linkedSession && ! $linkedSession->was_unplanned && ! $brick
            // In Zone3 Ride gefahren: Soll und Ist in Watt aus den Runden der Fahrt.
            ? (app(\App\Services\Ride\RideExecution::class)->compare($activity)
                ?? app(\App\Services\Run\WorkoutExecution::class)->compare($linkedSession->steps, $activity, $paceZones, $stream?->data))
            : null;
    }

    /** „8° · bewölkt“, nur mit Temperatur; Laufband und Rolle haben keins. */
    private static function weatherLine(Activity $activity): ?array
    {
        $w = $activity->weather;
        if (! is_array($w) || ! isset($w['temp_c']) || ! is_numeric($w['temp_c'])) {
            return null;
        }

        return [
            'temp_c'      => (int) round((float) $w['temp_c']),
            'description' => isset($w['description']) && is_string($w['description']) ? $w['description'] : null,
        ];
    }

    /**
     * Eine Aktivität von Hand mit einer geplanten Einheit verbinden — der
     * Rückfall, falls der Import danebenliegt (Jan, 28.11.2026).
     */
    public function link(Request $request, Activity $activity, ActivityImportService $activities)
    {
        abort_if($activity->user_id !== Auth::id(), 403);

        $data = $request->validate(['session_id' => ['required', 'integer']]);

        $session = collect($this->linkableSessions($activity))->firstWhere('id', $data['session_id']);
        abort_if($session === null, 422, 'Diese Einheit lässt sich nicht verbinden.');

        $activities->linkToSession($activity, TrainingSession::findOrFail($data['session_id']));

        return back()->with('success', 'Mit der Einheit verbunden.');
    }

    /**
     * Kraftsätze von Hand korrigieren (Jan, 09.12.2026): Garmin schreibt
     * Änderungen aus Garmin Connect nicht in die FIT-Datei, und die Uhr rät
     * bei Übungen ohne Garmin-Gegenstück. Die Seite schickt die ganze Liste;
     * jeder Eintrag zeigt mit `index` auf einen gespeicherten Satz, was
     * fehlt, ist gelöscht. Danach überschreibt kein Import die Sätze mehr.
     */
    public function updateStrengthSets(Request $request, Activity $activity, \App\Services\Strength\StrengthWorkoutResolver $resolver)
    {
        abort_if($activity->user_id !== Auth::id(), 403);

        $stored = array_values((array) ($activity->strength_sets ?? []));
        abort_if($stored === [], 404);

        $data = $request->validate([
            'sets'              => ['required', 'array', 'min:1', 'max:' . count($stored)],
            'sets.*.index'      => ['required', 'integer', 'min:0', 'max:' . (count($stored) - 1), 'distinct'],
            'sets.*.exercise'   => ['nullable', 'string', 'max:80'],
            'sets.*.reps'       => ['nullable', 'integer', 'min:0', 'max:999'],
            'sets.*.duration_s' => ['nullable', 'integer', 'min:0', 'max:36000'],
            'sets.*.weight_kg'  => ['nullable', 'numeric', 'min:0', 'max:500'],
        ]);

        $pickable = $resolver->pickable()->pluck('key')->flip();
        $sets     = [];

        foreach ($data['sets'] as $row) {
            $set = $stored[$row['index']];

            $exercise = $row['exercise'] ?? null;
            if ($exercise !== null && $exercise !== '' && ! $pickable->has($exercise)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['sets' => 'Diese Übung gibt es nicht.']);
            }
            if ($exercise) {
                $set['exercise'] = $exercise;
            }

            $set['reps']       = isset($row['reps']) ? ((int) $row['reps'] ?: null) : null;
            $set['duration_s'] = isset($row['duration_s']) ? ((int) $row['duration_s'] ?: null) : null;
            $set['weight_kg']  = isset($row['weight_kg']) && (float) $row['weight_kg'] > 0 ? round((float) $row['weight_kg'], 1) : null;

            $sets[] = \App\Services\Strength\StrengthSets::row($set['source'] ?? $activity->source, $set);
        }

        $activity->update(['strength_sets' => $sets, 'strength_sets_edited_at' => now()]);

        return back()->with('success', 'Sätze gespeichert.');
    }

    /**
     * Offene Einheiten drei Tage vor bis drei Tage nach der Aktivität, ohne
     * Ruhetage — aus dem aktiven Plan oder ohne Plan (dieselbe Regel wie der
     * Import, {@see ActivityImportService::openSessionsOn()}).
     */
    private function linkableSessions(Activity $activity): array
    {
        $day = $activity->start_date->copy()->startOfDay();

        return TrainingSession::currentFor($activity->user_id)
            ->whereIn('status', TrainingSession::OPEN)
            ->where('type', '!=', 'rest')
            ->whereDate('planned_date', '>=', $day->copy()->subDays(3)->toDateString())
            ->whereDate('planned_date', '<=', $day->copy()->addDays(3)->toDateString())
            ->orderBy('planned_date')
            ->orderBy('sort_order')
            ->get()
            ->map(fn (TrainingSession $s) => [
                'id'           => $s->id,
                'date'         => $s->planned_date->toDateString(),
                'title'        => $s->title,
                'day_part'     => $s->dayPartLabel(),
                'type'         => $s->type,
                'sport_type'   => $s->sport_type,
                'distance_km'  => $s->distance_km !== null ? (float) $s->distance_km : null,
                'duration_min' => $s->duration_min,
                'same_day'     => $s->planned_date->isSameDay($day),
            ])
            ->values()
            ->all();
    }

    /**
     * Die Liste, nach Wochen gruppiert (Redesign 28.10.2026).
     *
     * Gefiltert wird nach Sportart-Gruppe wie in der Statistik — der alte
     * Filter `type=Run` traf weder Trail- noch Laufbandläufe. Die Seiten
     * werden angehängt („Ältere laden"), nicht umgeblättert; deshalb kommen
     * die Wochensummen vom Server: eine Woche, die über zwei Seiten läuft,
     * hätte im Browser sonst eine halbe Summe.
     *
     * Reiter: Training (Vorgabe) · Laufen · Rad · Schwimmen · Alle.
     * **Training** (04.12.2026, Design-Prüfung, Jan: „Go“) zeigt alles, sammelt
     * aber je Woche, was Alltag ist ({@see Activity::isEveryday()}: Gehen,
     * kurze Wanderung, Radfahrt unter 5 km), in einer Zeile am Ende der
     * Woche. Jede Zeile trägt dafür `everyday`; die Summe der Zeile kommt
     * aus {@see weekTotals()}, damit sie auch stimmt, wenn noch nicht alle
     * Zeilen der Woche geladen sind. Unter „Alle“, unter einer Sportart und
     * bei einer Suche steht jede Aktivität einzeln — wer „Gehen“ sucht, will
     * die Spaziergänge sehen.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $sport = $request->string('sport')->toString() ?: 'training';
        if (! in_array($sport, ['training', 'all'], true) && ! isset(StatisticsController::SPORT_TYPES[$sport])) {
            $sport = 'training';
        }
        $search = trim($request->string('search')->toString());

        $filtered = function () use ($user, $sport, $search) {
            $query = Activity::where('user_id', $user->id);
            if (isset(StatisticsController::SPORT_TYPES[$sport])) {
                $query->whereIn('type', StatisticsController::SPORT_TYPES[$sport]);
            }
            if ($search !== '') {
                $query->where('name', 'like', '%' . $search . '%');
            }

            return $query;
        };

        $collect = $sport === 'training' && $search === '';

        $page = $filtered()->orderByDesc('start_date')->paginate(30, Activity::SUMMARY_COLUMNS)->withQueryString();

        return Inertia::render('Activities', [
            'activities' => Inertia::merge(fn () => collect($page->items())
                ->map(fn (Activity $a) => [...$a->toArray(), 'everyday' => $collect && $a->isEveryday()])
                ->all()),
            'weekTotals' => Inertia::deepMerge(fn () => $this->weekTotals($filtered(), collect($page->items()), $collect)),
            'pagination' => [
                'current_page' => $page->currentPage(),
                'last_page'    => $page->lastPage(),
                'total'        => $page->total(),
            ],
            'filters' => ['sport' => $sport, 'search' => $search],
        ]);
    }

    /**
     * Die Summen je Woche (Montag als Schlüssel) für die Wochen, die auf
     * dieser Seite vorkommen — über alle Aktivitäten der Woche, nicht nur die
     * geladenen.
     *
     * `sports` trennt nach Sportart-Gruppe, statt Kilometer zu mischen
     * („Laufen 11,6 km · Schwimmen 3.000 m“; vorher standen Lauf-, Rad- und
     * Gehkilometer in einer Zahl). Mit `$collect` zählt der Alltag dort
     * nicht mit und steht unter `everyday` — das ist die Zeile „Gehen und
     * kurze Fahrten“. `count` und `km` bleiben die Summe über alles, für die
     * Reiter mit einer Sportart.
     *
     * Die Gruppen sind Schlüssel, keine Liste: die Wochen werden beim
     * Nachladen tief zusammengeführt, eine Liste würde dabei verdoppelt.
     *
     * @return array<string, array{count: int, km: float, sports: object, everyday: ?array{count: int, m: int, walks: int, rides: int}}>
     */
    private function weekTotals($query, $items, bool $collect): array
    {
        if ($items->isEmpty()) {
            return [];
        }

        $from = $items->min('start_date')->copy()->startOfWeek();
        $to   = $items->max('start_date')->copy()->endOfWeek();

        return $query->whereBetween('start_date', [$from, $to])
            ->get(['start_date', 'type', 'distance', 'moving_time', 'elapsed_time'])
            ->groupBy(fn ($a) => $a->start_date->copy()->startOfWeek()->format('Y-m-d'))
            ->map(function ($week) use ($collect) {
                $everyday = $collect ? $week->filter(fn (Activity $a) => $a->isEveryday()) : collect();
                $training = $collect ? $week->reject(fn (Activity $a) => $a->isEveryday()) : $week;
                $rides    = $everyday->filter(fn (Activity $a) => StatisticsController::groupOf($a->type) === 'ride')->count();

                return [
                    'count'  => $week->count(),
                    'km'     => round($week->sum('distance') / 1000, 1),
                    'sports' => (object) $training
                        ->groupBy(fn (Activity $a) => StatisticsController::groupOf($a->type))
                        ->map(fn ($group) => ['count' => $group->count(), 'm' => (int) round($group->sum('distance'))])
                        ->all(),
                    'everyday' => $everyday->isEmpty() ? null : [
                        'count' => $everyday->count(),
                        'm'     => (int) round($everyday->sum('distance')),
                        'walks' => $everyday->count() - $rides,
                        'rides' => $rides,
                    ],
                ];
            })
            ->all();
    }
}
