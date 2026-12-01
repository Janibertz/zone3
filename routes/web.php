<?php

use App\Http\Controllers\ActivityController;
use App\Http\Controllers\AIController;
use App\Http\Controllers\CoachChatController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\EventController;
use App\Http\Controllers\GoalController;
use App\Http\Controllers\LiveTrackController;
use App\Http\Controllers\OnboardingController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\TrainingPlanController;
use App\Http\Controllers\TrainingSessionController;
use App\Http\Controllers\RunnerProfileController;
use App\Models\Activity;
use App\Models\Event;
use App\Models\TrainingSession;
use App\Http\Controllers\StatisticsController;
use App\Http\Controllers\StravaController;
use App\Http\Controllers\WellbeingController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\SupportTicketController;
use App\Http\Controllers\NewsletterController;
use App\Http\Controllers\PlanInterviewController;
use App\Models\WeeklyReview;
use App\Services\ProgressService;
use App\Services\ReturnToRunService;
use App\Services\TrainingLoadService;
use Carbon\Carbon;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// App version endpoint — used by frontend to detect new deployments
Route::get('/app-version', function () {
    $manifest = public_path('build/manifest.json');
    $version  = file_exists($manifest) ? substr(md5_file($manifest), 0, 12) : 'dev';
    return response()->json(['version' => $version])
        ->header('Cache-Control', 'no-store, no-cache');
})->name('app.version');

Route::get('/', function () {
    return Inertia::render('Welcome', [
        'canLogin' => Route::has('login'),
        'canRegister' => Route::has('register'),
        'laravelVersion' => Application::VERSION,
        'phpVersion' => PHP_VERSION,
        // ROUVY direkt, sobald die App bei ROUVY eingerichtet ist; vorher über intervals.icu.
        'rouvyDirect' => app(\App\Services\Rouvy\RouvyClient::class)->configured(),
    ]);
});

// Datenschutz — öffentlich, Garmin und Strava verlangen eine erreichbare Seite.
// /support war die alte Adresse (u. a. in den Strava-App-Einstellungen) und
// leitet dauerhaft weiter; der Routenname bleibt, damit alte Verweise halten.
Route::get('/privacy', fn() => Inertia::render('Privacy'))->name('privacy');

// Nutzungsbedingungen — öffentlich, Partner (ROUVY) verlangen eine Terms-of-Service-URL.
Route::get('/nutzungsbedingungen', fn() => Inertia::render('Terms'))->name('terms');
Route::permanentRedirect('/terms', '/nutzungsbedingungen');

// Ratgeber und Blog — öffentlich, als Blade-Seiten für Suchmaschinen.
Route::get('/{kind}', [\App\Http\Controllers\ArticleController::class, 'index'])
    ->whereIn('kind', array_keys(\App\Services\Content\Articles::KINDS))->name('articles.index');
Route::get('/{kind}/{slug}', [\App\Http\Controllers\ArticleController::class, 'show'])
    ->whereIn('kind', array_keys(\App\Services\Content\Articles::KINDS))
    ->where('slug', '[a-z0-9-]+')->name('articles.show');
Route::get('/faq', [\App\Http\Controllers\ArticleController::class, 'faq'])->name('faq');
Route::get('/sitemap.xml', [\App\Http\Controllers\ArticleController::class, 'sitemap'])->name('sitemap');

// Impressum mit Kontaktformular — öffentlich wie /privacy.
Route::get('/impressum', [ContactController::class, 'show'])->name('impressum');
Route::post('/kontakt', [ContactController::class, 'store'])->middleware('throttle:5,10')->name('contact.store');

// Universal Links der iOS-App: nur die Rückwege der Verbindungen öffnen die
// App statt Safari. Alles andere auf zone3.run bleibt im Browser — sonst
// landete z. B. das Kalender-Abo (.ics) in der App. Als Route statt Datei,
// weil Apple application/json erwartet und der Datei die Endung fehlt.
Route::get('/.well-known/apple-app-site-association', fn () => response()->json([
    'applinks' => [
        'details' => [[
            'appIDs'     => [(config('services.apns.team_id') ?: 'Y7NR92XBVK') . '.' . (config('services.apns.bundle_id') ?: 'run.zone3.app')],
            'components' => [
                ['/' => '/garmin/callback*'],
                ['/' => '/coros/callback*'],
                ['/' => '/polar/callback*'],
                ['/' => '/whoop/callback*'],
                ['/' => '/intervals/callback*'],
                ['/' => '/rouvy/callback*'],
                ['/' => '/strava/callback*'],
                // Anmeldelink aus der Mail: öffnet die App, dort wird angemeldet.
                ['/' => '/login/link/*'],
                // Knopf „Tagesform eintragen“ (Telegram, Push): öffnet die App.
                ['/' => '/tagesform'],
            ],
        ]],
    ],
]))->name('apple-app-site-association');
Route::permanentRedirect('/support', '/privacy')->name('support');
// Eigener kurzer Pfad, damit nur dieser Knopf die App öffnet — /dashboard als
// Universal Link würde jeden Link auf „Heute“ in die App ziehen (26.11.2026).
// Telegram öffnet den Knopf in seinem eigenen Browser, dort greift kein
// Universal Link. Auf dem iPhone darum eine Zwischenseite mit zone3:// (28.11.2026).
Route::get('/tagesform', function (\Illuminate\Http\Request $request) {
    $web = '/dashboard?tagesform=1';
    if (! preg_match('/iPhone|iPod/', (string) $request->userAgent())) {
        return redirect($web);
    }

    return response()->view('open-in-app', [
        'title' => 'Tagesform eintragen',
        'app'   => 'zone3://tagesform',
        'web'   => $web,
    ])->header('Cache-Control', 'no-store');
})->name('tagesform');

// Newsletter unsubscribe — public, no auth required
Route::get('/newsletter/unsubscribe/{token}', [NewsletterController::class, 'unsubscribe'])->name('newsletter.unsubscribe');
Route::post('/newsletter/resubscribe',        [NewsletterController::class, 'resubscribe'])->name('newsletter.resubscribe');

// Support Tickets
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/support/tickets',                         [SupportTicketController::class, 'index']) ->name('support.tickets.index');
    Route::post('/support/tickets',                        [SupportTicketController::class, 'store']) ->name('support.tickets.store');
    Route::get('/support/tickets/{ticket}',                [SupportTicketController::class, 'show'])  ->name('support.tickets.show');
    Route::post('/support/tickets/{ticket}/reply',         [SupportTicketController::class, 'reply']) ->name('support.tickets.reply');
});

// ── Onboarding (auth required, no onboarding-complete check) ──────────────
Route::middleware('auth')->group(function () {
    Route::get('/onboarding', [OnboardingController::class, 'show'])->name('onboarding');
    // Worin Zone3 läuft (App, Homescreen, Browser) — einmal am Tag, für den Admin.
    Route::post('/usage/seen', [\App\Http\Controllers\UsageController::class, 'seen'])->name('usage.seen');
    // Einwilligung in die KI-Auswertung, für Konten von vor dem 12.11.2026.
    Route::post('/ai-consent', [\App\Http\Controllers\AiConsentController::class, 'store'])->name('ai-consent.store');
    Route::post('/onboarding/coach', [OnboardingController::class, 'saveCoach'])->name('onboarding.coach');
    Route::post('/onboarding/estimate-profile', [OnboardingController::class, 'estimateProfile'])->name('onboarding.estimate-profile');
    Route::post('/onboarding/profile', [OnboardingController::class, 'saveProfile'])->name('onboarding.profile');
    Route::post('/onboarding/availability', [OnboardingController::class, 'saveAvailability'])->name('onboarding.availability');
    Route::post('/onboarding/strength', [OnboardingController::class, 'saveStrength'])->name('onboarding.strength');
    Route::post('/onboarding/training-model', [OnboardingController::class, 'saveTrainingModel'])->name('onboarding.training-model');
    Route::post('/onboarding/bike', [OnboardingController::class, 'saveBike'])->name('onboarding.bike');
    Route::post('/onboarding/goal', [OnboardingController::class, 'saveGoal'])->name('onboarding.goal');
    Route::post('/onboarding/reset', [OnboardingController::class, 'reset'])->name('onboarding.reset');
    Route::post('/onboarding/complete', [OnboardingController::class, 'complete'])->name('onboarding.complete');
    // Der Schritt „Benachrichtigungen“ verbindet Telegram und Push — vor dem
    // Abschluss, also ohne die Onboarding-Middleware (wie Strava/Garmin).
    Route::post('/profile/telegram', [\App\Http\Controllers\TelegramLinkController::class, 'store'])->name('telegram.link');
    Route::post('/push/subscribe', [PushSubscriptionController::class, 'store'])->name('push.subscribe');
    Route::post('/push/unsubscribe', [PushSubscriptionController::class, 'destroy'])->name('push.unsubscribe');
    Route::post('/push/native', [PushSubscriptionController::class, 'storeNative'])->name('push.native');

    // Verbinden geht schon im Onboarding (letzter Schritt), darum ohne die
    // Onboarding-Pruefung. Der Rueckweg fuehrt dorthin zurueck, solange es
    // nicht abgeschlossen ist.
    Route::get('/strava/connect', [StravaController::class, 'connect'])->name('strava.connect');
    Route::get('/strava/callback', [StravaController::class, 'callback'])->name('strava.callback');
    Route::post('/garmin/connect', [\App\Http\Controllers\GarminController::class, 'connect'])->name('garmin.connect');
    Route::post('/coros/connect', [\App\Http\Controllers\CorosController::class, 'connect'])->name('coros.connect');
    Route::post('/polar/connect', [\App\Http\Controllers\PolarController::class, 'connect'])->name('polar.connect');
    Route::post('/whoop/connect', [\App\Http\Controllers\WhoopController::class, 'connect'])->name('whoop.connect');
    Route::post('/intervals/connect', [\App\Http\Controllers\IntervalsController::class, 'connect'])->name('intervals.connect');
    Route::post('/rouvy/connect', [\App\Http\Controllers\RouvyController::class, 'connect'])->name('rouvy.connect');
    Route::patch('/profile/activity-source', [ProfileController::class, 'updateActivitySource'])->name('profile.activity-source');

    // Apple Health aus der iOS-App (08.11.2026): die App liest, der Server
    // nimmt nur mit Einwilligung an. Freigeben geht schon im Verbinden-Schritt
    // des Onboardings (09.11.2026), darum ohne die Onboarding-Pruefung.
    Route::patch('/health/apple/consent', [\App\Http\Controllers\AppleHealthController::class, 'consent'])->name('apple-health.consent');
    Route::post('/health/apple/metrics', [\App\Http\Controllers\AppleHealthController::class, 'metrics'])->name('apple-health.metrics');
    Route::post('/health/apple/workouts', [\App\Http\Controllers\AppleHealthController::class, 'workouts'])->name('apple-health.workouts');

    // Der Verlauf als FIT-Dateien, im letzten Schritt des Onboardings (13.11.2026).
    Route::post('/activities/upload/history', [ActivityController::class, 'uploadHistory'])->middleware('throttle:120,1')->name('activities.upload-history');
    Route::post('/activities/upload/history/done', [ActivityController::class, 'uploadHistoryDone'])->name('activities.upload-history.done');
});

Route::get('/dashboard', function (ProgressService $progressService, TrainingLoadService $trainingLoadService, ReturnToRunService $returnToRunService) {
    $user = auth()->user();

    $upcomingEvents = $user->events()->races()
        ->where('event_date', '>=', now()->toDateString())
        ->orderBy('event_date')
        ->get()
        ->map(fn($e) => [
            'id'                  => $e->id,
            'name'                => $e->name,
            'event_date'          => $e->event_date->format('Y-m-d'),
            'race_distance'       => $e->race_distance,
            'distance_label'      => $e->distance_label,
            'priority'            => $e->priority,
            'target_time_hours'   => $e->target_time_hours,
            'target_time_minutes' => $e->target_time_minutes,
            'target_time_formatted' => $e->target_time_formatted,
            'days_until'          => $e->days_until,
            'weeks_until'         => $e->weeks_until,
            'training_phase'      => $e->training_phase,
        ]);

    $runnerProfile = $user->runnerProfile;
    $thresholdPaceFormatted = null;
    $racePredictions = null;

    if ($runnerProfile && $runnerProfile->threshold_speed) {
        $thresholdPaceFormatted = \App\Services\PaceFormat::fromMinutes((float) $runnerProfile->threshold_speed);

        // Dieselbe Quelle wie auf der Planseite — die Formel stand hier
        // als zweite Kopie und musste von Hand mitgepflegt werden.
        // Aus dem VDOT — siehe VdotService für die Quellen.
        $vdot            = $runnerProfile->vdot();
        $racePredictions = $vdot ? app(\App\Services\RacePredictionService::class)->standardDistances($vdot) : null;
    }

    // Today's session from the active training plan
    $activePlan = $user->activeTrainingPlan;
    $todayStr   = now()->toDateString();
    $todayPlanSession = null;
    $todaySessions    = collect();
    /** Eine Einheit in der Form, die der Aufmacher liest. */
    $sessionSlide = fn (TrainingSession $s) => \App\Services\Today\TodayExtras::withMeasured([
        'id'           => $s->id,
        'type'         => $s->type,
        'sport_type'   => $s->sport_type,
        'title'        => $s->title,
        'description'  => $s->description,
        'steps'        => $s->steps,
        'distance_km'  => $s->distance_km,
        'duration_min' => $s->duration_min,
        'pace_target'  => $s->pace_target,
        'zone'         => $s->zone,
        'intensity'    => $s->intensity,
        'status'       => $s->status,
        'activity_id'  => $s->activity_id,
        'event_id'     => $s->event_id,
        // Ohne Plan keine Planseite: Details öffnen das eigene Sheet (28.11.2026).
        'planless'     => ! $s->training_plan_id,
        'plan_id'      => $activePlan?->id,
        'event_name'   => $s->training_plan_id ? $activePlan?->event?->name : null,
        'session_date' => $s->planned_date->format('Y-m-d'),
        'is_today'     => $s->planned_date->toDateString() === $todayStr,
        'zwo_url'      => $s->hasBikeSteps() ? route('training-sessions.zwo', $s) : null,
        'watch_url'    => \App\Services\Watch\AppleWorkoutWriter::offered($s, ! $user->offersAppleWatch()) ? route('training-sessions.apple-workout', $s) : null,
    ], $s->activity_id ? $s->activity : null);
    if ($activePlan) {
        // An einem Doppel-Tag (norwegisches Modell) stehen zwei Läufe. Ist
        // der Morgen erledigt, zeigt die Karte den Abend — die erste noch
        // offene Laufeinheit, sonst wie bisher die erste des Tages.
        //
        // Ein eingeplantes Workout hat keinen Plan, gehört aber genauso
        // dazu: wer es für heute setzt, will es hier sehen und nicht die
        // nächste Planeinheit in fünf Wochen (Jan, 28.10.2026).
        $ownSessions = fn () => TrainingSession::where(fn ($q) => $q
            ->where('training_plan_id', $activePlan->id)
            ->orWhere(fn ($q) => $q->whereNull('training_plan_id')->where('user_id', $user->id)));

        $todaySessions = $ownSessions()
            ->whereDate('planned_date', $todayStr)
            ->orderBy('sort_order')
            ->get();
        $s = $todaySessions->first(fn ($t) => $t->status === 'planned'
                && (in_array($t->type, \App\Services\TrainingPlanValidator::RUN_TYPES, true) || $t->hasBikeSteps()))
            ?? $todaySessions->first();

        // If today is skipped, fall through to show next upcoming session instead
        if ($s && $s->status === 'skipped') {
            $s = null;
        }

        // No session today (or skipped) → show next upcoming planned session
        if (! $s) {
            $s = $ownSessions()
                ->whereDate('planned_date', '>', $todayStr)
                ->where('status', 'planned')
                ->where('type', '!=', 'rest')
                ->orderBy('planned_date')
                ->orderBy('sort_order')
                ->first();
        }

        if ($s) {
            $todayPlanSession = $sessionSlide($s);
        }
    }

    // Weitere Folien im Aufmacher (Jan, 17.11.2026: „alle Einheiten egal ob
    // Plan oder nicht“): die übrigen Einheiten von heute und Aktivitäten von
    // heute, die an keiner davon hängen. Gehen, Wandern und Yoga nicht —
    // dieselbe Grenze wie unter „Zuletzt“. Sortiert wird im Frontend.
    $todayMore = [];
    foreach ($todaySessions as $t) {
        if ($t->id === ($todayPlanSession['id'] ?? null) || $t->status === 'skipped' || $t->type === 'rest') {
            continue;
        }
        if ($t->was_unplanned && $t->sport_type && ! in_array($t->sport_type, \App\Services\Today\TodayExtras::LAST_TYPES, true)) {
            continue;
        }
        $todayMore[] = $sessionSlide($t);
    }
    $shownActivities = $todaySessions->pluck('activity_id')->filter()->values()->all();
    if ($todayPlanSession && $todayPlanSession['activity_id']) {
        $shownActivities[] = $todayPlanSession['activity_id'];
    }
    foreach (app(\App\Services\Today\TodayExtras::class)->todayActivitySlides($user, $shownActivities) as $slide) {
        $todayMore[] = $slide;
    }

    // „Als Nächstes“ (Jan, 10.11.2026): die folgenden Einheiten als wischbare
    // Kacheln unter der heutigen. Ohne Ruhetage, ohne die oben schon gezeigte,
    // höchstens zwei Wochen voraus — weiter vorn ändert der Plan sich noch.
    $upcomingSessions = [];
    if ($activePlan) {
        $upcomingSessions = TrainingSession::where(fn ($q) => $q
                ->where('training_plan_id', $activePlan->id)
                ->orWhere(fn ($q) => $q->whereNull('training_plan_id')->where('user_id', $user->id)))
            ->whereDate('planned_date', '>=', $todayStr)
            ->whereDate('planned_date', '<=', now()->addDays(14)->toDateString())
            ->where('status', 'planned')
            ->where('type', '!=', 'rest')
            // Nur ausblenden, was oben wirklich steht: vor dem Planstart zeigt
            // der Aufmacher den Tagesvorschlag, nicht die nächste Planeinheit
            // (Jan, 18.11.2026: der Laufclub am 01.12. fehlte hier).
            ->when($todayPlanSession && ($todayPlanSession['is_today'] || ! $user->planStartsLater()),
                fn ($q) => $q->where('id', '!=', $todayPlanSession['id']))
            ->orderBy('planned_date')
            ->orderBy('sort_order')
            ->limit(6)
            ->get(['id', 'training_plan_id', 'planned_date', 'type', 'sport_type', 'title', 'distance_km', 'duration_min'])
            ->map(fn ($t) => [
                'id'           => $t->id,
                'date'         => $t->planned_date->format('Y-m-d'),
                'type'         => $t->type,
                'sport_type'   => $t->sport_type,
                'title'        => $t->title,
                'distance_km'  => $t->distance_km ? (float) $t->distance_km : null,
                'duration_min' => $t->duration_min ? (int) $t->duration_min : null,
                // Ohne Plan öffnet die Kachel das Details-Sheet auf Heute (Jan, 28.11.2026).
                'href'         => $t->training_plan_id && $activePlan->event_id
                    ? "/events/{$activePlan->event_id}/plan?open={$t->id}"
                    : null,
                'sheet'        => ! $t->training_plan_id,
            ])
            ->values()
            ->all();
    }

    // Der Laufclub vor dem Planstart oder ohne Plan (Jan, 16.11.2026: „Im
    // Dashboard als Nächstes steht nur Rad für Dienstag"). Ab morgen — heute
    // nennt ihn schon der Tagesvorschlag oben.
    $appointments = \App\Services\Plan\FixedAppointment::unplanned($user, \Carbon\CarbonImmutable::tomorrow(), \Carbon\CarbonImmutable::today()->addDays(14));
    if ($appointments) {
        $upcomingSessions = collect($upcomingSessions)
            ->concat(array_map(fn ($a) => [
                'id'           => $a['id'],
                'date'         => $a['planned_date'],
                'type'         => $a['type'],
                'sport_type'   => null,
                'title'        => $a['title'],
                'distance_km'  => null,
                'duration_min' => null,
                'href'         => '/calendar',
                'appointment'  => true,
            ], $appointments))
            ->sortBy('date')
            ->take(6)
            ->values()
            ->all();
    }

    // Die Woche als Leiste: je Tag die Einheit des Plans (Mo–So), damit die
    // Übersicht zeigt, was ansteht und was erledigt ist — nicht nur, was
    // gelaufen wurde. Geplante Kilometer kommen aus dem Plan, gelaufene aus
    // den Aktivitäten im Frontend.
    $weekPlan = [];
    if ($activePlan) {
        $monday = now()->startOfWeek();
        $weekPlan = TrainingSession::where(fn ($q) => $q
                ->where('training_plan_id', $activePlan->id)
                ->orWhere(fn ($q) => $q->whereNull('training_plan_id')->where('user_id', $user->id)))
            ->whereDate('planned_date', '>=', $monday->toDateString())
            ->whereDate('planned_date', '<=', $monday->copy()->endOfWeek()->toDateString())
            ->orderBy('planned_date')
            ->orderBy('sort_order')
            ->get(['planned_date', 'type', 'sport_type', 'distance_km', 'duration_min', 'status'])
            ->map(fn ($t) => [
                'date'         => $t->planned_date->format('Y-m-d'),
                'type'         => $t->type,
                'sport_type'   => $t->sport_type,
                'distance_km'  => $t->distance_km ? (float) $t->distance_km : null,
                'duration_min' => $t->duration_min ? (int) $t->duration_min : null,
                'status'       => $t->status,
            ])
            ->values()
            ->all();
    }

    // Ein offener Vorschlag des Coaches zur heutigen Einheit.
    //
    // Er ersetzt die frühere Automatik: bis hierher hat der Wellbeing-Job die
    // Einheit direkt umgeschrieben, und der Athlet fand seinen Schwellenlauf
    // als zwanzig lockere Minuten wieder, ohne gefragt worden zu sein.
    $coachRecommendation = null;

    $open = \App\Models\SessionRecommendation::with('session')
        ->where('user_id', $user->id)
        ->where('status', \App\Models\SessionRecommendation::STATUS_PENDING)
        // Nur für HEUTE. Ein Vorschlag von gestern ist überholt — er beschreibt
        // eine Tagesform, die es nicht mehr gibt. In der Abfrage und nicht
        // danach: seit der Coach auch für Samstag vorschlägt, wäre der
        // neueste offene Vorschlag sonst oft einer, der hier nicht hingehört,
        // und der für heute verschwände hinter ihm.
        ->whereHas('session', fn ($q) => $q->whereDate('planned_date', $todayStr))
        ->latest('id')
        ->first();

    if ($open) {
        $coachRecommendation = [
            'id'         => $open->id,
            'reason'     => $open->reason,
            'source'     => $open->source,
            'session_id' => $open->training_session_id,
            'before'     => $open->before,
            'after'      => $open->after,
            // Vorher/neu als Höhenprofil (Mockup 25.11.2026); neu ist der
            // Ablauf, der nach dem Annehmen gilt, gerechnet ohne Speichern.
            'before_steps' => is_array($open->session?->steps) ? array_values($open->session->steps) : null,
            'after_steps'  => $open->previewSteps(),
        ];
    }

    // Vor dem Planstart (Planstart aus dem Interview liegt in der Zukunft)
    // und ohne Planeinheit heute gibt es den Tagesvorschlag wie ohne Plan
    // (09.11.2026, Jan: „Das wäre doch nice, wenn es bis zum Trainingsstart
    // gehen würde“).
    $planStartsLater = $activePlan ? $user->planStartsLater() : null;
    $bridgeToPlan = $planStartsLater && ! TrainingSession::where('training_plan_id', $activePlan->id)
        ->whereDate('planned_date', $todayStr)
        ->exists();

    // Standalone recommendation session (accepted by user, no active plan)
    $todayRecommendationSession = null;
    if (! $activePlan || $bridgeToPlan) {
        $sr = TrainingSession::where('user_id', $user->id)
            ->whereDate('planned_date', $todayStr)
            ->whereNull('training_plan_id')
            // Ausgelassen heißt „Kein Training heute“: dann bleibt Heute leer.
            ->where('status', '!=', 'skipped')
            ->orderBy('sort_order')
            ->first();
        // Dieselbe Form wie die Planeinheit: ist die Einheit erledigt, stehen
        // die gemessenen Zahlen und die Aktivität daran (28.11.2026 — seit der
        // Abgleich Einheiten ohne Plan erledigt, zeigte „Heute“ sie sonst
        // weiter als „Eingeplant“ mit den Sollwerten und ohne Details).
        if ($sr) {
            $todayRecommendationSession = $sessionSlide($sr);
        }
    }

    return Inertia::render('Dashboard', [
        'canLogin' => Route::has('login'),
        'canRegister' => Route::has('register'),
        'laravelVersion' => Application::VERSION,
        'phpVersion' => PHP_VERSION,
        'stravaConnected' => (bool) $user->stravaAccount,
        'stravaAccount' => $user->stravaAccount ? [
            'username' => $user->stravaAccount->username,
            'last_synced_at' => $user->stravaAccount->last_synced_at,
        ] : null,
        'events' => $upcomingEvents,
        'recentActivities' => Activity::where('user_id', $user->id)->orderByDesc('start_date')->limit(20)->get(Activity::SUMMARY_COLUMNS),
        'suggestions' => $progressService->generateTrainingSuggestions($user),
        'thresholdPace' => $thresholdPaceFormatted,
        // Für die Anzeige gilt die Schwelle aus dem VDOT, mit Herkunft (N10).
        'thresholdDisplay' => $runnerProfile?->thresholdDisplay(),
        'thresholdPaceCalculatedAt' => $runnerProfile?->threshold_pace_calculated_at?->format('d.m.Y H:i'),
        'paceZones' => $runnerProfile?->pace_zones,
        'thresholdPaceHistory' => $runnerProfile?->threshold_pace_history ?? [],
        'racePredictions' => $racePredictions,
        'thresholdPaceCalculating' => (bool) ($runnerProfile?->threshold_pace_calculating),
        'syncResult' => session('sync_result'),
        'todayPlanSession' => $todayPlanSession,
        'todayMore'        => $todayMore,
        'todayRecommendationSession' => $todayRecommendationSession,
        'coachRecommendation'        => $coachRecommendation,
        // Stufe 4: ein Einstellungsvorschlag aus einem Muster (höchstens einer je Woche).
        'settingProposal'            => \App\Services\Coach\SettingProposals::open($user),
        'hasActivePlan' => (bool) $activePlan,
        'bridgeToPlan'  => $bridgeToPlan ? $planStartsLater : null,
        'weekPlan' => $weekPlan,
        // „Mehr Leben“ (10.11.2026): Rennkarte, Coach-Satz, letzter Lauf — ohne Modellaufruf.
        ...(function () use ($user, $weekPlan) {
            $extras = app(\App\Services\Today\TodayExtras::class);
            $race   = $extras->raceCard($user);

            return [
                'raceCard'  => $race,
                'coachLine' => $extras->coachLine($user, $weekPlan, $race),
                'lastActivities' => $extras->recentActivities($user, 5),
            ];
        })(),
        'upcomingSessions' => $upcomingSessions,
        // Reihenfolge und Sichtbarkeit der Module, siehe App\Services\DashboardLayout.
        'dashboardLayout' => \App\Services\DashboardLayout::resolve($user->dashboard_layout),
        // Einsteiger-Checkliste, fest oben (Jan, 07.11.2026); null = geschlossen.
        'starterChecklist' => app(\App\Services\StarterChecklist::class)->forUser($user),
        'notifyOptions' => [
            'vapidPublicKey' => config('services.webpush.public_key'),
            'telegram'       => [
                'available' => app(\App\Services\TelegramClient::class)->configured(),
                'linked'    => $user->hasTelegram(),
            ],
        ],
        'returnToRun' => $returnToRunService->statusFor($user),
        // whereDate statt where: die Spalte ist ein DATE, kommt je nach
        // Treiber aber als "Y-m-d H:i:s" zurueck — ein Stringvergleich
        // gegen "Y-m-d" trifft dann nie.
        'hasWellbeingToday' => $user->wellbeingEntries()
            ->whereDate('date', now()->toDateString())
            ->exists(),

        // Werte des heutigen Check-ins — speisen die Kennzahl-Kacheln, wenn
        // keine Garmin-Verbindung besteht.
        'wellbeingToday' => (function () use ($user) {
            $entry = $user->wellbeingEntries()
                ->whereDate('date', now()->toDateString())
                ->first(['energy_level', 'mood', 'sleep_quality', 'muscle_soreness', 'stress_level', 'is_sick', 'is_injured']);

            return $entry ? [
                'energy_level'    => $entry->energy_level,
                'mood'            => $entry->mood,
                'sleep_quality'   => $entry->sleep_quality,
                'muscle_soreness' => $entry->muscle_soreness,
                'stress_level'    => $entry->stress_level,
                'is_sick'         => (bool) $entry->is_sick,
                'is_injured'      => (bool) $entry->is_injured,
            ] : null;
        })(),

        // Sessions completed without any feedback (no stars, no RPE, no notes), excluding rest days
        'unratedSessions' => TrainingSession::where('user_id', $user->id)
            ->where('status', 'completed')
            ->where('type', '!=', 'rest')
            ->whereNull('rating')
            ->whereNull('effort_perceived')
            ->where(fn ($q) => $q->whereNull('feeling_notes')->orWhere('feeling_notes', ''))
            // „Nicht bewerten“ — bewusst ohne Bewertung (09.11.2026).
            ->whereNull('rating_skipped_at')
            ->whereHas('trainingPlan')
            ->with('activity:id,name')
            ->orderByDesc('planned_date')
            ->limit(5)
            ->get()
            ->map(fn ($s) => [
                'id'            => $s->id,
                'title'         => $s->title,
                'activity_name' => $s->activity?->name,
                'type'          => $s->type,
                'planned_date'  => $s->planned_date->format('Y-m-d'),
                'distance_km'   => $s->distance_km,
                'activity_id'   => $s->activity_id,
                'event_id'      => $s->event_id,
            ])
            ->values(),

        // CTL / ATL / TSB training load metrics
        'trainingLoad' => $trainingLoadService->calculate($user->id),
        // 80/20 nach dem, was gelaufen wurde — nicht nach dem Plan.
        'intensityDistribution' => app(\App\Services\IntensityDistributionService::class)->forUser($user->id, $runnerProfile?->vdot(), null, $runnerProfile?->trainingModelOn() ?? 'polarized'),

        // Wochenrückblick (Sonntagnacht, Stufe 4)
        'weeklyReview' => (function () use ($user) {
            // Seit Stufe 4 Sonntagnacht geschrieben: der neueste aus dieser
            // oder der letzten Woche.
            $review = WeeklyReview::where('user_id', $user->id)
                ->whereDate('week_start', '>=', Carbon::now()->startOfWeek(Carbon::MONDAY)->subWeek()->toDateString())
                ->orderByDesc('week_start')
                ->first();
            return $review ? ['content' => $review->content, 'week_start' => $review->week_start->toDateString()] : null;
        })(),

        // Pending PR celebration from coach — generated off-request by a job
        // so the dashboard render never blocks on an OpenAI call. The message
        // appears on the next load once the job has cached it.
        'coachPrMessage' => (function () use ($user) {
            $profile = $user->runnerProfile;
            if (! $profile || ! $profile->pending_pr_activity_id) return null;

            // Return cached message if available
            if ($profile->pending_pr_message) {
                return $profile->pending_pr_message;
            }

            // Not generated yet → kick off background generation, show nothing for now.
            \App\Jobs\GeneratePrMessageJob::dispatch($user->id);
            return null;
        })(),

        // Das Vollbild „Neue Bestzeit“ (seit 09.11.2026). Hängt an derselben
        // Markierung wie die Coach-Nachricht und verschwindet mit ihr.
        'personalRecord' => (function () use ($user) {
            $profile = $user->runnerProfile;
            if (! $profile || ! $profile->pending_pr_activity_id) return null;

            $record = app(\App\Services\BestEffortService::class)
                ->celebration($user->id, (int) $profile->pending_pr_activity_id);
            if (! $record) return null;

            $race = \App\Models\Event::races()->where('user_id', $user->id)
                ->where('event_date', '>=', now()->toDateString())
                ->orderBy('event_date')
                ->first();

            return $record + [
                'race' => $race ? ['name' => $race->name, 'days' => $race->days_until] : null,
            ];
        })(),

        // „Woche geschafft“ und „Rennen gelaufen“ (09.11.2026) — ohne
        // Modellaufruf, aus Plan und Aktivitäten. Die Bestzeit hat Vorrang;
        // die Seite zeigt immer nur einen Moment.
        'weekDone' => app(\App\Services\Moments\MomentService::class)->weekDone($user),
        'raceRun'  => app(\App\Services\Moments\MomentService::class)->raceRun($user),

        'aiUsage' => (function () use ($user) {
            $limit = $user->ai_daily_limit ?? 20;
            return ['used' => \App\Models\AiLog::todayCountForUser($user->id), 'limit' => $limit];
        })(),

        // Die wöchentliche Zielprüfung. Sie steht vor der Wochenabfrage, weil
        // sie die groessere Frage stellt: die Woche zu planen hilft wenig,
        // wenn das Ziel nicht mehr stimmt, auf das sie hinführt.
        'goalCheck' => \App\Http\Controllers\GoalCheckController::current(
            $user, app(\App\Services\GoalCheckService::class)
        ),

        // Wochenabfrage — Sonntag und Montag, einmal je Woche. Das Raster im
        // Profil ist der Normalfall; Urlaub und volle Wochen sind Ausnahmen,
        // fuer die es bisher keine Eingabe gab.
        'weekCheck' => (function () use ($user) {
            $profile = $user->runnerProfile;
            if (! \App\Http\Controllers\WeekAvailabilityController::isDue($profile)) {
                return null;
            }

            $start   = \App\Http\Controllers\WeekAvailabilityController::upcomingWeekStart();
            $weekly  = $profile?->weekly_availability ?? [];
            $isoKeys = [1 => 'monday', 2 => 'tuesday', 3 => 'wednesday', 4 => 'thursday',
                        5 => 'friday', 6 => 'saturday', 7 => 'sunday'];

            $days = [];
            for ($i = 0; $i < 7; $i++) {
                $date = $start->addDays($i);
                $slot = $weekly[$isoKeys[$date->isoWeekday()]] ?? null;

                $days[] = [
                    'date'         => $date->format('Y-m-d'),
                    'label'        => $date->locale('de')->isoFormat('dd, D. MMM'),
                    'available'    => (bool) ($slot['available'] ?? false),
                    'duration_min' => (int) ($slot['duration_min'] ?? 0),
                    'fixed'        => $slot['fixed']['label'] ?? null,
                ];
            }

            return ['weekStart' => $start->format('Y-m-d'), 'days' => $days];
        })(),

        // Zone3s Readiness (seit 18.11.2026): eigener Wert aus den Uhr-Werten
        // der Nacht, Belastung und Tagesform — Garmins kommt über keine API.
        'readiness' => app(\App\Services\Readiness\ReadinessService::class)->forDay($user),

        // Garmin recovery data (HRV, sleep, RHR, Body Battery, stress, steps).
        // Per Push ueber die Health API. Missing values stay null ("keine Daten").
        'garminMetrics' => (function () use ($user) {
            if (! $user->receivesHealthMetrics()) return null;

            $rows = \App\Models\GarminDailyMetric::where('user_id', $user->id)
                ->where('date', '>=', now()->subDays(60)->toDateString())
                ->orderBy('date')
                ->get([
                    'date', 'hrv', 'resting_hr', 'sleep_hours', 'sleep_score',
                    'body_battery_low', 'body_battery_high', 'recovery_score', 'stress_avg',
                    'steps', 'vo2max',
                ]);

            if ($rows->isEmpty()) return ['latest' => null, 'series' => [], 'source' => null];

            $series = $rows->map(fn ($r) => [
                'date'               => $r->date->format('Y-m-d'),
                'hrv'                => $r->hrv,
                'resting_hr'         => $r->resting_hr,
                'sleep_hours'        => $r->sleep_hours,
                'sleep_score'        => $r->sleep_score,
                'body_battery_low'   => $r->body_battery_low,
                'body_battery_high'  => $r->body_battery_high,
                'recovery_score'     => $r->recovery_score,
                'stress_avg'         => $r->stress_avg,
                'steps'              => $r->steps,
                'vo2max'             => $r->vo2max,
            ])->values();

            // Woher die Werte kommen — fuer die Beschriftung der Kacheln.
            $source = match (true) {
                (bool) $user->garminConnection?->allows(\App\Models\GarminConnection::HEALTH) => 'Garmin',
                (bool) $user->corosConnection?->readsData()                                    => 'COROS',
                (bool) $user->polarConnection?->readsData()                                    => 'Polar',
                (bool) $user->whoopConnection?->readsData()                                    => 'WHOOP',
                default                                                                        => 'Apple Health',
            };

            return ['latest' => $series->last(), 'series' => $series, 'source' => $source];
        })(),

        // Activities for the recovery dashboard's logbook + weekly-km chart (last 60 days).
        'recoveryActivities' => (function () use ($user) {
            if (! $user->receivesHealthMetrics() && ! $user->stravaAccount) return [];

            return Activity::where('user_id', $user->id)
                ->where('start_date', '>=', now()->subDays(60))
                ->orderByDesc('start_date')
                ->limit(200)
                ->get(['id', 'name', 'type', 'distance', 'moving_time', 'average_speed', 'average_heartrate', 'start_date'])
                ->map(fn ($a) => [
                    'date'        => $a->start_date?->format('Y-m-d'),
                    'name'        => $a->name,
                    'type'        => $a->type,
                    'distance_km' => $a->distance ? round($a->distance / 1000, 2) : null,
                    'moving_time' => $a->moving_time,
                    'speed'       => $a->average_speed,   // m/s
                    'avg_hr'      => $a->average_heartrate,
                ])
                ->values();
        })(),
    ]);
})->middleware(['auth', 'verified', 'onboarding'])->name('dashboard');

Route::get('/api/ai/recommendation/today', [AIController::class, 'recommendToday'])->middleware(['auth', 'verified'])->name('ai.recommendation.today');
Route::post('/api/ai/recommendation/restore', [AIController::class, 'restoreRecommendation'])->middleware(['auth', 'verified'])->name('ai.recommendation.restore');
Route::post('/api/ai/recommendation/accept', [AIController::class, 'acceptRecommendation'])->middleware(['auth', 'verified'])->name('ai.recommendation.accept');
Route::post('/api/ai/recommendation/adjust', [AIController::class, 'adjustRecommendation'])->middleware(['auth', 'verified'])->name('ai.recommendation.adjust');
Route::get('/api/ai/daily-message', [AIController::class, 'dailyMessage'])->middleware(['auth', 'verified'])->name('ai.daily-message');
Route::get('/api/weather/today', [\App\Http\Controllers\WeatherController::class, 'today'])->middleware(['auth', 'verified'])->name('weather.today');
Route::post('/api/return-to-run/dismiss', [\App\Http\Controllers\ReturnToRunController::class, 'dismiss'])->middleware(['auth', 'verified'])->name('return-to-run.dismiss');

Route::middleware(['auth', 'onboarding'])->group(function () {
    Route::get('/mehr', \App\Http\Controllers\MoreController::class)->name('more');
    Route::get('/mehr/geraete', [\App\Http\Controllers\MoreController::class, 'devices'])->name('more.devices');
    Route::get('/mehr/einladen', [\App\Http\Controllers\MoreController::class, 'invite'])->name('more.invite');
    // Gedächtnis des Coaches (Stufe 3): sehen, schreiben, ändern, löschen.
    Route::get('/mehr/gedaechtnis', [\App\Http\Controllers\CoachMemoryController::class, 'index'])->name('more.memory');
    Route::post('/mehr/gedaechtnis', [\App\Http\Controllers\CoachMemoryController::class, 'store'])->name('more.memory.store');
    Route::patch('/mehr/gedaechtnis/{entry}', [\App\Http\Controllers\CoachMemoryController::class, 'update'])->name('more.memory.update');
    Route::delete('/mehr/gedaechtnis', [\App\Http\Controllers\CoachMemoryController::class, 'destroyAll'])->name('more.memory.destroy-all');
    Route::delete('/mehr/gedaechtnis/{entry}', [\App\Http\Controllers\CoachMemoryController::class, 'destroy'])->name('more.memory.destroy');
    Route::delete('/mehr/gedaechtnis/rueckblicke/{review}', [\App\Http\Controllers\CoachMemoryController::class, 'destroyReview'])->name('more.memory.review.destroy');
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::post('/profile/avatar', [ProfileController::class, 'updateAvatar'])->name('profile.avatar');
    Route::patch('/profile/coach', [ProfileController::class, 'updateCoach'])->name('profile.coach');
    Route::post('/starter-checklist/dismiss', function (\Illuminate\Http\Request $request) {
        // Schliessen geht erst, wenn alles erledigt ist — sonst wäre „fest
        // oben“ nur eine Bitte.
        $card = app(\App\Services\StarterChecklist::class)->forUser($request->user());
        abort_unless($card && $card['complete'], 422);
        $request->user()->forceFill(['starter_dismissed_at' => now()])->save();

        return back();
    })->name('starter-checklist.dismiss');
    Route::put('/dashboard/layout', [\App\Http\Controllers\DashboardLayoutController::class, 'update'])->name('dashboard.layout');
    Route::delete('/dashboard/layout', [\App\Http\Controllers\DashboardLayoutController::class, 'destroy'])->name('dashboard.layout.reset');
    Route::delete('/profile/telegram', [\App\Http\Controllers\TelegramLinkController::class, 'destroy'])->name('telegram.unlink');
    Route::post('/profile/calendar', [\App\Http\Controllers\CalendarFeedController::class, 'store'])->name('calendar-feed.store');
    Route::delete('/profile/calendar', [\App\Http\Controllers\CalendarFeedController::class, 'destroy'])->name('calendar-feed.destroy');
    // iOS-Widget: die App holt den Token und legt ihn für das Widget ab.
    Route::post('/widget/token', [\App\Http\Controllers\WidgetController::class, 'token'])->name('widget.token');
    Route::patch('/profile/garmin-workout-sync', [ProfileController::class, 'updateGarminWorkoutSync'])->name('profile.garmin-workout-sync');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // Push Notifications
    Route::patch('/push/settings', [PushSubscriptionController::class, 'updateSettings'])->name('push.settings');
    Route::post('/push/test', [PushSubscriptionController::class, 'test'])->name('push.test');

    Route::post('/strava/sync', [StravaController::class, 'sync'])->name('strava.sync');
    Route::delete('/strava/disconnect', [StravaController::class, 'disconnect'])->name('strava.disconnect');

    // Offizielle Garmin-Verbindung (OAuth2 mit PKCE). Verbinden steht beim
    // Onboarding, der Callback weiter unten ausserhalb der Anmeldung.
    Route::delete('/garmin/connection', [\App\Http\Controllers\GarminController::class, 'disconnect'])->name('garmin.connection.destroy');

    // COROS ueber MCP: nur Workouts auf die Uhr (seit 05.11.2026).
    Route::delete('/coros/connection', [\App\Http\Controllers\CorosController::class, 'disconnect'])->name('coros.connection.destroy');
    Route::delete('/polar/connection', [\App\Http\Controllers\PolarController::class, 'disconnect'])->name('polar.connection.destroy');
    Route::delete('/whoop/connection', [\App\Http\Controllers\WhoopController::class, 'disconnect'])->name('whoop.connection.destroy');
    Route::delete('/intervals/connection', [\App\Http\Controllers\IntervalsController::class, 'disconnect'])->name('intervals.connection.destroy');
    Route::delete('/rouvy/connection', [\App\Http\Controllers\RouvyController::class, 'disconnect'])->name('rouvy.connection.destroy');
    Route::patch('/coros/workout-sync', [\App\Http\Controllers\CorosController::class, 'updateWorkoutSync'])->name('coros.workout-sync');
    Route::patch('/coros/data-import', [\App\Http\Controllers\CorosController::class, 'updateDataImport'])->name('coros.data-import');


    // Apple Watch per WorkoutKit (08.11.2026): die App holt die Einheiten als
    // JSON und plant sie selbst ein. Kein Modellaufruf.
    Route::get('/apple-watch/workouts', [\App\Http\Controllers\AppleWatchController::class, 'upcoming'])->name('apple-watch.workouts');
    Route::get('/apple-watch/workouts/{session}', [\App\Http\Controllers\AppleWatchController::class, 'show'])->name('apple-watch.workout');
    Route::patch('/apple-watch/sync', [\App\Http\Controllers\AppleWatchController::class, 'updateSync'])->name('apple-watch.sync');


    Route::get('/activities', [ActivityController::class, 'index'])->name('activities.index');
    Route::post('/activities/upload', [ActivityController::class, 'upload'])->name('activities.upload');
    Route::get('/activities/{activity}', [ActivityController::class, 'show'])->name('activities.show');
    Route::delete('/activities/{activity}', [ActivityController::class, 'destroy'])->name('activities.destroy');
    Route::post('/activities/{activity}/link', [ActivityController::class, 'link'])->name('activities.link');
    Route::get('/statistics', [StatisticsController::class, 'index'])->name('statistics.index');

    // Wrapped / Rückblick
    Route::get('/rueckblick',         [\App\Http\Controllers\WrappedController::class, 'index'])->name('wrapped.index');
    Route::get('/api/wrapped',        [\App\Http\Controllers\WrappedController::class, 'stats'])->name('wrapped.stats');
    Route::post('/api/wrapped/review', [\App\Http\Controllers\WrappedController::class, 'review'])->name('wrapped.review');
    Route::get('/calendar', function () {
        $user = auth()->user();

        // Active plan sessions for calendar
        $activePlan = $user->activeTrainingPlan;
        $sessionQuery = TrainingSession::where('user_id', $user->id)
            ->where(function ($q) use ($activePlan) {
                // Active plan sessions
                if ($activePlan) {
                    $q->where('training_plan_id', $activePlan->id);
                }
                // Standalone recommendation sessions (no plan)
                $q->orWhereNull('training_plan_id');
            })
            // Erledigte Einheiten kommen mit: sie geben dem Tag im Raster
            // seine Farbe. Doppelt erscheinen sie nicht — an einem Tag mit
            // Aktivität zeigt die Tagesansicht die Aktivität.
            ->orderBy('planned_date');

        $trainingSessions = $sessionQuery->get()->map(fn ($s) => [
            'id'           => $s->id,
            'planned_date' => $s->planned_date->format('Y-m-d'),
            'type'         => $s->type,
            'title'        => $s->title,
            'description'  => $s->description,
            'distance_km'  => $s->distance_km,
            'duration_min' => $s->duration_min,
            'pace_target'  => $s->pace_target,
            'zone'         => $s->zone,
            'intensity'    => $s->intensity,
            'status'       => $s->status,
            'skip_reason'  => $s->skip_reason,
            'rating'       => $s->rating,
            'event_id'     => $s->event_id,
            // Ohne Plan keine Planseite: der Tipp öffnet das Details-Sheet.
            'planless'     => ! $s->training_plan_id,
            'activity_id'  => $s->activity_id,
            'sport_type'   => $s->sport_type,
            'steps'        => $s->steps,
        ])->toArray();

        // Feste Termine (Laufclub), die noch kein Plan trägt — ohne Plan
        // oder vor dem Planstart. Acht Wochen voraus reichen fürs Raster.
        $trainingSessions = array_merge($trainingSessions, \App\Services\Plan\FixedAppointment::unplanned(
            $user, \Carbon\CarbonImmutable::today(), \Carbon\CarbonImmutable::today()->addWeeks(8),
        ));

        return Inertia::render('Calendar', [
            'activities' => Activity::where('user_id', $user->id)->orderByDesc('start_date')->get(Activity::SUMMARY_COLUMNS),
            'events'     => $user->events()->orderBy('event_date')->get()->map(fn($e) => [
                'id'                    => $e->id,
                'name'                  => $e->name,
                'event_date'            => $e->event_date->format('Y-m-d'),
                'race_distance'         => $e->race_distance,
                'distance_label'        => $e->distance_label,
                'priority'              => $e->priority,
                'target_time_hours'     => $e->target_time_hours,
                'target_time_minutes'   => $e->target_time_minutes,
                'target_time_formatted' => $e->target_time_formatted,
                'days_until'            => $e->days_until,
                'training_phase'        => $e->training_phase,
            ]),
            'trainingSessions' => $trainingSessions,
            // Die Phasen bis zum Rennen des aktiven Plans, ab heute — der
            // Streifen unter dem Raster.
            'phaseSegments' => $activePlan?->event
                ? app(\App\Services\PeriodizationService::class)->segments($activePlan->event)
                : [],
        ]);
    })->name('calendar');

    Route::get('/goals', [GoalController::class, 'index'])->name('goals.index');
    Route::post('/goals', [GoalController::class, 'store'])->name('goals.store');
    Route::delete('/goals/{goal}', [GoalController::class, 'destroy'])->name('goals.destroy');

    // Der feste Tab „Plan“ (Entscheidung von Jan, 03.11.2026). Vorher
    // wechselte der Tab zwischen „Rennen“ und „Plan“, je nachdem, ob ein Plan
    // lief. Jetzt führt er immer hierher: mit aktivem Plan direkt dorthin,
    // sonst ein leerer Zustand mit dem nächsten Schritt.
    Route::get('/plan', function () {
        $user = auth()->user();
        $plan = \App\Models\TrainingPlan::where('user_id', $user->id)
            ->where('is_active', true)
            ->whereHas('event', fn ($q) => $q->whereDate('event_date', '>=', now()->toDateString()))
            ->latest('id')
            ->first();
        if ($plan) {
            return redirect()->route('events.plan.show', $plan->event_id);
        }

        $next = $user->events()
            ->whereDate('event_date', '>', now()->toDateString())
            ->orderByRaw("CASE priority WHEN 'A' THEN 0 WHEN 'B' THEN 1 ELSE 2 END")
            ->orderBy('event_date')
            ->first();

        return Inertia::render('Plan/Start', [
            'event' => $next ? [
                'id'         => $next->id,
                'name'       => $next->name,
                'date_label' => $next->event_date->locale('de')->translatedFormat('j. F Y'),
                'distance'   => $next->distance_label,
                'days_until' => $next->days_until,
                'open'       => $next->isOpen(),
            ] : null,
        ]);
    })->name('plan.home');

    // Events + Training Plans
    Route::get('/events', [EventController::class, 'index'])->name('events.index');
    Route::post('/events', [EventController::class, 'store'])->name('events.store');
    Route::patch('/events/{event}', [EventController::class, 'update'])->name('events.update');
    Route::delete('/events/{event}', [EventController::class, 'destroy'])->name('events.destroy');
    Route::get('/events/{event}/plan', [TrainingPlanController::class, 'show'])->name('events.plan.show');
    Route::get('/events/{event}/race-strategy', [TrainingPlanController::class, 'raceStrategy'])->name('events.plan.strategy');
    Route::get('/events/{event}/race-analysis', [TrainingPlanController::class, 'raceAnalysis'])->name('events.plan.analysis');
    Route::post('/events/{event}/plan/generate', [TrainingPlanController::class, 'generate'])->name('events.plan.generate');
    Route::get('/events/{event}/plan/generate-status', [TrainingPlanController::class, 'generateStatus'])->name('events.plan.generate-status');
    Route::post('/events/{event}/plan/cancel', [TrainingPlanController::class, 'cancel'])->name('events.plan.cancel');
    Route::patch('/events/{event}/plan/result', [TrainingPlanController::class, 'saveResult'])->name('events.plan.result');

    // Training Sessions
    Route::patch('/training-sessions/{session}/complete', [TrainingSessionController::class, 'complete'])->name('training-sessions.complete');
    // Kraft: Übung tauschen (Leichter/Schwerer) und das geführte Training abschließen.
    Route::post('/training-sessions/{session}/exercises/swap', [TrainingSessionController::class, 'swapExercise'])->name('training-sessions.exercises.swap');
    Route::post('/training-sessions/{session}/strength-log', [TrainingSessionController::class, 'strengthLog'])->name('training-sessions.strength-log');
    Route::patch('/training-sessions/{session}/skip', [TrainingSessionController::class, 'skip'])->name('training-sessions.skip');
    Route::patch('/training-sessions/{session}/move', [TrainingSessionController::class, 'move'])->name('training-sessions.move');
    Route::delete('/training-sessions/{session}', [TrainingSessionController::class, 'destroy'])->name('training-sessions.destroy');
    Route::post('/training-sessions/{session}/adjust', [TrainingSessionController::class, 'adjust'])->name('training-sessions.adjust');
    Route::post('/training-sessions/{session}/adjust-intensity', [TrainingSessionController::class, 'adjustIntensity'])->name('training-sessions.adjust-intensity');
    Route::post('/training-sessions/{session}/send-to-garmin', [TrainingSessionController::class, 'sendToGarmin'])->name('training-sessions.send-to-garmin');
    Route::get('/training-sessions/{session}', [TrainingSessionController::class, 'show'])->name('training-sessions.show');
    Route::get('/training-sessions/{session}/steps', [TrainingSessionController::class, 'sessionSteps'])->name('training-sessions.steps');
    Route::get('/training-sessions/{session}/zwift.zwo', [TrainingSessionController::class, 'zwo'])->name('training-sessions.zwo');
    Route::get('/training-sessions/{session}/apple.workout', [TrainingSessionController::class, 'appleWorkout'])->name('training-sessions.apple-workout');
    Route::patch('/training-sessions/{session}/rate', [TrainingSessionController::class, 'rate'])->name('training-sessions.rate');
    Route::patch('/training-sessions/skip-rating', [TrainingSessionController::class, 'skipRating'])->name('training-sessions.skip-rating');
    Route::patch('/training-sessions/{session}/review-feedback', [TrainingSessionController::class, 'reviewFeedback'])->name('training-sessions.review-feedback');
    // Das kurze Gespraech vor dem naechsten Block. Fragt nur, was die Daten
    // nicht hergeben — alles andere steht schon in den Aktivitaeten.
    Route::get('/plan-interview',  [PlanInterviewController::class, 'show']) ->name('plan-interview.show');
    Route::post('/plan-interview', [PlanInterviewController::class, 'store'])->name('plan-interview.store');

    Route::patch('/training-sessions/{session}/apply-workout', [TrainingSessionController::class, 'applyWorkout'])->name('training-sessions.apply-workout');
    Route::post('/newsletter/preference', [NewsletterController::class, 'updatePreference'])->name('newsletter.preference');

    // ── Workout Baukasten ─────────────────────────────────────────────────────
    Route::get('/workouts',                        [\App\Http\Controllers\WorkoutController::class, 'index'])    ->name('workouts.index');
    Route::get('/workouts/new',                    [\App\Http\Controllers\WorkoutController::class, 'create'])   ->name('workouts.create');
    Route::get('/workouts/list',                   [\App\Http\Controllers\WorkoutController::class, 'list'])     ->name('workouts.list');
    // Geteilte Workouts: der Ersteller gibt frei, jeder darf anwenden.
    Route::get('/workouts/shared',                 [\App\Http\Controllers\WorkoutController::class, 'shared'])       ->name('workouts.shared');
    Route::post('/workouts/{workout}/report',      [\App\Http\Controllers\WorkoutReportController::class, 'store']) ->name('workouts.report');
    Route::post('/workouts/{workout}/public',      [\App\Http\Controllers\WorkoutController::class, 'togglePublic']) ->name('workouts.toggle-public');
    Route::post('/training-sessions/{session}/workout/{workout}', [\App\Http\Controllers\WorkoutController::class, 'applyToSession'])->name('workouts.apply-to-session');
    Route::get('/workouts/{workout}/edit',         [\App\Http\Controllers\WorkoutController::class, 'edit'])     ->name('workouts.edit');
    Route::post('/workouts',                       [\App\Http\Controllers\WorkoutController::class, 'store'])    ->name('workouts.store');
    Route::put('/workouts/{workout}',              [\App\Http\Controllers\WorkoutController::class, 'update'])   ->name('workouts.update');
    Route::delete('/workouts/{workout}',           [\App\Http\Controllers\WorkoutController::class, 'destroy'])  ->name('workouts.destroy');
    Route::post('/workouts/{workout}/duplicate',   [\App\Http\Controllers\WorkoutController::class, 'duplicate'])->name('workouts.duplicate');
    Route::post('/workouts/{workout}/schedule',       [\App\Http\Controllers\WorkoutController::class, 'schedule'])->name('workouts.schedule');

    // Runner Profile Routes (GET redirects to merged profile page)
    Route::get('/profile/runner', fn() => redirect()->route('profile.edit'))->name('runner.profile.show');
    Route::post('/profile/runner', [RunnerProfileController::class, 'store'])->name('runner.profile.store');

    // Wellbeing Routes
    Route::get('/api/wellbeing/today', [WellbeingController::class, 'today'])->name('wellbeing.today');
    // Wochenabfrage: passt die kommende Woche zum Raster im Profil?
    // Wöchentliche Zielprüfung — bleibt das Ziel, wird es angepasst, oder
    // wird darüber geredet?
    Route::post('/api/goal-check/confirm', [\App\Http\Controllers\GoalCheckController::class, 'confirm'])->name('goal-check.confirm');
    Route::post('/api/goal-check/adjust',  [\App\Http\Controllers\GoalCheckController::class, 'adjust'])->name('goal-check.adjust');
    Route::post('/api/goal-check/discuss', [\App\Http\Controllers\GoalCheckController::class, 'discuss'])->name('goal-check.discuss');

    Route::post('/api/week-availability/confirm', [\App\Http\Controllers\WeekAvailabilityController::class, 'confirm'])->name('week-availability.confirm');
    Route::post('/api/week-availability',         [\App\Http\Controllers\WeekAvailabilityController::class, 'store'])->name('week-availability.store');

    Route::post('/api/wellbeing', [WellbeingController::class, 'store'])->name('wellbeing.store');
    Route::get('/api/wellbeing/status', [WellbeingController::class, 'status'])->name('wellbeing.status');
    Route::get('/api/wellbeing/latest/{count?}', [WellbeingController::class, 'latest'])->name('wellbeing.latest');

    // Coach Chat
    Route::get('/api/coach/messages', [CoachChatController::class, 'messages'])->name('coach.messages');
    Route::post('/api/coach/chat', [CoachChatController::class, 'send'])->name('coach.send');
    Route::get('/api/coach/chat/{message}/reply', [CoachChatController::class, 'reply'])->name('coach.reply');
    // Verlauf und Gemerktes sind zwei verschiedene Dinge und werden einzeln geloescht.
    // Ueber einen Vorschlag des Coaches entscheiden. Der Athlet, nicht der Job.
    Route::post('/recommendations/{recommendation}/accept', [\App\Http\Controllers\SessionRecommendationController::class, 'accept'])->name('recommendations.accept');
    Route::post('/recommendations/{recommendation}/reject', [\App\Http\Controllers\SessionRecommendationController::class, 'reject'])->name('recommendations.reject');
    Route::post('/setting-proposals/{proposal}/accept', [\App\Http\Controllers\SettingProposalController::class, 'accept'])->name('setting-proposals.accept');
    Route::post('/setting-proposals/{proposal}/reject', [\App\Http\Controllers\SettingProposalController::class, 'reject'])->name('setting-proposals.reject');

    Route::post('/api/coach/changes/{change}/undo', [CoachChatController::class, 'undoChange'])->name('coach.changes.undo');
    Route::delete('/api/coach/messages', [CoachChatController::class, 'destroyMessages'])->name('coach.messages.destroy');
    Route::delete('/api/coach/notes',    [CoachChatController::class, 'destroyNotes'])->name('coach.notes.destroy');
    Route::post('/api/coach/pr-dismiss', [AIController::class, 'dismissPr'])->name('coach.pr.dismiss');
    Route::post('/moments/seen', [\App\Http\Controllers\MomentController::class, 'seen'])->name('moments.seen');
    Route::post('/review/prompted', [\App\Http\Controllers\MomentController::class, 'reviewPrompted'])->name('review.prompted');
});

// Zurueck aus einer Uebernahme in den eigenen Admin-Account.
//
// Bewusst NICHT hinter der Admin-Middleware: waehrend der Uebernahme ist
// der angemeldete Nutzer der Athlet, und der ist kein Admin. Der Controller
// prueft stattdessen die Session — ohne laufende Uebernahme passiert nichts.
Route::post('/impersonate/stop', [\App\Http\Controllers\Admin\AdminImpersonationController::class, 'stop'])
    ->middleware('auth')
    ->name('impersonate.stop');

// Strava-Webhook — ohne Auth-Middleware, Strava ruft von aussen an.
//
// Ohne Throttle und ohne Token-Pruefung: beides kam mit dem Umbau dazu, der
// zurueckgenommen wurde, und beides kann einen echten Strava-Aufruf abweisen.
// Solange der Import nicht zuverlaessig laeuft, steht ihm nichts im Weg.
Route::get('/strava/webhook', [StravaController::class, 'webhookVerify'])->name('strava.webhook.verify');
Route::post('/strava/webhook', [StravaController::class, 'webhook'])->name('strava.webhook');

// Garmin-Callback ausserhalb von auth: aus der Homescreen-App kommt der
// Rueckweg von Garmin in Safari an, ohne Anmeldung. Der Controller erkennt
// den Athleten am state. Die URL steht so im Garmin Developer Portal.
Route::get('/garmin/callback', [\App\Http\Controllers\GarminController::class, 'callback'])->name('garmin.callback');

// COROS-Rueckweg, aus demselben Grund ohne Anmeldung.
Route::get('/coros/callback', [\App\Http\Controllers\CorosController::class, 'callback'])->name('coros.callback');

// Polar: Rueckweg ohne Anmeldung wie oben, Webhook signiert (HMAC). Der
// Webhook braucht in Cloudflare dieselbe WAF-Skip-Regel wie /strava/webhook.
Route::get('/polar/callback', [\App\Http\Controllers\PolarController::class, 'callback'])->name('polar.callback');
Route::post('/polar/webhook', [\App\Http\Controllers\PolarController::class, 'webhook'])->name('polar.webhook');

// WHOOP: Rueckweg ohne Anmeldung wie bei Polar, Webhook signiert (HMAC mit dem
// Client-Secret). Cloudflare braucht fuer /whoop/webhook eine WAF-Skip-Regel.
Route::get('/whoop/callback', [\App\Http\Controllers\WhoopController::class, 'callback'])->name('whoop.callback');
Route::post('/whoop/webhook', [\App\Http\Controllers\WhoopController::class, 'webhook'])->name('whoop.webhook');

// intervals.icu (nur Zwift): Rueckweg ohne Anmeldung, Webhook mit Geheimnis aus
// der App (INTERVALS_WEBHOOK_SECRET). Cloudflare braucht eine WAF-Skip-Regel.
Route::get('/intervals/callback', [\App\Http\Controllers\IntervalsController::class, 'callback'])->name('intervals.callback');
Route::post('/intervals/webhook', [\App\Http\Controllers\IntervalsController::class, 'webhook'])->name('intervals.webhook');

// ROUVY: Rueckweg ohne Anmeldung, Webhook mit Ed25519-Signatur (Standard Webhooks).
Route::get('/rouvy/callback', [\App\Http\Controllers\RouvyController::class, 'callback'])->name('rouvy.callback');
Route::post('/rouvy/webhook', [\App\Http\Controllers\RouvyController::class, 'webhook'])->name('rouvy.webhook');

// Garmin-Webhook fuer Deregistrierung und Freigaben — ohne Auth, Garmin ruft
// von aussen an. Braucht in Cloudflare dieselbe WAF-Skip-Regel wie
// /strava/webhook. Was der Aufruf behauptet, prueft der Controller bei Garmin.
Route::post('/garmin/webhook/user', [\App\Http\Controllers\GarminController::class, 'webhookUser'])->name('garmin.webhook.user');
Route::post('/garmin/webhook/health', [\App\Http\Controllers\GarminController::class, 'webhookHealth'])->name('garmin.webhook.health');
Route::post('/garmin/webhook/activities', [\App\Http\Controllers\GarminController::class, 'webhookActivities'])->name('garmin.webhook.activities');

// GitHub Webhook — no auth middleware, signature-verified

// Telegram-Bot des Coaches. Geschuetzt durch das Geheimnis im Header, nicht
// durch eine Sitzung — siehe TelegramWebhookController.
// Kalender-Abo: ohne Login, der Token ist der Schutz (siehe CalendarFeedController).
Route::get('/calendar/{token}.ics', [\App\Http\Controllers\CalendarFeedController::class, 'show'])
    ->where('token', '[A-Za-z0-9]{48}')
    ->middleware('throttle:60,1')
    ->name('calendar-feed.show');
// iOS-Widget: ohne Login wie das Kalender-Abo, der Token ist der Schutz (WidgetController).
Route::get('/widget/{token}.json', [\App\Http\Controllers\WidgetController::class, 'show'])
    ->where('token', '[A-Za-z0-9]{48}')
    ->middleware('throttle:60,1')
    ->name('widget.show');
// Live Activity: die App meldet ihre Tokens unter derselben Adresse (WidgetController).
Route::post('/widget/{token}/live-activity', [\App\Http\Controllers\WidgetController::class, 'liveActivity'])
    ->where('token', '[A-Za-z0-9]{48}')
    ->middleware('throttle:30,1')
    ->name('widget.live-activity');
Route::post('/telegram/webhook', [\App\Http\Controllers\TelegramWebhookController::class, 'handle'])->name('telegram.webhook');

// ── LiveTrack ────────────────────────────────────────────────────────────────
// Oeffentliche Verfolgerseite: kein Login, Zugang allein ueber den
// unratebaren Slug. Gedrosselt, damit der Link nicht durchprobiert werden kann.
Route::middleware('throttle:60,1')->group(function () {
    Route::get('/live/{slug}', [LiveTrackController::class, 'show'])->name('live.show');
    Route::get('/live/{slug}/data', [LiveTrackController::class, 'data'])->name('live.data');
    // Steuerung durch die Crew — der Schluessel steckt im Rumpf, nicht im Pfad,
    // damit er nicht in Server-Logs und Referrern landet.
    Route::post('/live/{slug}/crew', [LiveTrackController::class, 'crewUpdate'])->name('live.crew');
});

// Verwaltung durch den Laeufer selbst
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/livetrack', [LiveTrackController::class, 'manage'])->name('live.manage');
    Route::post('/livetrack', [LiveTrackController::class, 'store'])->name('live.store');
    Route::post('/livetrack/test', [LiveTrackController::class, 'testPoll'])->name('live.test');
    Route::post('/livetrack/finish', [LiveTrackController::class, 'finish'])->name('live.finish');
});

require __DIR__.'/auth.php';

// Lesender Diagnose-Zugang (Bearer DIAGNOSE_TOKEN), nur GET.
Route::prefix('diagnose')
    ->middleware([\App\Http\Middleware\DiagnoseToken::class, 'throttle:60,1'])
    ->controller(\App\Http\Controllers\Diagnose\DiagnoseController::class)
    ->group(function () {
        Route::get('system', 'system');
        Route::get('logs', 'logs');
        Route::get('users', 'users');
        Route::get('users/{user}', 'user');
        Route::get('activities/{activity}', 'activity');
    });
