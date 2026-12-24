<?php

namespace App\Http\Controllers\Admin;

use App\Services\Auth\AdminMfa;

use App\Http\Controllers\Controller;
use App\Jobs\CalculateThresholdPaceJob;
use App\Models\AccountDeletion;
use App\Models\AiLog;
use App\Models\RunnerProfile;
use App\Models\User;
use App\Models\WeeklyReview;
use App\Services\AI\CoachingTextService;
use App\Services\Admin\AdminInsights;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Inertia\Inertia;

class AdminUserController extends Controller
{
    /**
     * Die Athletenliste (Umbau 18.11.2026): alle Konten auf einmal, Filter
     * und Suche im Browser. Bei ein paar Dutzend Konten ist das schneller
     * als jede Seitenzahl, und die Zahlen an den Filtern stimmen.
     */
    public function index(Request $request, AdminInsights $insights)
    {
        $rows = $insights->athleteRows();

        return Inertia::render('Admin/Users/Index', [
            'athletes'  => $rows,
            'deletions' => AccountDeletion::with('admin:id,name')->latest('created_at')->limit(50)->get()
                ->map(fn (AccountDeletion $d) => [
                    'id'            => $d->id,
                    'user_id'       => $d->user_id,
                    'registered_on' => $d->registered_on?->toDateString(),
                    'deleted_at'    => $d->created_at?->toIso8601String(),
                    'by'            => $d->deleted_by,
                    'admin'         => $d->admin ? strtok((string) $d->admin->name, ' ') : null,
                    'impersonating' => $d->while_impersonating,
                    'waitlisted'    => $d->was_waitlisted,
                    'source'        => $d->signup_source,
                    'reason'        => $d->reason,
                ]),
            'filter'   => $request->query('filter', 'all'),
            'search'   => (string) $request->query('search', ''),
        ]);
    }

    public function show(User $user)
    {
        $user->load('runnerProfile', 'stravaAccount', 'coach');

        $activities = $user->activities()
            ->orderByDesc('start_date')
            ->limit(20)
            ->get(['id', 'name', 'type', 'distance', 'moving_time', 'average_heartrate', 'average_speed', 'start_date']);

        $events = $user->events()
            ->with('trainingPlans:id,event_id,is_active,created_at')
            ->orderByDesc('event_date')
            ->get();

        $wellbeingEntries = $user->wellbeingEntries()
            ->orderByDesc('date')
            ->limit(14)
            ->get();

        $wellbeingChart = $user->wellbeingEntries()
            ->orderBy('date')
            ->limit(30)
            ->get(['date', 'energy_level', 'mood', 'sleep_quality', 'muscle_soreness', 'stress_level'])
            ->map(fn ($e) => [
                'date'  => $e->date->toDateString(),
                'score' => round(
                    ($e->energy_level + $e->mood + $e->sleep_quality
                        + (10 - $e->muscle_soreness) + (10 - $e->stress_level)) / 5,
                    1
                ),
            ])
            ->values();

        $activityStats = [
            'total'         => $user->activities()->count(),
            'total_km'      => round($user->activities()->runs()->sum('distance') / 1000, 1),
            'total_runs'    => $user->activities()->runs()->count(),
            'last_activity' => $user->activities()->latest('start_date')->value('start_date'),
        ];

        $aiLogs = AiLog::where('user_id', $user->id)
            ->orderByDesc('created_at')
            ->limit(10)
            ->get();

        $aiStats = [
            'total_calls'  => AiLog::where('user_id', $user->id)->count(),
            'total_cost'   => AiLog::where('user_id', $user->id)->sum('cost_eur'),
            'total_tokens' => AiLog::where('user_id', $user->id)->sum('total_tokens'),
            'by_type'      => AiLog::where('user_id', $user->id)
                ->selectRaw('call_type, COUNT(*) as count, SUM(cost_eur) as cost')
                ->groupBy('call_type')
                ->orderByDesc('count')
                ->get(),
        ];

        $insights = app(AdminInsights::class);
        $user->loadCount('pushSubscriptions')->loadMax('activities', 'start_date');
        $row = $insights->athleteRow($user->loadMissing(['garminConnection', 'corosConnection', 'polarConnection', 'whoopConnection', 'suuntoConnection', 'intervalsConnection', 'rouvyConnection', 'activeTrainingPlan.event']));
        $checklist = app(\App\Services\StarterChecklist::class)->done($user);
        $required  = collect(\App\Services\StarterChecklist::ITEMS)->reject(fn ($i) => $i['optional'] ?? false)->keys();

        return Inertia::render('Admin/Users/Show', [
            // Kopf, Kacheln, Verbindungen und Zeitleiste (18.11.2026).
            'overview'         => [
                'initial'     => $row['initial'],
                'color'       => $row['color'],
                'meta'        => collect([
                    'Dabei seit ' . $user->created_at->format('d.m.'),
                    $user->signup_source ? "über {$user->signup_source}" : null,
                    $user->coach ? "Coach {$user->coach->name}" : null,
                ])->filter()->implode(' · '),
                'plan_line'   => $row['plan_line'],
                'has_plan'    => $row['has_plan'],
                'checklist'   => $required->filter(fn ($k) => $checklist[$k] ?? false)->count() . '/' . $required->count(),
                'way'         => ($w = $insights->way($user)) ? $w . ' · ' . $insights->lastSeenLabel($user) : null,
                'kpis'        => $insights->kpis($user),
                'connections' => $insights->connections($user),
                'timeline'    => $insights->timeline($user),
                'gaps'        => count($insights->planHoles($user)),
                'first'       => $insights->first($user->name),
            ],
            'user'             => $user,
            // Punkte (Jan, 24.12.2026): Stand, Verlauf, vergeben.
            'points'           => app(\App\Services\Points\Points::class)->forAdmin($user),
            'activities'       => $activities,
            'events'           => $events,
            'wellbeingEntries' => $wellbeingEntries,
            'wellbeingChart'   => $wellbeingChart,
            'activityStats'    => $activityStats,
            'aiLogs'           => $aiLogs,
            'aiStats'          => $aiStats,
            'aiTodayUsed'      => AiLog::todayCountForUser($user->id),
            // Die zweite Grenze neben der Anzahl: Euro. Ohne sie hier sah
            // der Admin ein freies Limit, waehrend der Coach schon gesperrt war.
            'aiTodayCost'      => round(AiLog::todayCost($user->id), 4),
            'aiBudgetDefault'  => \App\Services\AI\OpenAIClient::userDefaultBudgetEur(),
            'aiBlockReason'    => app(\App\Services\AI\OpenAIClient::class)->forUser($user->id)->chatBlockReason(),
            // Was bei der Suche nach der Plan-Luecke gefehlt hat: welche
            // Neuberechnungen es gab und warum, was im aktiven Plan steht,
            // und welche Einheiten ohne Plan dastehen.
            'planDiagnostics'  => app(\App\Services\SystemHealth::class)->forUser($user),
            // Gedächtnis des Coaches: nur die Anzahl, nie die Texte (Jan, 30.11.2026).
            'memoryCounts'     => \App\Services\Coach\CoachMemory::counts($user),
        ]);
    }

    /**
     * Admin-Rechte vergeben oder entziehen. Seit 22.12.2026 nur mit einem
     * frischen Code aus der Authenticator-App des handelnden Admins, und
     * jede Änderung steht im Log.
     */
    public function toggleAdmin(Request $request, User $user)
    {
        if ($user->id === auth()->id()) {
            return back()->with('error', 'Du kannst dir selbst keine Admin-Rechte entziehen.');
        }

        $actor = $request->user();
        if (AdminMfa::enabled()) {
            $request->validate(['code' => ['required', 'string', 'max:20']], ['code.required' => 'Bitte gib deinen Admin-Code ein.']);

            if (AdminMfa::check($actor, $request->string('code')) === null) {
                AdminMfa::log('Admin-Rechte: falscher Code', $request, $actor, ['target_id' => $user->id], 'warning');

                return back()->withErrors(['code' => 'Der Code passt nicht.']);
            }
        }

        $user->update(['is_admin' => !$user->is_admin]);
        AdminMfa::log(
            $user->is_admin ? 'Admin-Rechte vergeben' : 'Admin-Rechte entzogen',
            $request, $actor, ['target_id' => $user->id], 'warning',
        );

        return back()->with('success', $user->is_admin ? 'Admin-Rechte vergeben.' : 'Admin-Rechte entzogen.');
    }

    public function toggleActive(User $user)
    {
        if ($user->id === auth()->id()) {
            return back()->with('error', 'Du kannst dein eigenes Konto nicht deaktivieren.');
        }

        $user->update(['is_active' => !$user->is_active]);

        return back()->with('success', $user->is_active ? 'Konto aktiviert.' : 'Konto deaktiviert.');
    }

    /**
     * Strava für einen Athleten freischalten oder wieder ausblenden.
     *
     * Ausblenden trennt nichts: wer verbunden ist, bleibt verbunden.
     */
    public function toggleStrava(User $user)
    {
        $user->update(['strava_allowed' => ! $user->strava_allowed]);

        return back()->with('success', $user->strava_allowed ? 'Strava freigeschaltet.' : 'Strava ausgeblendet.');
    }

    /**
     * Freunde für diesen Athleten ausblenden oder wieder einblenden. Seit
     * 19.12.2026 sind Freunde für alle offen (Jan). Ausblenden löscht
     * nichts: Freundschaften und Einstellungen bleiben, nur sieht sie niemand.
     */
    public function toggleFriends(User $user)
    {
        $user->update(['friends_enabled' => ! $user->friends_enabled]);
        // Der Code steht gleich da, damit der Admin ihn weitergeben kann.
        if ($user->friends_enabled) {
            app(\App\Services\Friends\Friends::class)->code($user);
        }

        return back()->with('success', $user->friends_enabled ? 'Freunde eingeblendet.' : 'Freunde ausgeblendet.');
    }

    /**
     * Triathlon freischalten oder wieder ausblenden (geschlossene Beta, Jan
     * 20.12.2026). Ausblenden löscht nichts: ein Triathlon-Ziel samt Plan
     * bleibt, nur ein neues lässt sich nicht mehr anlegen.
     */
    public function toggleTriathlon(User $user)
    {
        $user->update(['triathlon_enabled' => ! $user->triathlon_enabled]);

        return back()->with('success', $user->triathlon_enabled ? 'Triathlon freigeschaltet.' : 'Triathlon ausgeblendet.');
    }

    /** Vorschau auf noch nicht abgenommene Umbauten je Konto (Jan, 23.12.2026). */
    public function togglePreview(User $user)
    {
        $user->update(['preview_enabled' => ! $user->preview_enabled]);

        return back()->with('success', $user->preview_enabled ? 'Vorschau eingeschaltet.' : 'Vorschau ausgeschaltet.');
    }

    /**
     * Punkte vergeben (Jan, 24.12.2026: auch an Tester, damit sie alles
     * ausprobieren können). Steht als „Von Zone3“ im Verlauf des Athleten.
     */
    public function grantPoints(\Illuminate\Http\Request $request, User $user, \App\Services\Points\Points $points)
    {
        $data = $request->validate([
            'points' => ['required', 'integer', 'min:1', 'max:100000'],
            'reason' => ['nullable', 'string', 'max:80'],
        ], [], ['points' => 'Punkte', 'reason' => 'Grund']);

        $points->grant($user, (int) $data['points'], $data['reason'] ?? null, $request->user());
        \Illuminate\Support\Facades\Log::info('Admin hat Punkte vergeben', [
            'admin_id' => $request->user()->id, 'user_id' => $user->id, 'points' => (int) $data['points'],
        ]);

        return back()->with('success', number_format((int) $data['points'], 0, ',', '.').' Punkte vergeben.');
    }

    /** Eine vergebene Gutschrift zurücknehmen. Nur was ein Admin vergeben hat. */
    public function revokePoints(User $user, \App\Models\PointEntry $entry)
    {
        abort_unless($entry->user_id === $user->id && $entry->kind === \App\Services\Points\Points::ADMIN, 404);
        $entry->delete();

        return back()->with('success', 'Punkte zurückgenommen.');
    }

    /** Zone3 Ride (eigener Indoor-Trainer) je Athlet freischalten (Jan, 23.12.2026). */
    public function toggleRide(User $user)
    {
        $user->update(['ride_enabled' => ! $user->ride_enabled]);

        return back()->with('success', $user->ride_enabled ? 'Zone3 Ride freigeschaltet.' : 'Zone3 Ride ausgeblendet.');
    }

    public function resetRecommendation(User $user)
    {
        $user->runnerProfile?->update([
            'today_recommendation'        => null,
            'recommendation_date'         => null,
            'recommendation_wellbeing_id' => null,
        ]);

        return back()->with('success', 'Tagesempfehlung wurde zurückgesetzt.');
    }

    /**
     * Prüft die heutige Einheit noch einmal gegen die Tagesform, ohne dass
     * der Athlet etwas speichern muss (Jan, 04.12.2026). Derselbe Weg wie
     * das Speichern auf Heute; der Ausgang landet dort als Vorschlag.
     */
    public function recheckWellbeing(User $user)
    {
        $entry = $user->wellbeingEntries()->whereDate('date', Carbon::today())->first();
        if (! $entry) {
            return back()->with('error', 'Heute ist noch keine Tagesform eingetragen.');
        }

        if (! \App\Jobs\RecommendForWellbeingJob::start($user, $entry)) {
            return back()->with('error', 'Heute steht keine Planeinheit an, die sich prüfen ließe.');
        }

        return back()->with('success', 'Prüfung gestartet. Ein Vorschlag erscheint auf Heute, sobald sie fertig ist.');
    }

    public function triggerWeeklyReview(User $user, CoachingTextService $text)
    {
        $weekStart = Carbon::now()->startOfWeek(Carbon::MONDAY)->subWeek()->toDateString();
        $weekEnd   = Carbon::now()->startOfWeek(Carbon::MONDAY)->subDay()->toDateString();

        WeeklyReview::where('user_id', $user->id)->where('week_start', $weekStart)->delete();

        $text->withCoach($user->coach?->personality_prompt);
        $text->forUser($user->id);
        $content = $text->generateWeeklyReview($user, $weekStart, $weekEnd);

        if ($content) {
            WeeklyReview::create([
                'user_id'    => $user->id,
                'week_start' => $weekStart,
                'content'    => $content,
            ]);
            return back()->with('success', 'Weekly Review für KW ' . Carbon::parse($weekStart)->weekOfYear . ' wurde generiert.');
        }

        return back()->with('error', 'Weekly Review konnte nicht generiert werden (keine Trainingsdaten vorhanden).');
    }

    public function recalculateThreshold(User $user)
    {
        $activities = $user->activities()
            ->paceRuns()
            ->where('average_speed', '>', 0)
            ->where('distance', '>', 0)
            ->count();

        if ($activities === 0) {
            return back()->with('error', 'Keine Lauf-Aktivitäten vorhanden.');
        }

        $profile = RunnerProfile::firstOrCreate(
            ['user_id' => $user->id],
            ['has_completed_setup' => false]
        );
        $profile->threshold_pace_calculating = true;
        $profile->save();

        CalculateThresholdPaceJob::dispatch($user->id);

        return back()->with('success', 'Schwellenpace-Berechnung wurde gestartet.');
    }

    public function resetPassword(User $user)
    {
        try {
            $status = Password::sendResetLink(['email' => $user->email]);

            if ($status === Password::RESET_LINK_SENT) {
                return back()->with('success', 'Passwort-Reset-E-Mail wurde an ' . $user->email . ' gesendet.');
            }

            return back()->with('error', 'Konnte keinen Reset-Link senden: ' . __($status));
        } catch (\Exception $e) {
            return back()->with('error', 'Mail-Fehler: ' . $e->getMessage());
        }
    }

    public function updateAiLimit(Request $request, User $user)
    {
        $data = $request->validate([
            'ai_daily_limit'      => 'required|integer|min:0|max:500',
            // Leer = Vorgabe aus der Umgebung, 0 = unbegrenzt.
            'ai_daily_budget_eur' => 'nullable|numeric|min:0|max:20',
        ]);
        $user->update([
            'ai_daily_limit'      => $data['ai_daily_limit'],
            'ai_daily_budget_eur' => $data['ai_daily_budget_eur'] ?? null,
        ]);

        $budget = $user->ai_daily_budget_eur === null
            ? 'Vorgabe'
            : ((float) $user->ai_daily_budget_eur > 0 ? number_format((float) $user->ai_daily_budget_eur, 2, ',', '.') . ' €' : 'unbegrenzt');

        return back()->with('success', "KI-Tageslimit: {$data['ai_daily_limit']} Anfragen, Budget {$budget}.");
    }

    public function destroy(User $user)
    {
        if ($user->id === auth()->id()) {
            return back()->with('error', 'Du kannst dein eigenes Konto nicht löschen.');
        }

        // Wie beim eigenen Löschen: erst bei den Anbietern abmelden. Vorher
        // gingen hier nur die Tokens weg, und Zone3 blieb dort verbunden.
        app(\App\Services\Account\ConnectedServices::class)->disconnectAll($user);

        $user->deletionContext = ['by' => AccountDeletion::BY_ADMIN, 'admin_id' => auth()->id()];
        $user->delete();

        return redirect()->route('admin.users.index')->with('success', 'Nutzer gelöscht.');
    }
}
