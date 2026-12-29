<?php

namespace App\Http\Controllers\Diagnose;

use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\AiLog;
use App\Models\CoachMessage;
use App\Models\ContactMessage;
use App\Models\GarminDailyMetric;
use App\Models\LiveActivity;
use App\Models\PlanRevision;
use App\Models\SessionRecommendation;
use App\Models\SupportTicket;
use App\Models\TrainingSession;
use App\Models\User;
use App\Models\WellbeingEntry;
use App\Services\LiveActivity\LiveActivityService;
use App\Services\LogReader;
use App\Services\Observability\Watchdog;
use App\Services\Readiness\ReadinessService;
use App\Services\TrainingLoadService;
use App\Services\SystemHealth;
use App\Services\Widget\WidgetPayload;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lesender Diagnose-Zugang für Claude (Jan, 14.11.2026: „Ein Diagnose-
 * Endpunkt für dich wäre nice“). Feste Berichte statt freier Abfragen,
 * nur GET, kein Modellaufruf, keine Schreibzugriffe. Bewusst nie drin:
 * E-Mail, Passwörter, Tokens jeder Art (Strava, Garmin, Push, Widget,
 * Kalender) — nur Vornamen und IDs.
 */
class DiagnoseController extends Controller
{
    public function system(SystemHealth $health, Watchdog $watchdog): JsonResponse
    {
        // Die Systemseite im Admin zeigt volle Namen; hier gelten nur
        // Vornamen, wie in allen anderen Berichten.
        return response()->json(self::firstNamesOnly([
            'now'            => now()->toIso8601String(),
            'summary'        => $health->summary(),
            'queues'         => $health->queues(),
            'failed_jobs'    => $health->failedJobs(),
            'plan_health'    => $health->planHealth(),
            'environment'    => $health->environment(),
            'watchdog'       => $watchdog->findings(),
            'live_activities'=> $health->liveActivities(),
            'strava_webhook' => $health->webhookHits(),
            // Coach Stufe 4 über alle Konten: lief der Sonntag, kam montags ein Vorschlag?
            'coach_learning' => self::coachLearning(),
        ]));
    }

    /** Jeden vollen Namen eines Kontos im Bericht durch den Vornamen ersetzen. */
    private static function firstNamesOnly(array $report): array
    {
        $names = User::query()->whereNotNull('name')->get()
            ->mapWithKeys(fn (User $u) => [(string) $u->name => self::firstName($u)])
            ->filter(fn ($first, $full) => $first !== $full)
            ->all();

        if ($names === []) {
            return $report;
        }

        array_walk_recursive($report, function (&$value) use ($names) {
            if (is_string($value) && isset($names[$value])) {
                $value = $names[$value];
            }
        });

        return $report;
    }

    public function logs(Request $request, LogReader $reader): JsonResponse
    {
        return response()->json($reader->tail(
            search: $request->string('q')->toString() ?: null,
            level: $request->string('level')->toString() ?: null,
            limit: min(500, max(1, $request->integer('limit', 100))),
        ));
    }

    public function users(): JsonResponse
    {
        return response()->json(User::query()->orderBy('id')->get()->map(fn (User $u) => [
            'id'              => $u->id,
            'first_name'      => self::firstName($u),
            'is_admin'        => (bool) $u->is_admin,
            'waitlisted'      => (bool) $u->waitlisted_at,
            'activity_source' => $u->activitySource(),
            'active_plan_id'  => $u->activeTrainingPlan?->id,
            'last_activity'   => $u->activities()->max('start_date'),
            'created_at'      => $u->created_at?->toDateString(),
        ]));
    }

    public function user(Request $request, User $user, WidgetPayload $widget, LiveActivityService $live): JsonResponse
    {
        $day  = CarbonImmutable::parse($request->string('day')->toString() ?: 'today')->startOfDay();
        $from = $day->subDays(max(0, min(60, $request->integer('back', 3))));
        $to   = $day->addDays(max(0, min(60, $request->integer('ahead', 7))));
        $full = $request->boolean('full');

        $profile = $user->runnerProfile;
        $plan    = $user->activeTrainingPlan;

        $sessions = TrainingSession::query()
            ->where('user_id', $user->id)
            ->whereDate('planned_date', '>=', $from->toDateString())
            ->whereDate('planned_date', '<=', $to->toDateString())
            ->orderBy('planned_date')->orderBy('sort_order')
            ->get()
            ->map(fn (TrainingSession $s) => [
                'id'          => $s->id,
                'date'        => CarbonImmutable::parse($s->planned_date)->toDateString(),
                'plan_id'     => $s->training_plan_id,
                'type'        => $s->type,
                'sport_type'  => $s->sport_type,
                'title'       => $s->title,
                'day_part'    => $s->day_part,
                'status'      => $s->status,
                'pinned'      => (bool) $s->pinned_at,
                'variant'     => $s->workout_variant,
                'distance_km' => $s->distance_km,
                'duration_min'=> $s->duration_min,
                'pace_target' => $s->pace_target,
                'zone'        => $s->zone,
                'activity_id' => $s->activity_id,
                'steps'       => $full ? $s->steps : (is_array($s->steps) ? count($s->steps) . ' Abschnitte' : null),
            ]);

        return response()->json([
            'user' => ['id' => $user->id, 'first_name' => self::firstName($user)],
            'day'  => $day->toDateString(),
            'profile' => $profile ? [
                'vdot'                  => $profile->vdotInfo(),
                'threshold_speed'       => $profile->threshold_speed,
                // Der VDOT, auf dem die geplanten Läufe stehen (PaceRefresh).
                'paces_vdot'            => $profile->paces_vdot,
                'training_model'        => $profile->trainingModelOn($day),
                'weekly_availability'   => $profile->weekly_availability,
                'training_paused_from'  => $profile->training_paused_from,
                'training_paused_until' => $profile->training_paused_until,
                'recommendation_date'   => $profile->recommendation_date,
                'today_recommendation'  => is_string($profile->today_recommendation) ? json_decode($profile->today_recommendation, true) : $profile->today_recommendation,
            ] : null,
            'plan' => $plan ? [
                'id'                     => $plan->id,
                'event_id'               => $plan->event_id,
                'event'                  => $plan->event?->only(['name', 'goal_type', 'event_date', 'race_distance', 'target_time', 'plan_start_date']),
                'availability_overrides' => $plan->availability_overrides,
                // Vorgemerkt zur Neuberechnung, seit wann, und ob gerade gerechnet wird.
                'needs_plan_update'      => (bool) $plan->needs_plan_update,
                'needs_plan_update_at'   => $plan->needs_plan_update_at?->toIso8601String(),
                'updating'               => \App\Jobs\RegeneratePlanJob::isUpdating($user->id),
                'generating_at'          => $plan->plan_generating_at ?? null,
                // Die gespeicherte Wochenvorschau (erster Stand, aktueller Stand, Sonntag).
                'week_preview'           => $plan->event?->week_preview,
            ] : null,
            'sessions'        => $sessions,
            'widget_items'    => $widget->itemsOn($user, $day),
            'suggestion'      => $widget->suggestionFor($user, $day),
            // Der Coach-Satz auf Heute, mit derselben Woche wie die Dashboard-Route.
            'coach_line'      => $day->isToday() ? $this->coachLine($user, $plan) : null,
            'live_activity'   => [
                'state'   => $live->state($user, $day),
                'start_at'=> $live->startAt($user, $day)->toIso8601String(),
                'rows'    => LiveActivity::where('user_id', $user->id)->latest('id')->limit(5)->get()
                    ->map->only(['activity_id', 'day', 'ended_at', 'last_event', 'last_result', 'last_push_at', 'created_at']),
            ],
            'wellbeing' => WellbeingEntry::where('user_id', $user->id)
                ->whereDate('date', '>=', $day->subDays(7)->toDateString())->orderBy('date')->get()
                ->map->only(['date', 'energy_level', 'mood', 'sleep_quality', 'muscle_soreness', 'stress_level', 'is_sick', 'notes']),
            // Readiness mit ihren Teilen und die Werte der Uhr dahinter —
            // ohne sie lässt sich der Wert nicht gegen Garmins nachrechnen.
            'readiness' => app(ReadinessService::class)->forDay($user, $day),
            'readiness_morning' => app(ReadinessService::class)->morning($user, $day)['score'] ?? null,
            'load'      => $day->isToday() ? app(TrainingLoadService::class)->calculate($user->id, withoutStrava: true) : null,
            'health'    => GarminDailyMetric::where('user_id', $user->id)
                ->whereDate('date', '>=', $day->subDays(14)->toDateString())
                ->whereDate('date', '<=', $day->toDateString())->orderBy('date')->get()
                ->map(fn ($m) => [
                    'date' => $m->date?->toDateString(), 'source' => $m->source, 'hrv' => $m->hrv,
                    'resting_hr' => $m->resting_hr, 'sleep_hours' => $m->sleep_hours, 'sleep_score' => $m->sleep_score,
                    'body_battery_low' => $m->body_battery_low, 'body_battery_high' => $m->body_battery_high,
                    'body_battery_now' => $m->body_battery_now, 'body_battery_at' => $m->body_battery_at?->toIso8601String(),
                    'stress_avg' => $m->stress_avg, 'recovery_score' => $m->recovery_score, 'recharge_status' => $m->recharge_status,
                ]),
            // Wann Garmin Erholungswerte schickt — sagt, wie oft die
            // Readiness über den Tag neue Werte bekommt. Ohne Inhalt.
            'garmin_pushes' => \App\Models\GarminWebhookEvent::where('user_id', $user->id)
                ->where('created_at', '>=', $day->subDay())
                ->where('created_at', '<', $day->addDay())
                ->latest('id')->limit(80)->get(['type', 'outcome', 'note', 'created_at'])
                ->map(fn ($e) => ['at' => $e->created_at?->toIso8601String(), 'type' => $e->type, 'outcome' => $e->outcome, 'note' => $e->note]),
            'recommendations' => SessionRecommendation::where('user_id', $user->id)->latest('id')->limit(5)->get()
                ->map->only(['id', 'training_session_id', 'source', 'status', 'reason', 'before', 'after', 'created_at']),
            'coach_messages' => CoachMessage::where('user_id', $user->id)->latest('id')->limit(min(50, $request->integer('messages', 12)))->get()
                ->reverse()->values()
                ->map(fn ($m) => ['id' => $m->id, 'at' => $m->created_at?->toIso8601String(), 'role' => $m->role, 'channel' => $m->channel, 'kind' => $m->kind, 'content' => $m->content, 'actions' => collect($m->actions ?? [])->map(fn ($a) => in_array($a['type'] ?? null, ['memory', 'memory_forgotten'], true) ? array_diff_key($a, ['label' => 1]) : $a)->all()]),
            // Gedächtnis: nur die Anzahl je Art, keine Texte (Jan, 30.11.2026).
            'coach_memory' => \App\Services\Coach\CoachMemory::counts($user),
            'coach_turns' => \App\Models\CoachTurn::where('user_id', $user->id)->latest('id')->limit(10)->get()
                ->map->only(['id', 'question_id', 'reply_id', 'channel', 'engine', 'steps', 'tools', 'changes', 'nudges', 'flagged', 'fallback', 'cost_eur', 'duration_ms', 'created_at']),
            // Wochenrückblick, Einstellungsvorschläge, Aufräumen — nur Zahlen und Daten, kein Text.
            'coach_learning' => self::coachLearning($user),
            // Freunde: was die Zahl am Freunde-Knopf zählt, nur Arten, Zahlen und Daten, keine Texte (Jan, 19.12.2026).
            'friends' => self::friends($user),
            'plan_revisions' => PlanRevision::where('user_id', $user->id)->latest('id')->limit(5)->get()
                ->map->only(['id', 'triggered_by', 'corrections', 'created_at']),
            'ai_logs' => AiLog::where('user_id', $user->id)->latest('id')->limit(min(50, $request->integer('ai', 10)))->get()
                ->map(fn ($l) => array_filter([
                    'id'        => $l->id,
                    'at'        => $l->created_at?->toIso8601String(),
                    'call_type' => $l->call_type,
                    'model'     => $l->model,
                    'status'    => $l->status ?? null,
                    'cost_eur'  => $l->cost_eur ?? null,
                    'prompt'    => $full ? ($l->full_prompt ?? null) : null,
                    'response'  => $full ? ($l->full_response ?? null) : null,
                ], fn ($v) => $v !== null)),
        ]);
    }

    /**
     * Eine Aktivität so, wie Soll/Ist sie sieht: Summen, Runden, Lücken in den
     * Messpunkten (Pausen) und der Abgleich mit der verknüpften Einheit. Keine
     * GPS-Punkte, keine Linie.
     */
    public function activity(Activity $activity): JsonResponse
    {
        $session = TrainingSession::where('activity_id', $activity->id)->where('user_id', $activity->user_id)->first();
        $data    = $activity->stream?->data;
        $t       = $data['t'] ?? [];

        $gaps = [];
        for ($i = 1; $i < count($t); $i++) {
            if ($t[$i] - $t[$i - 1] > \App\Services\Run\WorkoutExecution::PAUSE_GAP_SECONDS) {
                $gaps[] = ['at' => $t[$i - 1], 'seconds' => $t[$i] - $t[$i - 1]];
            }
        }

        return response()->json([
            'id'          => $activity->id,
            'user'        => ['id' => $activity->user_id, 'first_name' => $activity->user ? self::firstName($activity->user) : null],
            'source'      => $activity->source,
            'device'      => $activity->device_name,
            'type'        => $activity->type,
            'name'        => $activity->name,
            'start_date'  => (string) $activity->start_date,
            'distance'    => $activity->distance,
            'moving_time' => $activity->moving_time,
            'elapsed_time'=> $activity->elapsed_time,
            'laps'        => array_map(fn ($l) => array_intersect_key((array) $l, array_flip(['index', 'elapsed_time', 'moving_time', 'distance', 'average_heartrate'])), is_array($activity->laps) ? array_values($activity->laps) : []),
            'stream'      => $data ? [
                'source'   => $activity->stream->source,
                'points'   => count($t),
                'duration' => $t ? end($t) : null,
                'gaps'     => $gaps,
            ] : null,
            'session'     => $session ? ['id' => $session->id, 'title' => $session->title, 'variant' => $session->workout_variant, 'unplanned' => (bool) $session->was_unplanned] : null,
            'execution'   => $session && ! $session->was_unplanned
                ? app(\App\Services\Run\WorkoutExecution::class)->compare($session->steps, $activity, $activity->user?->runnerProfile?->pace_zones, $data)
                : null,
        ]);
    }

    /**
     * Schattenbetrieb der gerechneten Schwelle: je Konto Modell, Rechnung,
     * Bestzeiten, Uhr und Rennen nebeneinander (Paket 3 der Plattform-Analyse).
     */
    public function thresholds(Request $request, \App\Services\Run\ThresholdComparison $comparison): JsonResponse
    {
        // `days` nur zum Vergleichen: wie weit zurück die Läufe zählen.
        $days = max(14, min(365, $request->integer('days', \App\Services\Run\ThresholdEstimate::WINDOW_DAYS)));

        // `at`: die Rechnung, wie sie am Morgen dieses Tages ausgesehen hätte
        // (für den Vergleich mit einem Rennen an dem Tag).
        $at = $request->filled('at') ? CarbonImmutable::parse($request->string('at')->toString())->startOfDay() : CarbonImmutable::now();

        return response()->json(['now' => now()->toIso8601String(), 'at' => $at->toIso8601String(), 'window_days' => $days, 'rows' => $comparison->rows($at, $days)]);
    }

    /**
     * Offene Nachrichten aus Hilfe & Feedback und dem Kontaktformular, für den
     * Support-Agenten (Jan, 29.12.2026: „1. Empfehlung 2. nur offene“). Text,
     * Vorname, Konto-ID, Datum, Stand; nie E-Mail, nie Nachname.
     */
    public function postfach(): JsonResponse
    {
        $tickets = SupportTicket::query()
            ->whereIn('status', ['open', 'in_progress'])
            ->with(['user', 'replies'])
            ->orderBy('created_at')
            ->limit(100)
            ->get()
            ->map(fn (SupportTicket $t) => [
                'id'         => $t->id,
                'user'       => ['id' => $t->user_id, 'first_name' => $t->user ? self::firstName($t->user) : null],
                'type'       => $t->type,
                'status'     => $t->status,
                'subject'    => self::masked($t->subject),
                'text'       => self::masked($t->description),
                'created_at' => $t->created_at?->toIso8601String(),
                'answered'   => (bool) $t->replies->last()?->is_admin,
                'replies'    => $t->replies->map(fn ($r) => [
                    'from'       => $r->is_admin ? 'zone3' : 'athlet',
                    'text'       => self::masked($r->message),
                    'created_at' => $r->created_at?->toIso8601String(),
                ])->values(),
            ])->values();

        $contact = ContactMessage::query()
            ->whereNull('handled_at')
            ->with('user')
            ->orderBy('created_at')
            ->limit(100)
            ->get()
            ->map(fn (ContactMessage $m) => [
                'id'         => $m->id,
                'user'       => $m->user_id ? ['id' => $m->user_id, 'first_name' => $m->user ? self::firstName($m->user) : null] : null,
                'first_name' => self::contactFirstName($m->name),
                'text'       => self::masked($m->message),
                'created_at' => $m->created_at?->toIso8601String(),
            ])->values();

        return response()->json(['now' => now()->toIso8601String(), 'tickets' => $tickets, 'contact' => $contact]);
    }

    /** Vorname aus dem eingetippten Namen; „Beispiel, Hans“ gibt Hans. */
    private static function contactFirstName(?string $name): ?string
    {
        $name = trim((string) $name);
        if (str_contains($name, ',')) {
            $name = trim(substr($name, strpos($name, ',') + 1));
        }

        return self::masked(strtok($name, ' ') ?: null);
    }

    /** E-Mail-Adressen im Freitext (Signaturen) bleiben draußen. */
    private static function masked(?string $text): ?string
    {
        return $text === null ? null : preg_replace('/[^\s@<>()]+@[^\s@<>()]+\.[^\s@<>()]+/u', '[E-Mail]', $text);
    }

    private static function firstName(User $u): string
    {
        return strtok((string) $u->name, ' ') ?: '—';
    }

    /** Der Coach-Satz von Heute, aus derselben Woche wie das Dashboard (`TrainingWeek`). */
    private function coachLine(User $user, $plan): ?string
    {
        $week   = app(\App\Services\Plan\TrainingWeek::class)->week($user, \Carbon\CarbonImmutable::today());
        $extras = app(\App\Services\Today\TodayExtras::class);

        return $extras->coachLine($user, $week, $extras->raceCard($user));
    }

    /**
     * Coach Stufe 4 in Zahlen (Jan, 07.12.2026): Wochenrückblicke,
     * Einstellungsvorschläge und das Aufräumen des Gedächtnisses. Bewusst
     * ohne Text — kein Rückblick, kein Gedächtniseintrag, keine Frage.
     * Ohne Konto: die letzten sieben Tage über alle Konten.
     */
    /**
     * Freunde eines Kontos für `users/{id}`: Freigabe, Zahl der Freunde, die
     * Zahl am Freunde-Knopf mit ihren Zeilen, Crews und was in den letzten
     * sieben Tagen ankam. Nur IDs, Arten, Zahlen und Zeitpunkte.
     *
     * @return array<string, mixed>
     */
    private static function friends(User $user): array
    {
        $friends = app(\App\Services\Friends\Friends::class);
        $feed    = app(\App\Services\Friends\FriendFeed::class);
        $chat    = app(\App\Services\Friends\CrewChat::class);
        $since   = now()->subDays(7);
        $news    = $user->friends_enabled ? $feed->news($user) : [];

        return [
            'enabled'    => (bool) $user->friends_enabled,
            'count'      => $friends->count($user),
            'friend_ids' => $friends->ids($user)->values(),
            'seen_at'    => $friends->settings($user)->seen_at?->toIso8601String(),
            'badge'      => (int) collect($news)->sum('count'),
            'news'       => collect($news)->map(fn ($n) => ['kind' => $n['kind'], 'count' => $n['count'], 'at' => $n['at'], 'href' => $n['href']])->all(),
            'crews'      => \App\Models\CrewMember::with('crew')->where('user_id', $user->id)->get()
                ->filter(fn ($m) => $m->crew)
                ->map(fn ($m) => [
                    'crew_id'      => $m->crew_id,
                    'status'       => $m->status,
                    'founder'      => $m->crew->isFounder($user),
                    'chat_muted'   => (bool) $m->chat_muted,
                    'chat_read_at' => $m->chat_read_at?->toIso8601String(),
                    'unread'       => $m->status === \App\Models\CrewMember::ACTIVE ? $chat->unread($m->crew, $user, $m) : 0,
                ])->values(),
            'last_7_days' => [
                'cheers_received' => \App\Models\Cheer::where('to_user_id', $user->id)->where('created_at', '>', $since)->get()
                    ->map(fn ($c) => ['from' => $c->from_user_id, 'for_date' => (string) $c->for_date, 'at' => $c->created_at?->toIso8601String()]),
                'comments_received' => \App\Models\SessionComment::whereHas('session', fn ($q) => $q->where('user_id', $user->id))
                    ->where('user_id', '!=', $user->id)->where('created_at', '>', $since)->count(),
                'reactions_received' => \App\Models\SessionReaction::whereHas('session', fn ($q) => $q->where('user_id', $user->id))
                    ->where('user_id', '!=', $user->id)->where('created_at', '>', $since)->count(),
            ],
        ];
    }

    private static function coachLearning(?User $user = null): array
    {
        $since = now()->subDays($user ? 30 : 7);
        $scope = fn ($q) => $user ? $q->where('user_id', $user->id) : $q;

        $cleaned = $scope(\App\Models\MemoryEntry::query())
            ->where('cleaned_up_at', '>=', $since)
            ->get(['user_id', 'cleaned_up_at']);

        $calls = $scope(AiLog::query())
            ->whereIn('call_type', ['weekly_review', 'memory_cleanup', 'coach_checkin'])
            ->where('created_at', '>=', $since)
            ->get(['call_type', 'status'])
            ->groupBy('call_type')
            ->map(fn ($g) => $g->countBy(fn ($l) => $l->status ?? 'ok')->all());

        if (! $user) {
            $week = \App\Models\WeeklyReview::max('week_start');

            return [
                'latest_week_start'   => $week ? CarbonImmutable::parse($week)->toDateString() : null,
                'reviews_latest_week' => $week ? \App\Models\WeeklyReview::whereDate('week_start', CarbonImmutable::parse($week)->toDateString())->count() : 0,
                'proposals_7d'        => \App\Models\SettingProposal::where('created_at', '>=', $since)->get(['status'])->countBy('status')->all(),
                'cleanup_7d'          => ['removed' => $cleaned->count(), 'users' => $cleaned->pluck('user_id')->unique()->count()],
                'ai_calls_7d'         => $calls->all(),
                'checkins_7d'         => self::checkinCounts(null, $since),
            ];
        }

        return [
            'weekly_reviews' => \App\Models\WeeklyReview::where('user_id', $user->id)->latest('week_start')->limit(6)->get()
                ->map(fn ($r) => ['week_start' => $r->week_start?->toDateString(), 'created_at' => $r->created_at?->toIso8601String()]),
            'setting_proposals' => \App\Models\SettingProposal::where('user_id', $user->id)->latest('id')->limit(5)->get()
                ->map(fn ($p) => [
                    'id' => $p->id, 'kind' => $p->kind, 'status' => $p->status,
                    'applies_from' => $p->applies_from?->toDateString(),
                    'created_at'   => $p->created_at?->toIso8601String(),
                    'responded_at' => $p->responded_at?->toIso8601String(),
                    'applied_at'   => $p->applied_at?->toIso8601String(),
                ]),
            'memory_cleanup' => [
                'last_checked_at' => $user->runnerProfile?->memory_reviewed_at?->toIso8601String(),
                'removed_30d'     => $cleaned->count(),
                'by_day'          => $cleaned->countBy(fn ($e) => $e->cleaned_up_at->toDateString())->sortKeys()->all(),
            ],
            'ai_calls_30d' => $calls->all(),
            'checkins_30d' => self::checkinCounts($user, $since),
        ];
    }

    /** Stufe 5: wie oft sich der Coach gemeldet hat, je Anlass und Ausgang — nur Zahlen. */
    private static function checkinCounts(?User $user, $since): array
    {
        return \App\Models\CoachCheckin::query()
            ->when($user, fn ($q) => $q->where('user_id', $user->id))
            ->where('created_at', '>=', $since)
            ->get(['kind', 'status'])
            ->groupBy('kind')
            ->map(fn ($g) => $g->countBy('status')->all())
            ->all();
    }

    /**
     * Antwortet der Ortssuchdienst unserem Server? Misst eine Anfrage und
     * zeigt, was die Ortssuche daraus macht. Kein Athletenbezug: nur der
     * mitgegebene Suchtext geht raus.
     */
    public function placeSearch(Request $request, \App\Services\Friends\PlaceSearch $search): JsonResponse
    {
        $base  = rtrim((string) config('services.place_search.url'), '/');
        $query = \Illuminate\Support\Str::limit((string) $request->query('q', 'Maschsee'), 80, '');
        if ($base === '') {
            return response()->json(['configured' => false]);
        }

        $started = microtime(true);
        $places  = $search->search($query, ['lat' => 52.4, 'lng' => 9.7]);

        return response()->json([
            'base'   => $base,
            'query'  => $query,
            'ms'     => (int) round((microtime(true) - $started) * 1000),
            'places' => $places,
        ]);
    }

    /**
     * Rohantwort eines lesenden COROS-Werkzeugs, um nach einer Änderung bei
     * COROS das Textformat zu sehen (18.12.2026: zwei Werkzeuge entfernt,
     * Jan: einmal testweise abrufen). Nur die Erholungswerkzeuge, die der
     * Import liest, nie Zyklusdaten und keine FIT-Dateien (Tageslimit).
     */
    public function coros(Request $request, User $user, \App\Services\Coros\CorosClient $coros): JsonResponse
    {
        $allowed = [
            'queryDailyHealthData' => ['metrics' => ['all', 'heartRate', 'stress', 'sleep', 'steps']],
            'queryEvoLab'          => ['section' => ['overview', 'recovery', 'trainingLoad']],
            'querySleepOverview'   => [],
            'querySleepHrv'        => [],
        ];

        $tool = (string) $request->query('tool');
        if (! array_key_exists($tool, $allowed)) {
            return response()->json(['error' => 'tool', 'allowed' => array_keys($allowed)], 422);
        }
        if (! $user->corosConnection) {
            return response()->json(['error' => 'keine COROS-Verbindung'], 404);
        }

        // days=0: ohne Zeitraum (queryEvoLab liefert dann die aktuellen Werte).
        $days = (int) $request->query('days', 3);
        $args = $days > 0 ? ['days' => min(7, $days)] : [];
        foreach ($allowed[$tool] as $key => $values) {
            if (in_array($request->query($key), $values, true)) {
                $args[$key] = $request->query($key);
            }
        }

        try {
            $text = $coros->callTool($user->corosConnection, $tool, $args);
        } catch (\Throwable $e) {
            return response()->json(['tool' => $tool, 'args' => $args, 'error' => $e->getMessage()]);
        }

        return response()->json(['tool' => $tool, 'args' => $args, 'text' => $text]);
    }
}
