<?php

use App\Http\Controllers\ActivityController;
use App\Http\Controllers\AIController;
use App\Http\Controllers\CoachChatController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\EventController;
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
use App\Services\ReturnToRunService;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// App version endpoint — used by frontend to detect new deployments
Route::get('/app-version', function () {
    $manifest = public_path('build/manifest.json');
    $version  = file_exists($manifest) ? substr(md5_file($manifest), 0, 12) : 'dev';
    return response()->json(['version' => $version])
        ->header('Cache-Control', 'no-store, no-cache');
})->name('app.version');

Route::get('/', function (\Illuminate\Http\Request $request) {
    // Neue Startseite (Jan, 29.12.2026, seit 01.01.2027 die ruhige Fassung):
    // derselbe Zeitpunkt wie die App (`BigUpdate`), vorher nur Konten mit Vorschau. `?mutig=0` zeigt immer
    // den alten Stand; `?mutig=1` gilt nur für angemeldete Admins, ein Gast
    // kann den neuen Stand nie über die Adresse erzwingen.
    $user = $request->user();
    $wish = $request->query('mutig');
    $bold = match (true) {
        $wish === '0' => false,
        $wish === '1' && (bool) $user?->is_admin => true,
        default => app(\App\Services\Release\BigUpdate::class)->bold($user),
    };

    return Inertia::render('Welcome', [
        'bold' => $bold,
        'canLogin' => Route::has('login'),
        // ROUVY direkt, sobald die App bei ROUVY eingerichtet ist; vorher über intervals.icu.
        'rouvyDirect' => app(\App\Services\Rouvy\RouvyClient::class)->configured(),
        // Suunto erst, wenn es für alle freigeschaltet ist (SUUNTO_PUBLIC).
        'suunto'      => app(\App\Services\Suunto\SuuntoClient::class)->publiclyListed(),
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

// Wartung (28.12.2026): der Wartungsbildschirm fragt hier, ob es weitergeht.
Route::get('/wartung/status', fn (\App\Services\Maintenance\Maintenance $m) => response()->json(['active' => $m->isActive()])
    ->header('Cache-Control', 'no-store'))->name('maintenance.status');

// Start der iOS-App (29.12.2026, Jan: ohne Netz blieb der Start schwarz). Die App
// merkt sich, was beim Start passiert ist, und schickt es beim nächsten Start mit
// Netz hierher, damit es im Log steht (/diagnose/logs?q=App-Start). Kein Konto,
// nur kurze Ereigniszeilen, kein Inhalt.
Route::post('/wartung/app-start', function (\Illuminate\Http\Request $request) {
    $data = $request->validate([
        'build'    => ['nullable', 'string', 'max:20'],
        'version'  => ['nullable', 'string', 'max:20'],
        'events'   => ['required', 'array', 'max:60'],
        'events.*' => ['string', 'max:160'],
    ]);
    \Illuminate\Support\Facades\Log::info('App-Start-Protokoll', [
        'build'   => $data['build'] ?? null,
        'version' => $data['version'] ?? null,
        'events'  => $data['events'],
    ]);

    return response()->json(['ok' => true]);
})->middleware('throttle:20,1,app-start')->name('maintenance.app-start');

// Freunde, Paket B: der offene Lauf. Die Seite hinter dem Link sieht jeder,
// zusagen kann jedes Zone3-Konto (auch ohne freigeschaltete Freunde).
Route::get('/lauf/{token}',           [\App\Http\Controllers\MeetupController::class, 'openRun'])->name('open-run.show');
Route::post('/lauf/{token}/gast',     [\App\Http\Controllers\MeetupController::class, 'openRunGuest'])->middleware('throttle:6,10')->name('open-run.guest');
Route::delete('/lauf/{token}/gast',   [\App\Http\Controllers\MeetupController::class, 'openRunGuestLeave'])->name('open-run.guest.leave');
Route::post('/lauf/{token}/melden',   [\App\Http\Controllers\MeetupController::class, 'openRunReport'])->middleware('throttle:5,10')->name('open-run.report');
Route::middleware('auth')->group(function () {
    Route::get('/lauf/{token}/mitmachen', [\App\Http\Controllers\MeetupController::class, 'openRunJoin'])->name('open-run.join');
    Route::post('/lauf/{token}/antwort',  [\App\Http\Controllers\MeetupController::class, 'openRunAnswer'])->middleware('throttle:20,10')->name('open-run.answer');
});
// Einheiten teilen (14.12.2026): die Seite hinter dem Link sieht jeder,
// sofern geöffnet; übernehmen und „Ich komme“ nur mit Konto.
Route::get('/e/{token}', [\App\Http\Controllers\SessionShareController::class, 'show'])->name('shares.show');
Route::middleware('auth')->group(function () {
    Route::get('/e/{token}/anmelden',      [\App\Http\Controllers\SessionShareController::class, 'login'])->name('shares.login');
    Route::get('/e/{token}/tag',           [\App\Http\Controllers\SessionShareController::class, 'day'])->name('shares.day');
    Route::post('/e/{token}/uebernehmen',  [\App\Http\Controllers\SessionShareController::class, 'take'])->middleware('throttle:20,10')->name('shares.take');
    Route::post('/e/{token}/mitlaufen',    [\App\Http\Controllers\SessionShareController::class, 'join'])->middleware('throttle:30,10')->name('shares.join');
    Route::get('/training-sessions/{session}/teilen',  [\App\Http\Controllers\SessionShareController::class, 'sheet'])->name('shares.sheet');
    Route::post('/training-sessions/{session}/teilen', [\App\Http\Controllers\SessionShareController::class, 'send'])->middleware(['friends', 'throttle:30,10'])->name('shares.send');
    Route::post('/training-sessions/{session}/link',   [\App\Http\Controllers\SessionShareController::class, 'link'])->name('shares.link');
    Route::post('/workouts/{workout}/link',            [\App\Http\Controllers\SessionShareController::class, 'workoutLink'])->name('shares.workout-link');
});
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
                ['/' => '/suunto/callback*'],
                ['/' => '/intervals/callback*'],
                ['/' => '/rouvy/callback*'],
                ['/' => '/strava/callback*'],
                // Anmeldelink aus der Mail: öffnet die App, dort wird angemeldet.
                ['/' => '/login/link/*'],
                // Knopf „Tagesform eintragen“ (Telegram, Push): öffnet die App.
                ['/' => '/tagesform'],
                // Freundeslink (auch aus dem QR-Code) und offener Lauf: wer
                // die App hat, landet dort statt im Browser.
                ['/' => '/freunde/hinzufuegen/*'],
                ['/' => '/lauf/*'],
                ['/' => '/e/*'],
            ],
        ]],
    ],
]))->name('apple-app-site-association');

// Android App Links: dieselben Pfade wie oben, festgelegt in den
// Intent-Filtern von android/app/src/main/AndroidManifest.xml. Android prüft
// beim Installieren, ob diese Datei den Signaturschlüssel der App nennt
// (Play Console → App-Integrität → App-Signatur, SHA-256). Ohne Eintrag
// öffnen die Links weiter Chrome.
Route::get('/.well-known/assetlinks.json', fn () => response()->json(
    collect(explode(',', (string) config('services.android.cert_sha256')))
        ->map(fn ($f) => strtoupper(trim($f)))
        ->filter(fn ($f) => preg_match('/^([0-9A-F]{2}:){31}[0-9A-F]{2}$/', $f))
        ->values()
        ->whenNotEmpty(fn ($prints) => collect([[
            'relation' => ['delegate_permission/common.handle_all_urls'],
            'target'   => [
                'namespace'                => 'android_app',
                'package_name'             => config('services.android.package', 'run.zone3.app'),
                'sha256_cert_fingerprints' => $prints->all(),
            ],
        ]]))
        ->all()
))->name('assetlinks');
Route::permanentRedirect('/support', '/privacy')->name('support');
// Eigener kurzer Pfad, damit nur dieser Knopf die App öffnet — /dashboard als
// Universal Link würde jeden Link auf „Heute“ in die App ziehen (26.11.2026).
// Telegram öffnet den Knopf in seinem eigenen Browser, dort greift kein
// Universal Link. Auf dem iPhone darum eine Zwischenseite mit zone3:// (28.11.2026),
// auf Android mit intent:// (08.12.2026).
Route::get('/tagesform', function (\Illuminate\Http\Request $request) {
    $web = '/dashboard?tagesform=1';
    $agent = (string) $request->userAgent();
    if (preg_match('/iPhone|iPod/', $agent)) {
        $app = 'zone3://tagesform';
    } elseif (str_contains($agent, 'Android')) {
        // Chrome und Telegrams Browser öffnen damit die App; ohne App geht
        // es im Browser weiter (seit 08.12.2026).
        $app = 'intent://tagesform#Intent;scheme=zone3;package=run.zone3.app;S.browser_fallback_url='
            . rawurlencode(url($web)) . ';end';
    } else {
        return redirect($web);
    }

    return response()->view('open-in-app', [
        'title' => 'Tagesform eintragen',
        'app'   => $app,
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
    // Triathlon (geschlossene Beta): Beckentage, Rad draußen, zwei am Tag.
    Route::post('/triathlon/settings', [\App\Http\Controllers\Triathlon\TriathlonSettingsController::class, 'update'])->name('triathlon.settings');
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
    Route::post('/suunto/connect', [\App\Http\Controllers\SuuntoController::class, 'connect'])->name('suunto.connect');
    // „Connect URL“ im Suunto-Partnerportal: führt zu Profil → Verbindungen.
    Route::get('/suunto/connect', [\App\Http\Controllers\SuuntoController::class, 'entry'])->name('suunto.entry');
    Route::post('/intervals/connect', [\App\Http\Controllers\IntervalsController::class, 'connect'])->name('intervals.connect');
    Route::post('/rouvy/connect', [\App\Http\Controllers\RouvyController::class, 'connect'])->name('rouvy.connect');
    Route::patch('/profile/activity-source', [ProfileController::class, 'updateActivitySource'])->name('profile.activity-source');

    // Apple Health aus der iOS-App (08.11.2026) und Health Connect aus der
    // Android-App (08.12.2026): die App liest, der Server nimmt nur mit
    // Einwilligung an. Freigeben geht schon im Verbinden-Schritt des
    // Onboardings (09.11.2026), darum ohne die Onboarding-Pruefung.
    foreach (['apple' => ['apple', 'apple-health'], 'connect' => ['health_connect', 'health-connect']] as $path => [$platform, $name]) {
        Route::patch("/health/{$path}/consent", [\App\Http\Controllers\PhoneHealthController::class, 'consent'])->defaults('platform', $platform)->name("{$name}.consent");
        Route::post("/health/{$path}/metrics", [\App\Http\Controllers\PhoneHealthController::class, 'metrics'])->defaults('platform', $platform)->name("{$name}.metrics");
        Route::post("/health/{$path}/workouts", [\App\Http\Controllers\PhoneHealthController::class, 'workouts'])->defaults('platform', $platform)->name("{$name}.workouts");
    }

    // Der Verlauf als FIT-Dateien, im letzten Schritt des Onboardings (13.11.2026).
    Route::post('/activities/upload/history', [ActivityController::class, 'uploadHistory'])->middleware('throttle:120,1')->name('activities.upload-history');
    Route::post('/activities/upload/history/done', [ActivityController::class, 'uploadHistoryDone'])->name('activities.upload-history.done');
});

Route::get('/dashboard', function (ReturnToRunService $returnToRunService) {
    $user = auth()->user();

    // „Heute“ aus einer Stelle (04.12.2026): was oben steht, die Folien in
    // Anzeige-Reihenfolge, „Als Nächstes“ und die Woche. Die Seite zeichnet
    // nur noch, siehe App\Services\Today\TodayView.
    $today    = app(\App\Services\Today\TodayView::class)->for($user);
    $todayStr = $today['date'];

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

    return Inertia::render('Dashboard', [
        'syncResult' => session('sync_result'),
        'today'                      => $today,
        'coachRecommendation'        => $coachRecommendation,
        // Stufe 4: ein Einstellungsvorschlag aus einem Muster (höchstens einer je Woche).
        'settingProposal'            => \App\Services\Coach\SettingProposals::open($user),
        // „Mehr Leben“ (10.11.2026): Rennkarte, Coach-Satz, letzter Lauf — ohne Modellaufruf.
        ...(function () use ($user, $today) {
            $extras = app(\App\Services\Today\TodayExtras::class);
            $race   = $extras->raceCard($user);

            return [
                'raceCard'  => $race,
                // Derselbe Wochenstand wie die Kachel darunter.
                'coachLine' => $extras->coachLine($user, $today['week'], $race),
                'lastActivities' => $extras->recentActivities($user, 5),
            ];
        })(),
        // Freunde (Paket A): Anfeuern von heute und der Block „Deine Freunde“; null = nicht freigeschaltet.
        'friends' => $user->hasFriends() ? app(\App\Services\Friends\FriendFeed::class)->today($user) : null,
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

        // Die Körperwerte von heute (Readiness, Tagesform, Werte der Uhr) für
        // die Kachelreihe. Form, Locker/Hart, Tempo und der Verlauf der
        // Erholung stehen seit 04.12.2026 in der Statistik — dieselbe Klasse.
        'body' => app(\App\Services\Stats\AthleteInsights::class)->body($user),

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
            ->with('activity:id,name,source')
            ->orderByDesc('planned_date')
            ->limit(5)
            ->get()
            ->map(fn ($s) => [
                'id'            => $s->id,
                'title'         => $s->title,
                // Eine Koppel heißt nach der Einheit, nicht nach der Radfahrt.
                'activity_name' => $s->sport_type === TrainingSession::SPORT_BRICK ? null : $s->activity?->display_name,
                'type'          => $s->type,
                'planned_date'  => $s->planned_date->format('Y-m-d'),
                'distance_km'   => $s->distance_km,
                'activity_id'   => $s->activity_id,
                'event_id'      => $s->event_id,
            ])
            ->values(),

        // Wochenrückblick (Sonntagnacht, Stufe 4): von Sonntagabend bis
        // Montagabend im Coach-Block, danach unter „Was der Coach sich merkt“.
        'weeklyReview' => WeeklyReview::freshFor($user),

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

        // Punkte nach einer Einheit (Paket P1, 23.12.2026), nur mit Vorschau.
        'pointsCard' => (function () use ($user) {
            $points = app(\App\Services\Points\Points::class);
            if (! $points->enabledFor($user)) return null;
            // Höchstens alle 10 min je Konto: Soll/Ist der Woche nachzurechnen
            // kostet, und Heute ist die meistbesuchte Seite.
            if (\Illuminate\Support\Facades\Cache::add("points-today:{$user->id}", 1, 600)) {
                $points->sync($user, \Carbon\CarbonImmutable::today()->subDays(7));
            }
            return $points->pendingCard($user);
        })(),

        // Der Rückblick auf das Jahr, Ende Dezember einmal (18.12.2026, Jan).
        'wrappedTeaser' => app(\App\Services\WrappedService::class)->teaser($user),
        // Nach „Später“ eine kleine Kachel, bis er geöffnet ist (18.12.2026, Jan).
        'wrappedTile'   => app(\App\Services\WrappedService::class)->tile($user),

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
            if (! \App\Http\Controllers\WeekAvailabilityController::isDue($profile, $user->seesPreview())) {
                return null;
            }

            // Was schon eingetragen ist (vorab über „Spätere Wochen“ oder
            // eine frühere Antwort), steht vorbefüllt da — sonst das Raster.
            $start = \App\Http\Controllers\WeekAvailabilityController::upcomingWeekStart();
            $days  = \App\Services\Plan\WeekAvailability::days($user, $start);

            // Mit Vorschau-Schalter fragt die Karte „Passt die Vorschau so?“
            // mit den Tagen als Säulen (WeekPreview, ohne Modell).
            $preview = null;
            if ($user->seesPreview()) {
                $current = app(\App\Services\Plan\WeekPreview::class)->current($user);
                if ($current && $current['week'] === $start->format('Y-m-d')) {
                    $preview = \App\Services\Plan\WeekPreview::present($current);
                }
            }

            return [
                'weekStart' => $start->format('Y-m-d'),
                'days'      => $days,
                'adjusted'  => collect($days)->contains('changed', true),
                'preview'   => $preview,
                // „Wie war deine Woche?“ (nur mit Vorschau, WeekFeeling).
                'feel'      => \App\Http\Controllers\WeekFeelController::card($user),
            ];
        })(),

    ]);
})->middleware(['auth', 'verified', 'onboarding'])->name('dashboard');

// GET liest den gespeicherten Vorschlag (nie ein Modell), POST schreibt ihn bei Bedarf.
Route::get('/api/ai/recommendation/today', [AIController::class, 'recommendToday'])->middleware(['auth', 'verified'])->name('ai.recommendation.today');
Route::post('/api/ai/recommendation/today', [AIController::class, 'recommendToday'])->middleware(['auth', 'verified'])->name('ai.recommendation.generate');
Route::post('/api/ai/recommendation/restore', [AIController::class, 'restoreRecommendation'])->middleware(['auth', 'verified'])->name('ai.recommendation.restore');
Route::post('/api/ai/recommendation/accept', [AIController::class, 'acceptRecommendation'])->middleware(['auth', 'verified'])->name('ai.recommendation.accept');
Route::post('/api/ai/recommendation/adjust', [AIController::class, 'adjustRecommendation'])->middleware(['auth', 'verified'])->name('ai.recommendation.adjust');
Route::get('/api/weather/today', [\App\Http\Controllers\WeatherController::class, 'today'])->middleware(['auth', 'verified'])->name('weather.today');
Route::post('/api/week-feel', [\App\Http\Controllers\WeekFeelController::class, 'store'])->middleware(['auth', 'verified', 'throttle:20,1,week-feel'])->name('week-feel.store');
Route::post('/api/return-to-run/dismiss', [\App\Http\Controllers\ReturnToRunController::class, 'dismiss'])->middleware(['auth', 'verified'])->name('return-to-run.dismiss');

Route::middleware(['auth', 'onboarding'])->group(function () {
    Route::get('/mehr', \App\Http\Controllers\MoreController::class)->name('more');
    Route::get('/mehr/geraete', [\App\Http\Controllers\MoreController::class, 'devices'])->name('more.devices');
    Route::get('/mehr/geraete/{provider}', [\App\Http\Controllers\MoreController::class, 'device'])
        ->where('provider', '[a-z-]+')->name('more.device');
    Route::get('/mehr/einstellungen', [\App\Http\Controllers\MoreController::class, 'settings'])->name('more.settings');
    Route::get('/mehr/hilfe', [\App\Http\Controllers\MoreController::class, 'help'])->name('more.help');
    // Punkte, Paket P1 (23.12.2026), nur mit Vorschau.
    Route::get('/mehr/punkte', [\App\Http\Controllers\PointsController::class, 'index'])->name('more.points');
    Route::post('/punkte/gesehen', [\App\Http\Controllers\PointsController::class, 'seen'])->name('points.seen');
    Route::get('/mehr/avatar', [\App\Http\Controllers\AvatarController::class, 'studio'])->name('more.avatar');
    Route::get('/mehr/shop', [\App\Http\Controllers\AvatarController::class, 'shop'])->name('more.shop');
    Route::get('/mehr/raum', [\App\Http\Controllers\AvatarController::class, 'room'])->name('more.room');
    Route::get('/mehr/platz', [\App\Http\Controllers\AvatarController::class, 'place'])->name('more.place');
    Route::post('/avatar/kaufen', [\App\Http\Controllers\AvatarController::class, 'buy'])->name('avatar.buy');
    Route::get('/mehr/avatar/teil/{item}', [\App\Http\Controllers\AvatarController::class, 'item'])->name('more.item')->where('item', '[a-z0-9_.-]+');
    Route::post('/avatar/verbessern', [\App\Http\Controllers\AvatarController::class, 'upgrade'])->name('avatar.upgrade');
    Route::post('/avatar/anziehen', [\App\Http\Controllers\AvatarController::class, 'wear'])->name('avatar.wear');
    Route::get('/mehr/einladen', [\App\Http\Controllers\MoreController::class, 'invite'])->name('more.invite');
    // Dein Training: kleine Unterseiten statt des langen Athletenprofils (Konzept 3, 19.12.2026).
    Route::get('/mehr/woche', [\App\Http\Controllers\TrainingSetupController::class, 'week'])->name('more.week');
    Route::post('/mehr/woche/vorschau', [\App\Http\Controllers\TrainingSetupController::class, 'preview'])->name('more.week.preview')->middleware('throttle:60,1');
    Route::get('/mehr/laufen', [\App\Http\Controllers\TrainingSetupController::class, 'run'])->name('more.run');
    Route::get('/mehr/kraft', [\App\Http\Controllers\TrainingSetupController::class, 'strength'])->name('more.strength');
    Route::get('/mehr/rad', [\App\Http\Controllers\TrainingSetupController::class, 'bike'])->name('more.bike');
    Route::get('/mehr/schwimmen', [\App\Http\Controllers\TrainingSetupController::class, 'swim'])->name('more.swim');
    // Triathlon-Beta (T1): die drei Schwellen, FTP-Test einplanen.
    Route::get('/mehr/triathlon', [\App\Http\Controllers\Triathlon\TriathlonMotorsController::class, 'show'])->name('more.triathlon');
    Route::post('/mehr/triathlon/ftp-test', [\App\Http\Controllers\Triathlon\TriathlonMotorsController::class, 'scheduleFtpTest'])->name('more.triathlon.ftp-test')->middleware('throttle:10,1');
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
    Route::post('/profile/swim', [ProfileController::class, 'updateSwim'])->name('profile.swim');
    Route::post('/starter-checklist/dismiss', function (\Illuminate\Http\Request $request) {
        // Schliessen geht erst, wenn alles erledigt ist — sonst wäre „fest
        // oben“ nur eine Bitte.
        $card = app(\App\Services\StarterChecklist::class)->forUser($request->user());
        abort_unless($card && $card['complete'], 422);
        $request->user()->forceFill(['starter_dismissed_at' => now()])->save();

        return back();
    })->name('starter-checklist.dismiss');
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
    Route::delete('/suunto/connection', [\App\Http\Controllers\SuuntoController::class, 'disconnect'])->name('suunto.connection.destroy');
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
    Route::get('/activities/{activity}/details-bild', [ActivityController::class, 'shareDetail'])->name('activities.share-detail');
    Route::delete('/activities/{activity}', [ActivityController::class, 'destroy'])->name('activities.destroy');
    Route::post('/activities/{activity}/link', [ActivityController::class, 'link'])->name('activities.link');
    // Fahrt aus Zone3 Ride als FIT-Datei, zum Laden in eine andere Trainings-App.
    Route::get('/activities/{activity}/ride.fit', [ActivityController::class, 'rideFit'])->name('activities.ride-fit');
    Route::put('/activities/{activity}/strength-sets', [ActivityController::class, 'updateStrengthSets'])->name('activities.strength-sets');
    Route::get('/statistics', [StatisticsController::class, 'index'])->name('statistics.index');

    // Wrapped / Rückblick
    Route::get('/rueckblick',         [\App\Http\Controllers\WrappedController::class, 'index'])->name('wrapped.index');
    Route::get('/api/wrapped',        [\App\Http\Controllers\WrappedController::class, 'stats'])->name('wrapped.stats');
    Route::post('/api/wrapped/review', [\App\Http\Controllers\WrappedController::class, 'review'])->name('wrapped.review');
    Route::get('/calendar', function () {
        $user = auth()->user();

        // Active plan sessions for calendar
        $activePlan = $user->activeTrainingPlan;
        $sessionQuery = TrainingSession::currentFor($user)
            // Erledigte Einheiten kommen mit: sie geben dem Tag im Raster
            // seine Farbe. Doppelt erscheinen sie nicht — an einem Tag mit
            // Aktivität zeigt die Tagesansicht die Aktivität.
            ->orderBy('planned_date');

        $trainingSessions = $sessionQuery->get()->map(fn ($s) => [
            'id'           => $s->id,
            'planned_date' => $s->planned_date->format('Y-m-d'),
            'type'         => $s->type,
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
                // Für den Kopf des Plan-Tabs („Fit bleiben · Block 2“).
                'goal_type'             => $e->goal_type ?? 'race',
                'block_number'          => $e->block_number,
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
            // Die Trainingspause mit ihren Tagen (`TrainingWeek::pause()`):
            // im Raster gestreift, in der Tagesansicht „Pause“.
            'pause' => app(\App\Services\Plan\TrainingWeek::class)->pause($user),
            // Die Phasen bis zum Rennen des aktiven Plans, ab heute — der
            // Streifen unter dem Raster.
            'phaseSegments' => $activePlan?->event
                ? app(\App\Services\PeriodizationService::class)->segments($activePlan->event)
                : [],
            // Mutiges Design (Vorschau, entscheidet der Browser): die Phasen ab
            // Planstart mit ihrem Stand, damit der Monat auch zeigt, was schon
            // geschafft ist. Billig, darum nicht hinter `seesPreview()`.
            'phaseTrack' => $activePlan?->event
                ? [
                    'from'     => app(\App\Services\PeriodizationService::class)->trackStart($activePlan->event)->toDateString(),
                    'segments' => app(\App\Services\PeriodizationService::class)->track($activePlan->event),
                ]
                : null,
        ]);
    })->name('calendar');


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
    // GET liest (Pacing, gespeicherter Text), POST lässt den fehlenden Text schreiben.
    Route::get('/events/{event}/race-strategy', [TrainingPlanController::class, 'raceStrategy'])->name('events.plan.strategy');
    Route::post('/events/{event}/race-strategy', [TrainingPlanController::class, 'raceStrategy'])->name('events.plan.strategy.generate');
    Route::get('/events/{event}/race-analysis', [TrainingPlanController::class, 'raceAnalysis'])->name('events.plan.analysis');
    Route::post('/events/{event}/race-analysis', [TrainingPlanController::class, 'raceAnalysis'])->name('events.plan.analysis.generate');
    Route::post('/events/{event}/plan/generate', [TrainingPlanController::class, 'generate'])->name('events.plan.generate');
    Route::get('/events/{event}/plan/generate-status', [TrainingPlanController::class, 'generateStatus'])->name('events.plan.generate-status');
    Route::post('/events/{event}/plan/cancel', [TrainingPlanController::class, 'cancel'])->name('events.plan.cancel');
    Route::patch('/events/{event}/plan/result', [TrainingPlanController::class, 'saveResult'])->name('events.plan.result');
    Route::patch('/events/{event}/volume-step', [\App\Http\Controllers\VolumeStepController::class, 'update'])->middleware('throttle:20,1,volume-step')->name('events.volume-step');

    // Training Sessions
    Route::patch('/training-sessions/{session}/complete', [TrainingSessionController::class, 'complete'])->name('training-sessions.complete');
    // Kraft: Übung tauschen (Leichter/Schwerer) und das geführte Training abschließen.
    Route::post('/training-sessions/{session}/exercises/swap', [TrainingSessionController::class, 'swapExercise'])->name('training-sessions.exercises.swap');
    Route::post('/training-sessions/offline-keep', [TrainingSessionController::class, 'offlineKeep'])->name('training-sessions.offline-keep');
    Route::post('/training-sessions/{session}/strength-log', [TrainingSessionController::class, 'strengthLog'])->name('training-sessions.strength-log');
    Route::patch('/training-sessions/{session}/skip', [TrainingSessionController::class, 'skip'])->name('training-sessions.skip');
    Route::patch('/training-sessions/{session}/move', [TrainingSessionController::class, 'move'])->name('training-sessions.move');
    Route::delete('/training-sessions/{session}', [TrainingSessionController::class, 'destroy'])->name('training-sessions.destroy');
    Route::post('/training-sessions/{session}/send-to-garmin', [TrainingSessionController::class, 'sendToGarmin'])->name('training-sessions.send-to-garmin');
    Route::get('/training-sessions/{session}', [TrainingSessionController::class, 'show'])->name('training-sessions.show');
    Route::get('/training-sessions/{session}/steps', [TrainingSessionController::class, 'sessionSteps'])->name('training-sessions.steps');
    Route::get('/training-sessions/{session}/why', [TrainingSessionController::class, 'why'])->name('training-sessions.why');
    Route::get('/training-sessions/{session}/verpflegung', [TrainingSessionController::class, 'fueling'])->name('training-sessions.fueling');
    Route::get('/training-sessions/{session}/zwift.zwo', [TrainingSessionController::class, 'zwo'])->name('training-sessions.zwo');

    // Zone3 Ride (23.12.2026): eine Radeinheit direkt in Zone3 fahren.
    Route::post('/ride/ftp-test', [\App\Http\Controllers\RideController::class, 'startFtpTest'])->name('ride.ftp-test')->middleware('throttle:10,1');
    Route::post('/ride/{session}/ftp', [\App\Http\Controllers\RideController::class, 'acceptFtp'])->name('ride.ftp.accept')->middleware('throttle:10,1');
    // Live-Ansicht am iPhone neben dem Laptop (muss vor /ride/{session} stehen). Eigene
    // Zähler je Route: ohne Präfix teilen sich alle `throttle:`-Routen eines Kontos einen
    // Zähler, und die Meldung pro Sekunde würde jede andere Grenze reißen.
    Route::get('/ride/live', [\App\Http\Controllers\RideLiveController::class, 'show'])->name('ride.live');
    Route::get('/ride/live/state', [\App\Http\Controllers\RideLiveController::class, 'state'])->name('ride.live.state')->middleware('throttle:240,1,ride-live-state');
    Route::post('/ride/live/command', [\App\Http\Controllers\RideLiveController::class, 'command'])->name('ride.live.command')->middleware('throttle:120,1,ride-live-command');
    Route::post('/ride/live/clear', [\App\Http\Controllers\RideLiveController::class, 'clear'])->name('ride.live.clear')->middleware('throttle:30,1,ride-live-clear');
    Route::post('/ride/{session}/live', [\App\Http\Controllers\RideLiveController::class, 'beat'])->name('ride.live.beat')->middleware('throttle:180,1,ride-live-beat');
    Route::get('/ride/{session}', [\App\Http\Controllers\RideController::class, 'show'])->name('ride.show');
    Route::post('/ride/{session}/finish', [\App\Http\Controllers\RideController::class, 'finish'])->name('ride.finish');
    Route::get('/training-sessions/{session}/apple.workout', [TrainingSessionController::class, 'appleWorkout'])->name('training-sessions.apple-workout');
    Route::patch('/training-sessions/{session}/rate', [TrainingSessionController::class, 'rate'])->name('training-sessions.rate');
    Route::patch('/training-sessions/skip-rating', [TrainingSessionController::class, 'skipRating'])->name('training-sessions.skip-rating');
    Route::patch('/training-sessions/{session}/review-feedback', [TrainingSessionController::class, 'reviewFeedback'])->name('training-sessions.review-feedback');
    // Das kurze Gespraech vor dem naechsten Block. Fragt nur, was die Daten
    // nicht hergeben — alles andere steht schon in den Aktivitaeten.
    // Der erste Plan eines Kontos: ohne Interview, die Seite stößt den Bau
    // per POST an und zeigt danach die erste Woche.
    Route::get('/plan/erster/{event}', [\App\Http\Controllers\FirstPlanController::class, 'show'])->name('plan.first');
    // Passt / Ändern auf „Dein Plan steht“ (Schritt 6, nur mit Vorschau).
    Route::post('/plan/erster/{event}/passt', [\App\Http\Controllers\FirstPlanController::class, 'check'])->name('plan.first.check')->middleware('throttle:30,1,first-plan');
    Route::post('/plan/erster/{event}/start', [\App\Http\Controllers\FirstPlanController::class, 'start'])->name('plan.first.start')->middleware('throttle:10,1,first-plan-start');
    Route::post('/plan/erster/{event}/schwelle', [\App\Http\Controllers\FirstPlanController::class, 'threshold'])->name('plan.first.threshold')->middleware('throttle:10,1,first-plan-threshold');
    Route::get('/plan-interview',  [PlanInterviewController::class, 'show']) ->name('plan-interview.show');
    Route::post('/plan-interview', [PlanInterviewController::class, 'store'])->name('plan-interview.store');

    Route::patch('/training-sessions/{session}/apply-workout', [TrainingSessionController::class, 'applyWorkout'])->name('training-sessions.apply-workout');
    Route::post('/newsletter/preference', [NewsletterController::class, 'updatePreference'])->name('newsletter.preference');

    // ── Workout Baukasten ─────────────────────────────────────────────────────
    Route::get('/workouts',                        [\App\Http\Controllers\WorkoutController::class, 'index'])    ->name('workouts.index');
    Route::get('/workouts/new',                    [\App\Http\Controllers\WorkoutController::class, 'create'])   ->name('workouts.create');
    Route::get('/workouts/list',                   [\App\Http\Controllers\WorkoutController::class, 'list'])     ->name('workouts.list');
    Route::get('/workouts/day',                    [\App\Http\Controllers\WorkoutController::class, 'day'])      ->name('workouts.day');
    // Kraft (Paket 3): Übungsauswahl im Builder.
    Route::get('/workouts/exercises',              [\App\Http\Controllers\WorkoutController::class, 'exercises'])->name('workouts.exercises');
    Route::get('/workouts/exercises/{key}',        [\App\Http\Controllers\WorkoutController::class, 'exercise'])->name('workouts.exercise');
    // Geteilte Workouts: der Ersteller gibt frei, jeder darf anwenden.
    Route::get('/workouts/shared',                 [\App\Http\Controllers\WorkoutController::class, 'shared'])       ->name('workouts.shared');
    // Freunde, Paket A (09.12.2026). Der Einladungslink steht ohne die
    // Freischaltung: wer noch nicht freigeschaltet ist, bekommt es dort gesagt.
    Route::get('/freunde/hinzufuegen/{code}',  [\App\Http\Controllers\FriendsController::class, 'join'])  ->name('friends.join');
    Route::post('/freunde/hinzufuegen/{code}', [\App\Http\Controllers\FriendsController::class, 'accept'])->middleware('throttle:20,10')->name('friends.accept');
    Route::middleware('friends')->prefix('freunde')->name('friends.')->group(function () {
        $c = \App\Http\Controllers\FriendsController::class;
        Route::get('/',                              [$c, 'index'])         ->name('index');
        Route::get('/einstellungen',                 [$c, 'settings'])      ->name('settings');
        Route::patch('/einstellungen',               [$c, 'updateSettings'])->name('settings.update');
        Route::post('/link',                         [$c, 'renewLink'])     ->name('link.renew');
        // Freundescode eintippen: gedrosselt, damit niemand Codes durchprobiert.
        Route::post('/code',                         [$c, 'enterCode'])     ->middleware('throttle:15,10')->name('code');
        Route::get('/einheit/{session}',             [$c, 'session'])       ->name('session');
        Route::patch('/einheit/{session}',           [$c, 'updateSession']) ->name('session.update');
        Route::post('/einheit/{session}/reaktion',   [$c, 'react'])         ->middleware('throttle:60,1')->name('react');
        Route::post('/einheit/{session}/kommentare', [$c, 'comment'])       ->middleware('throttle:20,1')->name('comment');
        Route::delete('/kommentare/{comment}',       [$c, 'destroyComment'])->name('comment.destroy');
        Route::post('/kommentare/{comment}/melden',  [$c, 'reportComment']) ->name('comment.report');
        // Paket B: zusammen laufen und Treffpunkt.
        $m = \App\Http\Controllers\MeetupController::class;
        Route::get('/treffen/optionen',              [$m, 'options'])       ->name('meetups.options');
        Route::get('/treffen/vorschau',              [$m, 'preview'])       ->name('meetups.preview');
        Route::get('/treffen/ort-suchen',            [$m, 'places'])        ->middleware('throttle:40,1')->name('meetups.places');
        Route::post('/treffen',                      [$m, 'store'])         ->middleware('throttle:20,10')->name('meetups.store');
        Route::get('/treffen/{meetup}',              [$m, 'show'])          ->whereNumber('meetup')->name('meetups.show');
        Route::post('/treffen/{meetup}/antwort',     [$m, 'answer'])        ->whereNumber('meetup')->name('meetups.answer');
        Route::post('/treffen/{meetup}/einladen',    [$m, 'invite'])        ->whereNumber('meetup')->middleware('throttle:20,10')->name('meetups.invite');
        Route::post('/treffen/{meetup}/da',          [$m, 'arrive'])        ->whereNumber('meetup')->name('meetups.arrive');
        Route::patch('/treffen/{meetup}/offen',      [$m, 'open'])          ->whereNumber('meetup')->name('meetups.open');
        Route::delete('/treffen/{meetup}/gaeste/{guest}', [$m, 'removeGuest'])->whereNumber('meetup')->whereNumber('guest')->name('meetups.guest.remove');
        Route::delete('/treffen/{meetup}',           [$m, 'destroy'])       ->whereNumber('meetup')->name('meetups.destroy');
        // Paket C: die Crew.
        $k = \App\Http\Controllers\CrewController::class;
        Route::get('/crew/neu',                      [$k, 'create'])        ->name('crews.create');
        Route::post('/crew',                         [$k, 'store'])         ->middleware('throttle:10,10')->name('crews.store');
        Route::get('/crew/{crew}',                   [$k, 'show'])          ->whereNumber('crew')->name('crews.show');
        Route::patch('/crew/{crew}',                 [$k, 'update'])        ->whereNumber('crew')->name('crews.update');
        Route::delete('/crew/{crew}',                [$k, 'destroy'])       ->whereNumber('crew')->name('crews.destroy');
        Route::get('/crew/{crew}/verwalten',         [$k, 'manage'])        ->whereNumber('crew')->name('crews.manage');
        Route::get('/crew/{crew}/woche/{monday}',    [$k, 'week'])          ->whereNumber('crew')->name('crews.week');
        Route::post('/crew/{crew}/einladung',        [$k, 'accept'])        ->whereNumber('crew')->name('crews.accept');
        Route::delete('/crew/{crew}/einladung',      [$k, 'decline'])       ->whereNumber('crew')->name('crews.decline');
        Route::post('/crew/{crew}/anfrage',          [$k, 'request'])       ->whereNumber('crew')->middleware('throttle:20,10')->name('crews.request');
        Route::delete('/crew/{crew}/anfrage',        [$k, 'withdraw'])      ->whereNumber('crew')->name('crews.withdraw');
        Route::delete('/crew/{crew}/mitglied',       [$k, 'leave'])         ->whereNumber('crew')->name('crews.leave');
        Route::post('/crew/{crew}/melden',           [$k, 'report'])        ->whereNumber('crew')->middleware('throttle:5,10')->name('crews.report');
        Route::post('/crew/{crew}/einladen',         [$k, 'invite'])        ->whereNumber('crew')->middleware('throttle:20,10')->name('crews.invite');
        Route::delete('/crew/{crew}/einladungen/{user}', [$k, 'uninvite'])  ->whereNumber('crew')->whereNumber('user')->name('crews.uninvite');
        Route::post('/crew/{crew}/anfragen/{user}',  [$k, 'approve'])       ->whereNumber('crew')->whereNumber('user')->name('crews.approve');
        Route::delete('/crew/{crew}/anfragen/{user}', [$k, 'reject'])       ->whereNumber('crew')->whereNumber('user')->name('crews.reject');
        Route::delete('/crew/{crew}/mitglieder/{user}', [$k, 'remove'])     ->whereNumber('crew')->whereNumber('user')->name('crews.remove');
        // Crew-Chat (13.12.2026)
        Route::get('/crew/{crew}/chat',              [$k, 'chat'])          ->whereNumber('crew')->name('crews.chat');
        Route::post('/crew/{crew}/chat',             [$k, 'say'])           ->whereNumber('crew')->middleware('throttle:30,1')->name('crews.chat.store');
        Route::patch('/crew/{crew}/chat/stumm',      [$k, 'mute'])          ->whereNumber('crew')->name('crews.chat.mute');
        Route::delete('/crew/{crew}/chat/{message}', [$k, 'unsay'])         ->whereNumber('crew')->whereNumber('message')->name('crews.chat.destroy');
        Route::post('/crew/{crew}/chat/{message}/reaktion', [$k, 'react'])  ->whereNumber('crew')->whereNumber('message')->middleware('throttle:60,1')->name('crews.chat.react');
        Route::post('/crew/{crew}/chat/{message}/melden', [$k, 'reportMessage'])->whereNumber('crew')->whereNumber('message')->middleware('throttle:10,10')->name('crews.chat.report');
        Route::get('/{user}',                        [$c, 'show'])          ->whereNumber('user')->name('show');
        Route::patch('/{user}',                      [$c, 'update'])        ->whereNumber('user')->name('update');
        Route::delete('/{user}',                     [$c, 'destroy'])       ->whereNumber('user')->name('destroy');
        Route::post('/{user}/blockieren',            [$c, 'block'])         ->whereNumber('user')->name('block');
        Route::delete('/{user}/blockieren',          [$c, 'unblock'])       ->whereNumber('user')->name('unblock');
        Route::post('/{user}/anfeuern',              [$c, 'cheer'])         ->whereNumber('user')->middleware('throttle:30,1')->name('cheer');
    });
    Route::post('/workouts/{workout}/report',      [\App\Http\Controllers\WorkoutReportController::class, 'store']) ->name('workouts.report');
    Route::post('/workouts/{workout}/public',      [\App\Http\Controllers\WorkoutController::class, 'togglePublic']) ->name('workouts.toggle-public');
    Route::post('/training-sessions/{session}/als-workout', [\App\Http\Controllers\WorkoutController::class, 'fromSession'])->middleware('throttle:30,10')->name('workouts.from-session');
    Route::post('/training-sessions/{session}/workout/{workout}', [\App\Http\Controllers\WorkoutController::class, 'applyToSession'])->name('workouts.apply-to-session');
    Route::get('/workouts/{workout}/edit',         [\App\Http\Controllers\WorkoutController::class, 'edit'])     ->name('workouts.edit');
    Route::post('/workouts',                       [\App\Http\Controllers\WorkoutController::class, 'store'])    ->name('workouts.store');
    Route::put('/workouts/{workout}',              [\App\Http\Controllers\WorkoutController::class, 'update'])   ->name('workouts.update');
    Route::delete('/workouts/{workout}',           [\App\Http\Controllers\WorkoutController::class, 'destroy'])  ->name('workouts.destroy');
    Route::post('/workouts/{workout}/duplicate',   [\App\Http\Controllers\WorkoutController::class, 'duplicate'])->name('workouts.duplicate');
    Route::post('/workouts/{workout}/schedule',       [\App\Http\Controllers\WorkoutController::class, 'schedule'])->name('workouts.schedule');
    Route::post('/workouts/{workout}/refill',         [\App\Http\Controllers\WorkoutController::class, 'refill'])->name('workouts.refill');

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

    Route::get('/api/week-availability',          [\App\Http\Controllers\WeekAvailabilityController::class, 'show'])->name('week-availability.show');
    Route::post('/api/week-availability/confirm', [\App\Http\Controllers\WeekAvailabilityController::class, 'confirm'])->name('week-availability.confirm');
    Route::post('/api/week-availability',         [\App\Http\Controllers\WeekAvailabilityController::class, 'store'])->name('week-availability.store');

    Route::post('/api/wellbeing', [WellbeingController::class, 'store'])->name('wellbeing.store');
    Route::get('/api/wellbeing/{entry}/check', [WellbeingController::class, 'check'])->name('wellbeing.check');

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

// Suunto: Rueckweg ohne Anmeldung wie bei WHOOP, ein Webhook fuer Trainings,
// Schlaf und Ressourcen (HMAC mit dem Notification Secret).
Route::get('/suunto/callback', [\App\Http\Controllers\SuuntoController::class, 'callback'])->name('suunto.callback');
Route::post('/suunto/webhook', [\App\Http\Controllers\SuuntoController::class, 'webhook'])->name('suunto.webhook');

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
        Route::get('thresholds', 'thresholds');
        Route::get('place-search', 'placeSearch');
        Route::get('coros/{user}', 'coros');
        Route::get('postfach', 'postfach');
    });
