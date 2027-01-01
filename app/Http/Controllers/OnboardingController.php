<?php

namespace App\Http\Controllers;

use App\Jobs\RegeneratePlanJob;
use App\Models\Coach;
use App\Models\Event;
use App\Services\Triathlon\TriathlonGoal;
use App\Models\RunnerProfile;
use App\Services\Coach\CoachVoice;
use App\Services\OnboardingTexts;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

/**
 * Das Onboarding in vier Schritten (Design-Prüfung, Jan 05.12.2026): Ziel,
 * Zeit, Uhr, Coach — danach baut „Dein Plan steht“ den ersten Plan
 * ({@see FirstPlanController}). Vorher waren es elf Schritte und danach noch
 * ein Interview; Kraft, Rad, Trainingsmodell und Benachrichtigungen stehen
 * jetzt im Profil und in der Einsteiger-Checkliste. Ihre Endpunkte bleiben
 * hier, weil das Profil sie benutzt.
 */
class OnboardingController extends Controller
{
    /**
     * Der Uhr-Schritt verbindet Strava, Garmin und Co. Alle schicken den
     * Athleten zu sich und wieder zurueck — das Onboarding muss danach beim
     * Verbinden weitermachen, nicht bei „Willkommen".
     */
    public const RESUME_KEY = 'onboarding.resume_step';

    /** Das Rennen, das dieser Onboarding-Durchgang angelegt hat. */
    public const GOAL_EVENT_KEY = 'onboarding.goal_event_id';

    /**
     * Das Ziel dieses Durchgangs gab es schon vorher (Einrichtung wiederholt).
     * Ein übernommenes Ziel wird geändert, aber nie in eine andere Art
     * verwandelt: aus einem eingetragenen Rennen wird kein „Fit bleiben“.
     */
    public const GOAL_ADOPTED_KEY = 'onboarding.goal_adopted';

    /** Was ein fester Wochentermin sein kann. */
    private const FIXED_TYPES = ['interval', 'tempo_run', 'easy_run', 'long_run'];

    public function show()
    {
        $user = Auth::user();

        if ($user->onboarding_completed_at) {
            return redirect()->route('dashboard');
        }

        // Im Coach-Schritt stellt sich jeder Coach mit seinem eigenen Satz vor
        // (`CoachVoice`). Hat ein Admin den Text des Schritts geändert, gilt
        // der für alle vier — sonst stünde dort ein Feld ohne Wirkung.
        $ownIntro = ! OnboardingTexts::isCustom('coach');
        $coaches  = Coach::all(['id', 'name', 'slug', 'specialty', 'tagline', 'description', 'avatar_color', 'avatar_initials'])
            ->map(fn (Coach $coach) => [
                ...$coach->toArray(),
                'intro' => $ownIntro && CoachVoice::has($coach, 'intro') ? CoachVoice::line($coach, 'intro', '') : null,
            ]);

        return Inertia::render('Onboarding', [
            'coaches'     => $coaches,
            'coachNote'   => CoachVoice::NOTE,
            'resumeStep'  => session(self::RESUME_KEY),
            'connections' => fn () => $this->connections($user->fresh()),
            'coachTexts'  => OnboardingTexts::all(),
            'prefill'     => $this->prefill($user, $this->goalIdOfThisRun(request(), $user)),
        ]);
    }

    /**
     * Das Ziel dieses Durchgangs.
     *
     * Die Session merkt es sich — sie kann aber unterwegs verloren gehen
     * (App geschlossen und später neu angemeldet, Rückweg von der Uhr in
     * einem anderen Browser). Ein Konto, das noch nie einen Plan hatte, hat
     * genau das Ziel, das es im Onboarding eingetragen hat: ohne diesen
     * Rückgriff zeigte der Ziel-Schritt ein leeres Formular, und „Weiter“
     * legte dasselbe Rennen ein zweites Mal an.
     */
    private function goalIdOfThisRun(Request $request, $user): ?int
    {
        $id = $request->session()->get(self::GOAL_EVENT_KEY);
        if ($id && $user->events()->whereKey($id)->exists()) {
            return (int) $id;
        }

        // Nur mitten in der ersten Einrichtung: nach dem Abschluss ist ein
        // neues Ziel ein neues Rennen.
        if ($user->onboarding_completed_at || ! \App\Services\Plan\FirstPlan::pending($user)) {
            return null;
        }

        $id = $user->events()->whereDate('event_date', '>', now()->toDateString())->latest('id')->value('id');
        if ($id) {
            $request->session()->put(self::GOAL_EVENT_KEY, $id);
        }

        return $id ? (int) $id : null;
    }

    /**
     * Was in diesem Durchgang schon gesichert ist.
     *
     * Der Rückweg von Garmin oder Strava lädt die Seite neu, und wer danach
     * einen Schritt zurückgeht, soll seine Antworten sehen und nicht die
     * Vorgaben — „Weiter“ sichert, was im Formular steht.
     *
     * @return array<string, mixed>
     */
    private function prefill($user, $goalEventId): array
    {
        $profile = $user->runnerProfile;
        $event   = $goalEventId ? $user->events()->find($goalEventId) : null;

        $volume = $profile?->starting_weekly_km === null
            ? null
            : (array_search((int) $profile->starting_weekly_km, RunnerProfile::STARTING_VOLUMES, true) ?: null);

        return [
            'goal' => $event ? [
                'open'                => $event->isOpen(),
                'open_focus'          => $event->open_focus,
                'race_distance'       => $event->race_distance,
                'distance_km'         => $event->distance_km ? (float) $event->distance_km : null,
                'race_date'           => $event->isOpen() ? null : $event->event_date->toDateString(),
                'target_time_hours'   => $event->target_minutes ? (int) $event->target_time_hours : null,
                'target_time_minutes' => $event->target_minutes ? (int) $event->target_time_minutes : null,
                'target_yards'        => $event->target_yards,
                'sport'               => $event->sport ?: Event::SPORT_RUN,
                'swim_m'              => $event->swim_m,
                'bike_km'             => $event->bike_km !== null ? (float) $event->bike_km : null,
                'run_km'              => $event->run_km !== null ? (float) $event->run_km : null,
            ] : null,
            // Triathlon (geschlossene Beta): was der Zeit-Schritt zusätzlich fragt,
            // und ob das laufende Ziel ein Triathlon ist (Einrichtung wiederholt).
            'tri' => [
                'pool_days'         => array_values((array) ($profile?->tri_pool_days ?? [])),
                'bike_outdoor_days' => array_values((array) ($profile?->tri_bike_outdoor_days ?? [])),
                'doubles'           => (bool) ($profile?->tri_doubles ?? false),
                'pool_length'       => (int) ($profile?->tri_pool_length ?: 25),
                'indoor_tool'       => $profile?->tri_indoor_tool ?: 'zwift',
                'active'            => (bool) $user->activeTrainingPlan()->first()?->event?->isTriathlon(),
            ],
            'availability'    => $profile?->weekly_availability ?: null,
            'starting_volume' => $volume,
            // Wer die Einrichtung mit laufendem Plan wiederholt, bekommt am Ende keinen neuen.
            'has_plan'        => $user->activeTrainingPlan()->exists(),
            // Der erste Plan des Kontos entsteht gleich danach, ohne Interview.
            'first_plan'      => \App\Services\Plan\FirstPlan::pending($user),
            // Mit eigenen Läufen zählt die Selbsteinschätzung nicht — dann fragt der
            // Zeit-Schritt nicht danach ({@see \App\Services\WeeklyVolumeService::stated()}).
            'has_runs'        => $user->activities()->runs()->where('distance', '>=', 1000)
                ->where('start_date', '>=', now()->startOfWeek()->subWeeks(12))->exists(),
            // Aus einer Bestzeit geschätzt (oder schon im Profil): die Zeile im Uhr-Schritt.
            'threshold'       => $profile?->threshold_speed
                ? \App\Services\PaceFormat::fromMinutes((float) $profile->threshold_speed)
                : null,
        ];
    }

    /**
     * Wer gerade aus dem Onboarding zu Strava oder Garmin geht, soll beim
     * Verbinden-Schritt wieder ankommen. In der Session der App, nicht im
     * Rueckweg: bei Garmin oeffnet iOS den Rueckweg in Safari, und dort gibt
     * es diese Session nicht — wohl aber, wenn der Athlet in die App
     * zurueckwechselt.
     */
    public static function rememberConnectStep(Request $request, string $step = 'connect'): void
    {
        if ($request->user() && ! $request->user()->onboarding_completed_at) {
            $request->session()->put(self::RESUME_KEY, $step);
        }
    }

    /** Stand der Verbindungen fuer den letzten Schritt. */
    private function connections($user): array
    {
        return [
            'strava'          => $user->stravaAccount ? ['username' => $user->stravaAccount->username] : null,
            'garmin'          => $user->garminConnection?->summary(),
            'garminAvailable' => app(\App\Services\Garmin\GarminClient::class)->configured(),
            'garminStatus'    => session('garmin_status'),
            // COROS ueber MCP: bisher nur der Plan auf die Uhr, keine Laeufe.
            'coros'           => $user->corosConnection?->summary(),
            'corosAvailable'  => app(\App\Services\Coros\CorosClient::class)->enabled(),
            'corosStatus'     => session('coros_status'),
            'polar'           => $user->polarConnection?->summary(),
            'polarAvailable'  => app(\App\Services\Polar\PolarClient::class)->configured(),
            'polarStatus'     => session('polar_status'),
            'whoop'           => $user->whoopConnection?->summary(),
            'whoopAvailable'  => app(\App\Services\Whoop\WhoopClient::class)->configured(),
            'whoopStatus'     => session('whoop_status'),
            'suunto'          => $user->suuntoConnection?->summary(),
            'suuntoAvailable' => app(\App\Services\Suunto\SuuntoClient::class)->availableFor($user),
            'suuntoStatus'    => session('suunto_status'),
            'intervals'          => $user->intervalsConnection?->summary(),
            'intervalsAvailable' => app(\App\Services\Intervals\IntervalsClient::class)->configured(),
            'intervalsStatus'    => session('intervals_status'),
            'rouvy'              => $user->rouvyConnection?->summary(),
            'rouvyAvailable'     => app(\App\Services\Rouvy\RouvyClient::class)->configured(),
            'rouvyStatus'        => session('rouvy_status'),
            // Apple Health nur in der iOS-App; die Seite entscheidet, ob sie es zeigt.
            'appleHealth'     => [
                'consent_at'    => $user->apple_health_consent_at?->toIso8601String(),
                'watch_metrics' => $user->receivesWatchHealthMetrics(),
                'synced_at'     => $user->apple_health_synced_at?->toIso8601String(),
            ],
            // Health Connect aus der Android-App: dieselbe Form.
            'healthConnect'   => [
                'consent_at'    => $user->health_connect_consent_at?->toIso8601String(),
                'watch_metrics' => $user->receivesWatchHealthMetrics(),
                'synced_at'     => $user->health_connect_synced_at?->toIso8601String(),
            ],
            // Schon da (z. B. aus einem früheren Upload) — dann braucht es keinen Verlauf-Schritt.
            'activityCount'   => $user->activities()->count(),
            'source'          => [
                'current' => $user->activitySource(),
                'usable'  => $user->usableActivitySources(),
            ],
        ];
    }

    /**
     * Assign a coach to the user during onboarding.
     */
    public function saveCoach(Request $request)
    {
        $validated = $request->validate([
            'coach_id'   => 'required|integer|exists:coaches,id',
            'ai_consent' => 'accepted',
        ]);

        $user = Auth::user();
        $user->coach_id = $validated['coach_id'];
        $user->ai_coach_consent_at ??= now();
        $user->save();

        return response()->json(['success' => true]);
    }

    /**
     * Estimate runner profile from simple race data via OpenAI.
     * Returns suggested values — user still confirms before saving.
     */
    public function estimateProfile(Request $request)
    {
        // Eine Zahl ohne Doppelpunkt sind Minuten („55“ → 55:00), siehe RaceTime.
        $typed = $request->input('race_time');
        if (is_string($typed) && trim($typed) !== '') {
            // Was keine Zeit ist („55:75“), bekommt den Formatfehler unten, nicht
            // „passt nicht zur Strecke“: der rohe Wert fiel sonst durch das Muster.
            $request->merge(['race_time' => \App\Services\RaceTime::normalize($typed, (string) $request->input('race_distance')) ?? '?']);
        }

        $validated = $request->validate([
            'age'           => 'required|integer|min:14|max:90',
            'race_distance' => 'required|string|in:5km,10km,half_marathon,marathon',
            'race_time'     => ['required', 'string', 'regex:/^(\d+:)?\d{1,2}:\d{2}$/'],
            'weekly_runs'   => 'nullable|integer|min:1|max:14',
        ], [
            'race_time.regex' => 'Trag deine Zeit in Minuten ein, z. B. 55, oder als 1:45:00.',
        ]);

        $estimate = self::estimateFromRace($validated['age'], $validated['race_distance'], $validated['race_time']);

        if (! $estimate) {
            return response()->json(self::estimateError($validated['race_distance'], $validated['race_time']), 422);
        }

        return response()->json($estimate);
    }

    private const RACE_METERS = [
        '5km'           => 5000,
        '10km'          => 10000,
        'half_marathon' => 21097.5,
        'marathon'      => 42195,
    ];

    /** Die Strecke im Satz: „22:30 für einen Halbmarathon?“, „Meintest du 5 km?“ */
    private const RACE_WORDS = [
        '5km'           => ['5 km', '5 km'],
        '10km'          => ['10 km', '10 km'],
        'half_marathon' => ['einen Halbmarathon', 'den Halbmarathon'],
        'marathon'      => ['einen Marathon', 'den Marathon'],
    ];

    /**
     * Warum sich aus dieser Zeit nichts schätzen lässt (Befund 05 der
     * Design-Prüfung: „Mit dieser Zeit lässt sich nichts schätzen“ half
     * niemandem). Passt die Zeit zu einer anderen Strecke, fragt die Meldung
     * danach und liefert sie als `suggestion` mit — die Seite bietet sie zum
     * Antippen an.
     *
     * @return array{errors: array<string, list<string>>, suggestion?: string}
     */
    private static function estimateError(string $distance, string $time): array
    {
        $vdot = self::vdotFromRace($distance, $time);

        // Langsamer als die Tabelle reicht: kein Tippfehler, sondern ein Einsteiger.
        if ($vdot !== null && $vdot < self::VDOT_MIN) {
            return ['errors' => ['race_time' => [
                'Für diese Zeit reicht die Tabelle nicht. Lass die Bestzeit einfach weg, Zone3 lernt dein Tempo aus den ersten Läufen.',
            ]]];
        }

        // Dieselbe Zeit auf den anderen Strecken: die plausibelste gewinnt.
        $best = null;
        foreach (array_keys(self::RACE_METERS) as $other) {
            if ($other === $distance) {
                continue;
            }
            $v = self::vdotFromRace($other, $time);
            if ($v !== null && $v >= 25 && $v <= 80 && ($best === null || abs($v - 45) < abs($best[1] - 45))) {
                $best = [$other, $v];
            }
        }

        if ($best) {
            return [
                'errors' => ['race_time' => [
                    "{$time} für " . self::RACE_WORDS[$distance][0] . '? Meintest du ' . self::RACE_WORDS[$best[0]][0] . '?',
                ]],
                'suggestion' => $best[0],
            ];
        }

        return ['errors' => ['race_time' => ['Diese Zeit passt nicht zur Strecke. Bitte prüfe Distanz und Zeit.']]];
    }

    private const VDOT_MIN = 20;
    private const VDOT_MAX = 90;

    /** Der VDOT aus Strecke und Zeit, ungeprüft — oder null, wenn die Eingabe keine Zeit ist. */
    private static function vdotFromRace(string $distance, string $time): ?float
    {
        $meters = self::RACE_METERS[$distance] ?? null;

        // Dieselbe Lesart wie im Browser: „55“ sind Minuten, „1:45“ beim
        // Halbmarathon und Marathon eine Stunde und 45 Minuten (RaceTime).
        $seconds = \App\Services\RaceTime::seconds($time, $distance) ?? 0;

        if (! $meters || $seconds <= 0) {
            return null;
        }

        return \App\Services\Vdot::fromPerformance($meters, $seconds) ?: null;
    }

    /**
     * Schwelle und Puls aus einer Bestzeit — gerechnet, nicht geraten
     * (Entscheidung von Jan, 03.11.2026).
     *
     * Vorher fragte die Schätzung OpenAI, im Request: sie wartete, kostete
     * Geld und scheiterte mit „Schätzung fehlgeschlagen“, sobald das Budget
     * griff. Die Schwelle kommt jetzt über den VDOT, wie überall sonst in
     * Zone3 (T = 88 % VO2max). Der Puls ist eine Faustformel und als solche
     * gekennzeichnet: Maximalpuls nach Tanaka (208 − 0,7 × Alter), Schwelle
     * bei 90 % davon. Eine Uhr misst beides später besser.
     *
     * @return array{threshold_heart_rate:int,max_heart_rate:int,threshold_speed:string,vdot:float}|null
     */
    public static function estimateFromRace(int $age, string $distance, string $time): ?array
    {
        $vdot = self::vdotFromRace($distance, $time);
        if (! $vdot || $vdot < self::VDOT_MIN || $vdot > self::VDOT_MAX) {
            return null;
        }

        $maxHr = (int) round(208 - 0.7 * $age);

        return [
            'threshold_heart_rate' => (int) round($maxHr * 0.90),
            'max_heart_rate'       => $maxHr,
            'threshold_speed'      => \App\Services\PaceFormat::fromSeconds(\App\Services\Vdot::paceAt($vdot, \App\Services\Vdot::THRESHOLD)),
            'vdot'                 => round($vdot, 1),
        ];
    }

    /**
     * Save runner profile (manually entered or AI-estimated values).
     */
    public function saveProfile(Request $request)
    {
        $request->merge(['threshold_speed' => \App\Services\PaceFormat::normalizeInput($request->input('threshold_speed'))]);

        $validated = $request->validate([
            'threshold_heart_rate' => 'required|integer|min:100|max:220',
            'max_heart_rate'       => 'required|integer|min:100|max:220',
            'threshold_speed'      => 'required|string|regex:/^[0-9]{1,2}:[0-9]{2}$/',
        ], [
            'threshold_speed.regex' => 'Bitte verwende das Format MM:SS (z.B. 5:30)',
        ]);

        $paceParts     = explode(':', $validated['threshold_speed']);
        $paceInMinutes = (float) ($paceParts[0] + ($paceParts[1] / 60));

        $user    = Auth::user();
        $profile = $user->runnerProfile ?? new RunnerProfile(['user_id' => $user->id]);

        $profile->user_id              = $user->id;
        $profile->threshold_heart_rate = (int) $validated['threshold_heart_rate'];
        $profile->max_heart_rate       = (int) $validated['max_heart_rate'];
        $profile->threshold_speed      = $paceInMinutes;
        $profile->heart_rate_zones     = $profile->calculateHeartRateZones();
        $profile->pace_zones           = $profile->calculatePaceZones();
        $profile->has_completed_setup  = true;
        $profile->save();

        return response()->json(['success' => true]);
    }

    /**
     * Save weekly availability.
     */
    public function saveAvailability(Request $request)
    {
        $validated = $request->validate([
            'availability'                => 'required|array',
            'availability.*.available'    => 'required|boolean',
            'availability.*.duration_min' => 'required|integer|min:0|max:300',

            // Zweites Zeitfenster am selben Tag (z. B. abends). Erst damit
            // kann das norwegische Modell zwei Einheiten an einen Tag legen.
            'availability.*.second_min'   => 'nullable|integer|min:0|max:180',

            // Fester woechentlicher Termin (Laufclub, Vereinstraining). Der
            // Inhalt wechselt und wird nicht geplant — der Tag ist trotzdem
            // belegt und die Einheit zaehlt fuer die Woche.
            'availability.*.fixed'        => 'nullable|array',
            'availability.*.fixed.type'   => ['nullable', Rule::in(self::FIXED_TYPES)],
            'availability.*.fixed.label'  => 'nullable|string|max:40',

            // „Wie viel läufst du zurzeit pro Woche?“ — nur das Onboarding
            // fragt das; das Profil schickt es nicht mit.
            'starting_volume'             => ['nullable', Rule::in(array_keys(RunnerProfile::STARTING_VOLUMES))],
        ]);

        foreach ($validated['availability'] as $day => $entry) {
            // Ein fester Termin an einem gesperrten Tag ergibt keinen Sinn,
            // ein zweites Zeitfenster auch nicht.
            if (empty($entry['available'])) {
                unset($validated['availability'][$day]['fixed'], $validated['availability'][$day]['second_min']);
                continue;
            }

            if (empty($entry['second_min'])) {
                unset($validated['availability'][$day]['second_min']);
            }

            if (! isset($entry['fixed'])) {
                continue;
            }

            // Bezeichnung und Typ sind Beiwerk, kein Grund zum Ablehnen: wer
            // den Termin gerade erst angelegt hat, hat noch nichts getippt.
            // Vorher scheiterte in dem Moment das Speichern der GESAMTEN
            // Verfuegbarkeit — und die Oberflaeche zeigte den Fehler nicht.
            $label = trim($entry['fixed']['label'] ?? '');

            $validated['availability'][$day]['fixed'] = [
                'type'  => $entry['fixed']['type'] ?? 'interval',
                'label' => $label !== '' ? $label : 'Fester Termin',
            ];
        }

        $user    = Auth::user();
        $profile = $user->runnerProfile ?? new RunnerProfile(['user_id' => $user->id]);
        $profile->user_id             = $user->id;
        $before = self::gridInPlan($profile->weekly_availability);
        $profile->weekly_availability = $validated['availability'];

        // Der Startumfang gilt ab dem Tag der Antwort und nur, solange das
        // Konto keine eigenen Läufe hat ({@see \App\Services\WeeklyVolumeService::stated()}).
        if (! empty($validated['starting_volume'])) {
            $profile->starting_weekly_km    = RunnerProfile::STARTING_VOLUMES[$validated['starting_volume']];
            $profile->starting_weekly_km_on = now()->toDateString();
        }

        $profile->save();

        return response()->json([
            'success'       => true,
            'plan_updating' => $this->replanIfChanged($user, $before, self::gridInPlan($profile->weekly_availability)),
        ]);
    }

    /**
     * Was der Plan vom Wochenraster liest: je Tag, ob trainiert wird, wie
     * lange, das Abendfenster und die Art eines festen Termins. Die
     * Bezeichnung des Termins gehört nicht dazu: sie ändert keinen Tag.
     * Ein gesperrter Tag ist gesperrt, egal welche Minuten noch dastehen.
     */
    private static function gridInPlan(mixed $grid): array
    {
        $days = [];

        foreach ((array) $grid as $day => $entry) {
            if (! is_array($entry) || empty($entry['available'])) {
                $days[$day] = null;
                continue;
            }

            $days[$day] = [
                (int) ($entry['duration_min'] ?? 0),
                (int) ($entry['second_min'] ?? 0),
                $entry['fixed']['type'] ?? null,
            ];
        }

        ksort($days);

        return $days;
    }

    /**
     * Save strength & core training preferences.
     */
    public function saveStrength(Request $request)
    {
        $validated = $request->validate([
            'strength_enabled'       => 'required|boolean',
            'strength_days_per_week' => 'nullable|integer|min:1|max:4',
            'strength_equipment'     => 'nullable|array',
            'strength_equipment.*'   => 'string|in:kettlebell,dumbbells,gym,bodyweight,band',
            'strength_experience'    => 'nullable|in:beginner,intermediate,advanced',
        ]);

        $user    = Auth::user();
        $profile = $user->runnerProfile ?? new RunnerProfile(['user_id' => $user->id]);
        $profile->user_id                = $user->id;
        $before = self::strengthInPlan($profile);
        $profile->strength_enabled       = $validated['strength_enabled'];
        $profile->strength_days_per_week = $validated['strength_days_per_week'] ?? 2;
        $profile->strength_equipment     = $validated['strength_equipment'] ?? [];
        $profile->strength_experience    = $validated['strength_experience'] ?? null;
        $profile->save();

        return response()->json([
            'success'       => true,
            'plan_updating' => $this->replanIfChanged($user, $before, self::strengthInPlan($profile)),
        ]);
    }

    /** Was der Plan von der Kraft-Einstellung liest: wie oft pro Woche. */
    private static function strengthInPlan(RunnerProfile $profile): int
    {
        return $profile->strength_enabled ? (int) ($profile->strength_days_per_week ?? 2) : 0;
    }

    /**
     * Was der Plan von der Rad-Einstellung liest. Die FTP gehört nicht dazu:
     * sie ändert Wattzahlen, keinen Tag.
     */
    private static function bikeInPlan(RunnerProfile $profile): ?array
    {
        if (! $profile->bike_enabled) {
            return null;
        }

        $days = array_values((array) ($profile->bike_preferred_days ?? []));
        sort($days);

        return [
            $profile->bike_season,
            $profile->bike_purpose,
            (int) $profile->bike_max_per_week,
            $days,
        ];
    }

    /**
     * Kraft, Rad oder das Wochenraster geändert, während ein Plan läuft: der
     * Plan rechnet gleich neu (Jan, 05.12.2026). Vorher kam die Änderung erst mit dem
     * Wochenplan am Sonntagabend an — wer am Montag Kraft einschaltete, sah
     * eine Woche lang nichts davon. Nur wenn sich etwas geändert hat, das
     * der Plan liest; passt die Woche schon, endet der Job ohne Modellaufruf.
     */
    private function replanIfChanged($user, mixed $before, mixed $after): bool
    {
        if ($before === $after || ! $user->onboarding_completed_at) {
            return false;
        }

        return RegeneratePlanJob::request($user->id, RegeneratePlanJob::REASON_SETTINGS, delaySeconds: 20);
    }

    /**
     * Trainingsmodell und was Zone3 dafür wissen muss. Wird auch aus dem
     * Profil aufgerufen, wie Kraft & Core.
     */
    public function saveTrainingModel(Request $request)
    {
        $validated = $request->validate([
            'training_model'           => ['required', Rule::in(RunnerProfile::TRAINING_MODELS)],
            'running_experience_years' => 'nullable|integer|min:0|max:60',
            'has_lactate_meter'        => 'required|boolean',
            'hills_available'          => 'sometimes|boolean',
        ]);

        $user    = Auth::user();
        $profile = $user->runnerProfile ?? new RunnerProfile(['user_id' => $user->id]);
        $profile->user_id = $user->id;
        $profile->fill(collect($validated)->except('training_model')->all());

        // Mit laufendem Plan wirkt der Wechsel ab dem nächsten Wochenplan
        // (Montag), sonst sofort — im Onboarding gibt es keine Woche, die
        // man umwerfen könnte.
        $profile->chooseTrainingModel(
            $validated['training_model'],
            immediately: ! $user->activeTrainingPlan()->exists(),
        );
        $profile->save();

        return response()->json([
            'success'   => true,
            'next'      => $profile->training_model_next,
            'next_from' => $profile->training_model_next_from?->toDateString(),
        ]);
    }

    /**
     * Rad / Zwift. Die FTP ist optional — ohne sie kann Zone3 keine
     * Radintervalle in % FTP schreiben, lockere Radeinheiten gehen trotzdem.
     */
    public function saveBike(Request $request)
    {
        $validated = $request->validate([
            'bike_enabled'          => 'required|boolean',
            'bike_season'           => ['required', Rule::in(RunnerProfile::BIKE_SEASONS)],
            'bike_purpose'          => ['required', Rule::in(RunnerProfile::BIKE_PURPOSES)],
            'bike_max_per_week'     => 'required|integer|min:1|max:4',
            'bike_preferred_days'   => 'nullable|array',
            'bike_preferred_days.*' => 'string|in:monday,tuesday,wednesday,thursday,friday,saturday,sunday',
            'ftp'                   => 'nullable|integer|min:50|max:600',
        ]);

        $user    = Auth::user();
        $profile = $user->runnerProfile ?? new RunnerProfile(['user_id' => $user->id]);
        $profile->user_id = $user->id;
        $before = self::bikeInPlan($profile);
        $profile->fill([
            ...$validated,
            'bike_preferred_days' => array_values(array_unique($validated['bike_preferred_days'] ?? [])),
        ])->save();

        if ($profile->wasChanged('ftp')) {
            \App\Services\Bike\BikeWorkoutResolver::refreshWatts($user, $profile->ftp);
        }

        return response()->json([
            'success'       => true,
            'plan_updating' => $this->replanIfChanged($user, $before, self::bikeInPlan($profile)),
        ]);
    }

    /**
     * Save race goal as an Event (A-priority by default).
     */
    public function saveGoal(Request $request)
    {
        // Ohne Rennen: Ausrichtung statt Rennen (Jan, 10.11.2026).
        if ($request->input('goal_type') === 'open') {
            $open = $request->validate([
                'open_focus'    => 'required|in:base,speed,maintain',
                'race_distance' => 'nullable|in:5km,10km',
                'open_test'     => 'boolean',
            ]);

            $event = $this->goalOfThisRun($request, open: true);
            $event->fill(Event::openAttributes(
                $open['open_focus'],
                $open['race_distance'] ?? null,
                (bool) ($open['open_test'] ?? true),
            ));
            $event->user_id = Auth::id();
            $event->save();

            $this->rememberGoal($request, $event);

            return response()->json(['success' => true]);
        }

        // Triathlon: geschlossene Beta (Jan, 20.12.2026).
        if (TriathlonGoal::requested($request)) {
            abort_unless(TriathlonGoal::allowed(Auth::user()), 403);
            $attributes = TriathlonGoal::validate($request, nameRequired: false);
            $name       = $attributes['name'] ?? null;
            unset($attributes['name']);

            $event   = $this->goalOfThisRun($request, open: false);
            $ownName = $event->exists && ! $event->isOpen() && filled($event->name) && $event->name !== self::raceName($event);
            $event->fill($attributes);
            if (filled($name)) {
                $event->name = $name;
            } elseif (! $ownName) {
                $event->name = self::raceName($event);
            }
            $event->user_id = Auth::id();
            $event->save();
            $this->rememberGoal($request, $event);

            return response()->json(['success' => true]);
        }

        $validated = $request->validate([
            'name'                => 'nullable|string|max:150',
            'race_distance'       => 'required|string|in:5km,10km,half_marathon,marathon,custom,backyard_ultra',
            'distance_km'         => 'required_if:race_distance,custom|nullable|numeric|min:0.1|max:500',
            // Die Zielzeit ist freiwillig (Jan, 05.12.2026): ohne sie plant
            // Zone3 aufs Ankommen, Zielpace und Zielprüfung gibt es nur mit Zeit.
            'target_time_hours'   => 'nullable|integer|min:0|max:23',
            'target_time_minutes' => 'nullable|integer|min:0|max:59',
            'target_yards'        => 'required_if:race_distance,backyard_ultra|nullable|integer|min:1|max:100',
            'race_date'           => 'required|date|after:today',
        ], [
            'race_date.required'       => 'Wann ist dein Rennen? Bitte wähle das Datum.',
            'race_date.after'          => 'Das Rennen muss in der Zukunft liegen.',
            'distance_km.required_if'  => 'Wie lang ist die Strecke?',
            'target_yards.required_if' => 'Wie viele Stunden sind dein Ziel?',
        ]);

        $attributes = [
            'goal_type'           => 'race',
            'open_focus'          => null,
            'sport'               => Event::SPORT_RUN,
            'swim_m'              => null,
            'bike_km'             => null,
            'run_km'              => null,
            'event_date'          => $validated['race_date'],
            'race_distance'       => $validated['race_distance'],
            'distance_km'         => $validated['distance_km'] ?? null,
            'priority'            => 'A',
            'target_time_hours'   => $validated['target_time_hours'] ?? 0,
            'target_time_minutes' => $validated['target_time_minutes'] ?? 0,
            'target_yards'        => $validated['target_yards'] ?? null,
        ];

        // Wer im Onboarding zurückgeht und das Ziel noch einmal sichert,
        // ändert sein Rennen — er legt kein zweites an. Das Rennen aus diesem
        // Durchgang merkt sich die Session.
        $event = $this->goalOfThisRun($request, open: false);

        // Der Name ist optional: ohne Eingabe heißt das Rennen nach Distanz
        // und Monat („Halbmarathon April 2027“). Einen eigenen Namen („Hannover
        // Marathon“) behält das Rennen — nur der selbst vergebene folgt der
        // neuen Distanz und dem neuen Datum.
        $ownName = $event->exists && ! $event->isOpen() && filled($event->name) && $event->name !== self::raceName($event);
        $event->fill($attributes);

        if (filled($validated['name'] ?? null)) {
            $event->name = $validated['name'];
        } elseif (! $ownName) {
            $event->name = self::raceName($event);
        }
        $event->user_id = Auth::id();
        $event->save();

        $this->rememberGoal($request, $event);

        return response()->json(['success' => true]);
    }

    /** „Halbmarathon April 2027“ — der Name eines Rennens ohne eigenen. */
    private static function raceName(Event $event): string
    {
        return trim($event->distance_label . ' ' . Carbon::parse($event->event_date)->locale('de')->translatedFormat('F Y'));
    }

    /**
     * Das Ziel, das dieser Durchgang ändert — oder ein neues.
     *
     * Ein in diesem Durchgang angelegtes Ziel darf die Art wechseln (erst
     * Rennen gewählt, dann zurück und „Fit bleiben“). Ein übernommenes nicht:
     * dann entsteht ein neues Ziel daneben, und das alte bleibt, wie es war.
     */
    private function goalOfThisRun(Request $request, bool $open): Event
    {
        $id    = $this->goalIdOfThisRun($request, Auth::user());
        $event = $id ? Event::where('user_id', Auth::id())->find($id) : null;

        if ($event && $request->session()->get(self::GOAL_ADOPTED_KEY) && $event->isOpen() !== $open) {
            $event = null;
        }

        return $event ?? new Event(['user_id' => Auth::id()]);
    }

    private function rememberGoal(Request $request, Event $event): void
    {
        if ($event->wasRecentlyCreated) {
            $request->session()->forget(self::GOAL_ADOPTED_KEY);
        }
        $request->session()->put(self::GOAL_EVENT_KEY, $event->id);
    }

    /**
     * Reset onboarding so the user can go through it again.
     */
    public function reset(Request $request)
    {
        $user = Auth::user();
        $user->onboarding_completed_at = null;
        $user->save();

        // Mit laufendem Plan fragt die Einrichtung nicht nach dem Ziel: das
        // ändert man unter „Rennen“, sonst fielen Plan und Ziel auseinander.
        // Ohne Plan gehört das nächste Ziel zu diesem Durchgang — der
        // Ziel-Schritt zeigt und ändert es, statt ein zweites anzulegen.
        $goal = $user->activeTrainingPlan()->exists()
            ? null
            : $user->events()->whereDate('event_date', '>', now()->toDateString())->orderBy('event_date')->first();

        $request->session()->forget([self::RESUME_KEY, self::GOAL_EVENT_KEY, self::GOAL_ADOPTED_KEY]);
        if ($goal) {
            $request->session()->put(self::GOAL_EVENT_KEY, $goal->id);
            $request->session()->put(self::GOAL_ADOPTED_KEY, true);
        }

        return redirect()->route('onboarding');
    }

    public function complete(Request $request)
    {
        $user = Auth::user();
        $goalEventId = $this->goalIdOfThisRun($request, $user);
        $user->onboarding_completed_at = now();

        // Assign Max (companion) as default if user skipped coach selection
        if (! $user->coach_id) {
            $default = Coach::where('slug', 'max')->first();
            if ($default) {
                $user->coach_id = $default->id;
            }
        }

        $user->save();
        $request->session()->forget([self::RESUME_KEY, self::GOAL_EVENT_KEY, self::GOAL_ADOPTED_KEY]);

        // Wer im Onboarding ein Ziel eingetragen hat, bekommt gleich seinen
        // Plan (Entscheidung von Jan, 03.11.2026). Der erste Plan eines
        // Kontos entsteht ohne Interview auf „Dein Plan steht“ (05.12.2026);
        // wer das Onboarding neu durchläuft und schon einmal einen Plan
        // hatte, kommt wie bisher über das Interview.
        // (Geht die Session unterwegs verloren, findet {@see goalIdOfThisRun()} das Ziel trotzdem.)
        $goal = $goalEventId ? $user->events()->find($goalEventId) : null;

        if ($goal && $goal->event_date->isFuture() && ! $goal->trainingPlans()->where('is_active', true)->exists()) {
            return \App\Services\Plan\FirstPlan::pending($user)
                ? redirect()->route('plan.first', ['event' => $goal->id, 'neu' => 1])
                : redirect()->route('plan-interview.show', ['event' => $goal->id]);
        }

        // Einrichtung mit laufendem Plan wiederholt: das Wochenraster kann
        // sich geändert haben, und unterwegs wurde nichts neu gerechnet
        // ({@see replanIfChanged()} wartet auf den Abschluss). Passt der Plan
        // schon, endet der Job ohne Modellaufruf.
        RegeneratePlanJob::request($user->id, RegeneratePlanJob::REASON_SETTINGS, delaySeconds: 20);

        return redirect()->route('dashboard');
    }
}
