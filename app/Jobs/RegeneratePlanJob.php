<?php

namespace App\Jobs;

use App\Models\Event;
use Carbon\CarbonImmutable;
use App\Models\TrainingPlan;
use App\Services\Plan\WeekPreview;
use App\Services\Plan\WeekAvailability;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\AI\TrainingPlanGenerator;
use App\Services\PlanContextBuilder;
use App\Services\WebPushService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Jobs\GenerateRacePredictionJob;

class RegeneratePlanJob implements ShouldQueue
{
    use Queueable;

    public int $tries   = 1;
    public int $timeout = 900; // Flex: 2 × 240 s plus ein Versuch auf Standard (240 s)

    /**
     * Warum neu gerechnet wird. Der Anlass entscheidet zweierlei: ob die
     * Sechs-Stunden-Sperre greift, und wie weit in die nahe Zukunft die
     * Neuberechnung ueberhaupt hineinreichen darf.
     *
     * Vorher gab es dafuer einen Wahrheitswert `userTriggered`, der nur die
     * Sperre umging. Jede Neuberechnung wuerfelte damit den gesamten
     * Restplan neu — auch die, die durch nichts weiter ausgeloest war, als
     * dass der Athlet getan hatte, was im Plan stand.
     */
    public const REASON_MANUAL       = 'manual';        // Knopfdruck auf der Planseite
    public const REASON_SKIP         = 'skip';          // Einheit ausgelassen
    public const REASON_AVAILABILITY = 'availability';  // Wochenabfrage beantwortet
    public const REASON_SETTINGS     = 'settings';      // Kraft, Rad oder Wochenraster im Profil geändert
    public const REASON_VOLUME_STEP  = 'volume_step';   // neue Stufe der Wochenkurve (Vorschau), zählt zu den drei am Tag
    public const REASON_WEEK_FEEL    = 'week_feel';     // Antwort auf „Wie war deine Woche?“ (Vorschau), zählt zu den drei am Tag
    public const REASON_FIRST_CHECK  = 'first_check';   // Startumfang auf „Dein Plan steht“ geändert (Vorschau), zählt nicht, kein Push
    public const REASON_WELLBEING    = 'wellbeing';     // Krankheit, Erschoepfung
    public const REASON_THRESHOLD    = 'threshold';     // Schwellenpace verschoben
    public const REASON_GAP          = 'gap';           // Planfenster laeuft aus
    public const REASON_WEEKLY       = 'weekly';       // Sonntags: die kommende Woche schreiben
    public const REASON_AUTO         = 'auto';

    /**
     * Anlaesse, die der Athlet selbst gesetzt hat. Sie umgehen die Sperre
     * und duerfen bis in den heutigen Tag hineinreichen — wer eine Einheit
     * auslaesst oder krank ist, will die Antwort darauf sofort sehen.
     */
    private const IMMEDIATE = [
        self::REASON_MANUAL,
        self::REASON_SKIP,
        self::REASON_AVAILABILITY,
        self::REASON_SETTINGS,
        self::REASON_VOLUME_STEP,
        self::REASON_WEEK_FEEL,
        self::REASON_FIRST_CHECK,
        self::REASON_WELLBEING,
        // Der Wochenschreiber ist der verabredete Zeitpunkt, an dem sich die
        // Woche aendern DARF. Wuerde er die naechsten Tage einfrieren, koennte
        // er genau die Tage nicht schreiben, um die es ihm geht.
        self::REASON_WEEKLY,
    ];

    /**
     * Wie viele Tage im Voraus unantastbar sind, wenn die Neuberechnung
     * NICHT vom Athleten ausgeloest wurde.
     *
     * Der Athlet stellt sich auf seine Einheiten ein. Ein Schwellentraining,
     * das ueber Nacht zu zwanzig lockeren Minuten wird, ist auch dann
     * aergerlich, wenn die neue Einheit fuer sich genommen sinnvoll waere.
     */
    public const FREEZE_DAYS = 3;

    /**
     * @param  string|null  $week  Montag einer Woche, die schon im Plan steht:
     *                             dann rechnet der Lauf NUR diese Woche neu
     *                             ({@see request()}, „Spätere Wochen“).
     */
    public function __construct(
        public readonly int     $userId,
        public readonly string  $reason = self::REASON_AUTO,
        public readonly ?string $week = null,
    ) {}

    /** Die Tage der einen Woche, auf die dieser Lauf beschränkt ist, sonst null. */
    private function weekRange(): ?array
    {
        if (! $this->week) {
            return null;
        }

        $monday = CarbonImmutable::parse($this->week)->startOfWeek();

        return [$monday->toDateString(), $monday->addDays(6)->toDateString()];
    }

    private function inWeek(string $date): bool
    {
        [$from, $to] = $this->weekRange();

        return $date >= $from && $date <= $to;
    }

    /** Wie der Anlass im Aenderungsverlauf heisst. */
    private function revisionLabel(): string
    {
        return match ($this->reason) {
            self::REASON_MANUAL       => 'manual',
            self::REASON_SKIP         => 'user',
            self::REASON_WELLBEING    => 'comeback',
            self::REASON_WEEKLY       => 'weekly',
            self::REASON_AVAILABILITY => 'availability',
            self::REASON_SETTINGS     => 'settings',
            self::REASON_VOLUME_STEP  => 'volume_step',
            self::REASON_WEEK_FEEL    => 'week_feel',
            self::REASON_FIRST_CHECK  => 'first_check',
            default                   => 'auto',
        };
    }

    /**
     * Den laufenden Plan zur Neuberechnung vormerken und den Job starten —
     * die eine Stelle für Auslöser aus einem Request.
     *
     * Der Job rechnet nur einen vorgemerkten Plan (`needs_plan_update`). Wer
     * ihn ohne die Vormerkung startete, startete nichts: so lief es bis
     * 05.12.2026 nach „Ziel anpassen“ in der Zielprüfung, die Zusage „der
     * Plan rechnet neu“ blieb leer.
     *
     * Die Verzögerung lässt Anfragen, die zusammengehören (das Profil
     * sichert Kraft und Rad nacheinander), vor dem Job ankommen: er liest
     * die Einstellungen erst, wenn er läuft.
     *
     * Kommt die Anfrage, während ein Job gerade rechnet, geht sie nicht
     * verloren: jede Anfrage hinterlässt eine Marke, und der laufende Job
     * lässt die Vormerkung stehen, wenn sich die Marke seit seinem Start
     * geändert hat ({@see requestedSince()}). Der Job dieser Anfrage findet
     * den Plan dann vorgemerkt und rechnet mit dem neuen Stand.
     *
     * @return bool  false ohne laufenden Plan — dann gibt es nichts zu rechnen
     */
    public static function request(int $userId, string $reason, int $delaySeconds = 0, ?string $week = null): bool
    {
        // Eine einzelne Woche ({@see weekRange()}) braucht keine Vormerkung:
        // der Lauf gilt nur ihr und lässt eine andere Vormerkung stehen.
        $flagged = $week
            ? TrainingPlan::where('user_id', $userId)->where('is_active', true)->exists()
            : TrainingPlan::where('user_id', $userId)
                ->where('is_active', true)
                ->update(['needs_plan_update' => true, 'needs_plan_update_at' => now()]);

        if (! $flagged) {
            return false;
        }

        Cache::put(self::REQUEST_KEY.$userId, (string) Str::uuid(), now()->addHours(6));
        Cache::put(self::UPDATING_KEY.$userId, true, now()->addMinutes(self::UPDATING_MINUTES));

        $job = self::dispatch($userId, $reason, $week);
        if ($delaySeconds > 0) {
            $job->delay(now()->addSeconds($delaySeconds));
        }

        return true;
    }

    /** Marke der letzten Anfrage je Athlet, {@see request()}. */
    private const REQUEST_KEY = 'plan-replan-requested:';

    /**
     * Wird der Plan dieses Athleten gerade angepasst? Gesetzt von
     * {@see request()} (der Job wartet in der Queue) und beim Start des Jobs,
     * gelöscht an seinem Ende. Läuft nach UPDATING_MINUTES von selbst ab,
     * falls der Prozess am Zeitlimit stirbt und kein Ende mehr erreicht.
     *
     * Die Planseite zeigt danach „Dein Plan wird angepasst“ — nur solange
     * wirklich gerechnet wird. Vorher stand dort bei jeder Vormerkung „Neue
     * Aktivität importiert“ mit einem Knopf, auch wenn die Vormerkung vom
     * Wochenraster kam und erst am Sonntag abgearbeitet wird (Jan, 06.12.2026).
     */
    private const UPDATING_KEY = 'plan-replan-running:';

    private const UPDATING_MINUTES = 20;

    public static function isUpdating(int $userId): bool
    {
        return (bool) Cache::get(self::UPDATING_KEY.$userId);
    }

    /**
     * Wie ist der letzte Lauf ausgegangen? `unchanged` (der Plan passte
     * schon, kein Modellaufruf), `changed` oder `failed`; null = unbekannt.
     * Die Planseite liest es nach „Plan aktualisieren“, um „Dein Plan passt
     * schon“ statt eines Neuladens zu zeigen.
     */
    private const OUTCOME_KEY = 'plan-replan-outcome:';

    public const OUTCOME_UNCHANGED = 'unchanged';
    public const OUTCOME_CHANGED   = 'changed';
    public const OUTCOME_FAILED    = 'failed';

    public static function outcome(int $userId): ?string
    {
        return Cache::get(self::OUTCOME_KEY.$userId);
    }

    public static function forgetOutcome(int $userId): void
    {
        Cache::forget(self::OUTCOME_KEY.$userId);
    }

    private function rememberOutcome(string $outcome): void
    {
        Cache::put(self::OUTCOME_KEY.$this->userId, $outcome, now()->addMinutes(30));
    }

    /**
     * Kam seit dem Start dieses Jobs eine weitere Anfrage?
     *
     * Der Job liest Profil und Verfügbarkeit am Anfang und fragt dann bis zu
     * einer Minute das Modell. Wer in dieser Zeit im Profil das Rad
     * dazunimmt, merkt den alten Plan vor — der Job schrieb danach den neuen
     * Plan ohne Vormerkung, und der Job der zweiten Anfrage fand nichts zu
     * rechnen: die Änderung kam erst am Sonntag an.
     */
    private function requestedSince(?string $seenAtStart): bool
    {
        return Cache::get(self::REQUEST_KEY.$this->userId) !== $seenAtStart;
    }

    private function isImmediate(): bool
    {
        return in_array($this->reason, self::IMMEDIATE, true);
    }

    /**
     * Bis zu welchem Tag bleiben geplante Einheiten unangetastet?
     * Null heisst: nichts ist eingefroren.
     */
    private function frozenThrough(): ?string
    {
        // Eine Einstellung im Profil (Kraft, Rad, Wochenraster) gilt ab morgen: die Einheit
        // von heute steht vielleicht schon auf der Uhr, und wer Kraft
        // dazunimmt, hat keinen anderen Lauf für heute bestellt. Ein Tag mit
        // neuem Slot wird als ganzer neu geschrieben.
        if (in_array($this->reason, [self::REASON_SETTINGS, self::REASON_VOLUME_STEP, self::REASON_WEEK_FEEL, self::REASON_FIRST_CHECK], true)) {
            return now()->toDateString();
        }

        return $this->isImmediate()
            ? null
            : now()->addDays(self::FREEZE_DAYS)->toDateString();
    }

    public function handle(
        TrainingPlanGenerator $planner,
        WebPushService $webPush,
        PlanContextBuilder $contextBuilder,
    ): void
    {
        $requestAtStart = Cache::get(self::REQUEST_KEY.$this->userId);
        Cache::put(self::UPDATING_KEY.$this->userId, true, now()->addMinutes(self::UPDATING_MINUTES));

        try {
            $this->run($planner, $webPush, $contextBuilder);
        } finally {
            // Kam während des Laufs eine weitere Anfrage, wartet ihr Job
            // schon in der Queue: dann bleibt die Anzeige stehen.
            if (! $this->requestedSince($requestAtStart)) {
                Cache::forget(self::UPDATING_KEY.$this->userId);
            }
        }
    }

    private function run(
        TrainingPlanGenerator $planner,
        WebPushService $webPush,
        PlanContextBuilder $contextBuilder,
    ): void
    {
        $user = User::find($this->userId);
        if (! $user) return;

        $plan = TrainingPlan::where('user_id', $this->userId)
            ->where('is_active', true)
            ->when(! $this->week, fn ($q) => $q->where('needs_plan_update', true))
            ->first();

        if (! $plan) return;

        // Ein Lauf für eine Woche lässt die Vormerkung, wie er sie fand.
        $flagBefore = (bool) $plan->needs_plan_update;

        // Vor dem Lesen von Profil und Verfügbarkeit: was danach angefragt
        // wird, hat dieser Lauf nicht mehr gesehen.
        $requestSeen = Cache::get(self::REQUEST_KEY.$this->userId);

        // Debounce: skip if plan was regenerated less than 6 hours ago (batches Strava-sync triggers)
        // User-triggered actions (skip/complete) bypass this debounce for immediate response
        if (! $this->isImmediate() && $plan->created_at->gt(now()->subHours(6))) {
            Log::info('RegeneratePlanJob: plan recently created, skipping', ['plan_id' => $plan->id]);
            $plan->update(['needs_plan_update' => false]);
            return;
        }

        $event = $plan->event;
        if (! $event || $event->days_until < 0) {
            if (! $this->week) {
                $plan->update(['needs_plan_update' => false]);
            }
            return;
        }

        // ── Kontext ─────────────────────────────────────────────────────────────
        // Derselbe Aufbau wie bei der Erstgenerierung. Vorher lagen hier
        // ~150 kopierte Zeilen, die bereits auseinandergelaufen waren.
        $context  = $contextBuilder->build(
            $user, $event, $plan->availability_overrides ?? [],
            $this->week ? CarbonImmutable::parse($this->weekRange()[1]) : null,
        );
        $skeleton = $context->skeleton;

        // Muss vor dem Löschen der alten Pläne feststehen.
        $oldPlanIds        = TrainingPlan::where('event_id', $event->id)->where('user_id', $user->id)->pluck('id');
        // Auch „verpasst“: sonst hinge die Einheit an einem gelöschten Plan.
        $preservedSessions = TrainingSession::whereIn('training_plan_id', $oldPlanIds)
            ->whereIn('status', TrainingSession::SETTLED)
            ->get();

        // Der Stand vor der Neuberechnung — Grundlage für den Änderungsverlauf.
        // Gleich unten werden diese Einheiten gelöscht.
        $sessionsBefore = TrainingSession::whereIn('training_plan_id', $oldPlanIds)
            ->where('status', 'planned')
            ->get();

        // ── Was muss ueberhaupt neu geschrieben werden? ─────────────────────
        //
        // Das Geruest ist deterministisch. Traegt ein Tag denselben Slot wie
        // vorher und steht dort bereits eine Einheit, gibt es nichts neu zu
        // erfinden — und genau dieses Neu-Erfinden war der Grund, warum
        // derselbe Donnerstag nach jeder Neuberechnung anders aussah.
        //
        // Eingefrorene Tage zaehlen immer als erhalten: sie sollen sich
        // nicht aendern, also darf das Modell sie auch nicht neu schreiben.
        $frozenThrough = $this->frozenThrough();

        $delta = app(\App\Services\PlanDeltaService::class)->split(
            $skeleton, $sessionsBefore, $context->comebackMark(),
            $context->volumeMark(), CarbonImmutable::today()->startOfWeek()->addWeek()->toDateString(),
            fn (string $date) => $context->weekFeelMark($date),
            fn (string $date) => $context->startMark($date),
        );

        $keptDates = collect($delta['keep'])
            ->merge($frozenThrough
                ? $sessionsBefore->filter(fn ($s) => $s->planned_date->format('Y-m-d') <= $frozenThrough)
                    ->map(fn ($s) => $s->planned_date->format('Y-m-d'))
                : [])
            ->unique()
            ->values();

        // Nur eine Woche: alles außerhalb bleibt, wie es ist — auch ein Tag,
        // den das Gerüst dort anders sähe. Das schreibt der nächste
        // gewöhnliche Lauf.
        if ($this->week) {
            $keptDates = $keptDates
                ->merge($sessionsBefore->map(fn ($s) => $s->planned_date->format('Y-m-d'))
                    ->reject(fn ($d) => $this->inWeek($d)))
                ->unique()
                ->values();

            foreach (array_keys($skeleton['days'] ?? []) as $date) {
                if (! $this->inWeek($date)) {
                    $skeleton['days'][$date]['kept'] = true;
                }
            }
        }

        $staleDates = collect($delta['stale'])
            ->reject(fn ($d) => $keptDates->contains($d))
            ->when($this->week, fn ($c) => $c->filter(fn ($d) => $this->inWeek($d)))
            ->values();

        // Nichts zu tun. Der Aufruf beim Modell entfaellt vollstaendig —
        // frueher lief er auch dann, wenn das Ergebnis dasselbe sein musste.
        if ($staleDates->isEmpty()) {
            Log::info('RegeneratePlanJob: nichts zu aendern', [
                'user_id' => $this->userId,
                'reason'  => $this->reason,
                'kept'    => $keptDates->count(),
            ]);
            $plan->update(['needs_plan_update' => $this->week ? $flagBefore : $this->requestedSince($requestSeen)]);
            // Der Plan passt schon zum Stand der Krankheit.
            \App\Models\RunnerProfile::where('user_id', $user->id)
                ->update(['plan_comeback_key' => $context->comeback['key'] ?? null]);
            $this->rememberOutcome(self::OUTCOME_UNCHANGED);
            return;
        }

        // Die erhaltenen Tage aus dem Geruest nehmen und dem Modell als
        // Kontext nennen. Beides zusammen sorgt dafuer, dass es sie nicht
        // zurueckgibt und die offenen Tage trotzdem dazu passend fuellt.
        $keptSessions = [];
        foreach ($keptDates as $date) {
            if (isset($skeleton['days'][$date])) {
                $skeleton['days'][$date]['kept'] = true;
            }

            foreach ($sessionsBefore->filter(fn ($s) => $s->planned_date->format('Y-m-d') === $date) as $kept) {
                $keptSessions[] = [
                    'date'         => $date,
                    'type'         => $kept->type,
                    'title'        => $kept->titleWithDayPart(),
                    'distance_km'  => $kept->distance_km,
                    'duration_min' => $kept->duration_min,
                ];
            }
        }

        $context = $context->with(skeleton: $skeleton, keptSessions: $keptSessions);

        Log::info('RegeneratePlanJob: Teil-Neuberechnung', [
            'user_id' => $this->userId,
            'reason'  => $this->reason,
            'stale'   => $staleDates->count(),
            'kept'    => $keptDates->count(),
        ]);

        // Nur ein echter Modellaufruf zählt zu den drei am Tag.
        // Dazu die neue Stufe der Wochenkurve und die Wochenantwort.
        if (in_array($this->reason, [self::REASON_MANUAL, self::REASON_VOLUME_STEP, self::REASON_WEEK_FEEL], true)) {
            \App\Services\Plan\ManualReplan::count($this->userId);
        }

        // ── Call OpenAI ─────────────────────────────────────────────────────────
        $planner->withCoach($user->coach?->personality_prompt)->forUser($user->id);
        try {
            $aiSessions = $planner->generateEventTrainingPlan($context);
        } catch (\Throwable $e) {
            Log::error('RegeneratePlanJob: OpenAI error', ['error' => $e->getMessage(), 'user_id' => $this->userId]);
            $this->rememberOutcome(self::OUTCOME_FAILED);
            return;
        }

        if (! $aiSessions) {
            Log::warning('RegeneratePlanJob: no sessions returned', ['user_id' => $this->userId]);
            $this->rememberOutcome(self::OUTCOME_FAILED);
            return;
        }

        $eventDateStr = $event->event_date->format('Y-m-d');

        $checked    = app(\App\Services\TrainingPlanValidator::class)
            ->validate($aiSessions, $skeleton, $eventDateStr);
        $aiSessions = $checked['sessions'];

        if ($checked['report']) {
            Log::info('Plan validator corrected the AI output', [
                'user_id'     => $this->userId,
                'corrections' => $checked['report'],
            ]);
        }

        // ── Replace plan in DB ──────────────────────────────────────────────────
        //
        // Alles oder nichts (seit 04.12.2026). Vorher lief die Schreibphase
        // ohne Transaktion: brach sie zwischen „alten Plan löschen" und
        // „Einheiten an den neuen hängen" ab, stand der Athlet ohne Plan da,
        // und seine erledigten Einheiten hingen an keiner Plan-ID mehr.
        DB::beginTransaction();
        try {
            // $oldPlanIds already computed above (before AI call)
            // Tagesausnahmen hängen am Plan und zogen bis 08.12.2026 nicht
            // mit: die Sonntagsantwort, ein Ruhetag vom Coach, ein abgesagter
            // Laufclub waren nach dem nächsten Neubau weg. Frisch gelesen,
            // damit eine Eingabe während des Modellaufrufs bleibt.
            $carriedOverrides = WeekAvailability::carryOver($oldPlanIds);
            // Was der Athlet selbst gesetzt hat, ueberlebt die Neuberechnung.
            // Ohne diese Ausnahme verschwand ein im Chat bestellter Longrun
            // beim naechsten Durchlauf still wieder.
            // Geloescht wird nur, was tatsaechlich neu geschrieben wird.
            // Erhaltene Tage (unveraendertes Geruest oder eingefroren) und
            // vom Athleten gesetzte Einheiten bleiben stehen.
            TrainingSession::whereIn('training_plan_id', $oldPlanIds)
                ->where('status', 'planned')
                ->whereNull('pinned_at')
                // Über DATE(): SQLite (Tests) speichert „2026-12-06 00:00:00“,
                // ein Vergleich mit dem bloßen Datum traf dort nichts, und
                // die alte Einheit blieb im Test neben der neuen stehen.
                ->whereIn(DB::raw('DATE(planned_date)'), $staleDates->all())
                ->delete();
            TrainingPlan::where('event_id', $event->id)->where('user_id', $user->id)->delete();

            $newPlan = TrainingPlan::create([
                'user_id'  => $user->id,
                'event_id' => $event->id,
                'sessions' => $aiSessions,
                'availability_overrides' => $carriedOverrides,
                'context'  => [
                    'activities_used'    => count($context->recentActivities),
                    'wellbeing_entries'  => count($context->wellbeing),
                    'has_runner_profile' => $context->profile !== null,
                    'used_garmin'        => $context->garminText !== null,
                    'weekly_pattern'     => collect($skeleton['weeks'])->map(fn ($w) => $w['planned'])->all(),
                    'corrections'        => $checked['report'],
                    'days_until_event'   => $event->days_until,
                    'auto_regenerated'   => true,
                ],
            ]);

            DB::table('training_plans')
                ->where('id', $newPlan->id)
                ->update($this->week && $flagBefore
                    ? ['is_active' => true, 'needs_plan_update' => true, 'needs_plan_update_at' => $plan->needs_plan_update_at ?? now()]
                    : ['is_active' => true, 'needs_plan_update' => false, 'needs_plan_update_at' => null]);

            // Der alte Plan ist geloescht; die gesetzten Einheiten haengen
            // sonst an einer Plan-ID, die es nicht mehr gibt — die Planseite
            // laedt ausschliesslich Einheiten des aktiven Plans und haette
            // sie damit nicht mehr gezeigt.
            TrainingSession::where('user_id', $user->id)
                ->where('event_id', $event->id)
                ->where('status', 'planned')
                ->update(['training_plan_id' => $newPlan->id]);

            // Fuer dieses Event steht jetzt ein frischer Plan. Ein noch
            // gesetzter Erstellungs-Schalter kann nur von einem Lauf stammen,
            // der nicht mehr kommt — die Planseite zeigte sonst weiter
            // "analysiert deine Daten", obwohl der Plan daneben liegt.
            if ($event->plan_generating) {
                $event->update([
                    'plan_generating'    => false,
                    'plan_generating_at' => null,
                    'plan_error'         => null,
                ]);
            }

            // Erhaltene Einheiten blockieren ihren Tag nur für die eigene
            // Sorte — sonst fiele an einem Doppel-Tag die Krafteinheit weg,
            // sobald der Lauf importiert wurde.
            $extraTypes = ['strength', 'core', 'mobility'];

            $preservedRunDates = $preservedSessions
                ->reject(fn ($s) => in_array($s->type, $extraTypes, true))
                ->pluck('planned_date')->map(fn ($d) => $d->format('Y-m-d'))
                ->unique()->flip()->toArray();

            $preservedExtraDates = $preservedSessions
                ->filter(fn ($s) => in_array($s->type, $extraTypes, true))
                ->pluck('planned_date')->map(fn ($d) => $d->format('Y-m-d'))
                ->unique()->flip()->toArray();

            foreach ($preservedSessions as $session) {
                $session->update(['training_plan_id' => $newPlan->id]);
            }

            // Tage, die stehengeblieben sind, duerfen nicht doppelt angelegt
            // werden — sonst stuenden dort zwei Einheiten.
            $keptDates = TrainingSession::where('training_plan_id', $newPlan->id)
                ->where('status', 'planned')
                ->pluck('planned_date')
                ->map(fn ($d) => $d->format('Y-m-d'))
                ->unique()
                ->flip()
                ->toArray();

            foreach ($aiSessions as $i => $s) {
                $date  = $s['date'] ?? '';
                $extra = in_array($s['type'] ?? '', $extraTypes, true);

                if (isset($keptDates[$date])) {
                    continue;
                }

                if ($this->week && ! $this->inWeek($date)) {
                    continue;
                }

                if ($extra ? isset($preservedExtraDates[$date]) : isset($preservedRunDates[$date])) {
                    continue;
                }

                if (($s['type'] ?? '') === 'rest' && (isset($preservedRunDates[$date]) || isset($preservedExtraDates[$date]))) {
                    continue;
                }
                TrainingSession::create([
                    'user_id'          => $user->id,
                    'training_plan_id' => $newPlan->id,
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

            // Ein Gerüsttag ohne Einheit ist ein Loch im Plan.
            $this->sealGaps($user, $event, $newPlan, $skeleton);

            // Erst JETZT der Verlauf — und gegen das, was wirklich in der
            // Datenbank steht.
            //
            // Vorher stand er weiter oben und verglich $aiSessions — den
            // vom Validator geprüften Plan. Damit sah er alles, was der
            // Validator korrigiert, aber nichts von dem, was DANACH noch
            // geschieht: die Schleife unten überspringt Tage, die sie für
            // belegt hält, und sealGaps() trägt Ruhetage nach. Dort entstand
            // die Meldung „Ruhetag → Lockerer Lauf" für einen Tag, an dem nie
            // eine Einheit stand.
            app(\App\Services\PlanRevisionRecorder::class)->record(
                user:        $user,
                event:       $event,
                newPlan:     $newPlan,
                oldSessions: $sessionsBefore,
                newSessions: $this->writtenPlan($newPlan),
                corrections: $checked['report'] ?? [],
                triggeredBy: $this->revisionLabel(),
            );

            // ── Aktivitäten im Planfenster abgleichen ────────────────────────
            // Dieselbe Regel wie beim Import (ActivityImportService::matchWindow()):
            // mit Schnappschuss, und ohne Einheiten zu löschen, die der
            // Athlet eingeplant hat.
            $planDates = collect($aiSessions)->pluck('date')->filter();

            if ($planDates->isNotEmpty()) {
                app(\App\Services\ActivityImportService::class)
                    ->matchWindow($user, $newPlan, $planDates->min(), $planDates->max());
            }

            // Auf welche Krankheit der Plan jetzt eingestellt ist — damit
            // plan:auto-update morgens sieht, ob sich daran etwas geändert hat.
            \App\Models\RunnerProfile::where('user_id', $user->id)
                ->update(['plan_comeback_key' => $context->comeback['key'] ?? null]);

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('RegeneratePlanJob: database error', ['error' => $e->getMessage(), 'user_id' => $this->userId]);
            $this->rememberOutcome(self::OUTCOME_FAILED);
            return;
        }

        $this->rememberOutcome(self::OUTCOME_CHANGED);

        // Während dieses Laufs kam eine weitere Anfrage: der neue Plan bleibt
        // vorgemerkt, ihr Job rechnet gleich mit dem neuen Stand.
        if ($this->requestedSince($requestSeen)) {
            TrainingPlan::where('id', $newPlan->id)->update(['needs_plan_update' => true, 'needs_plan_update_at' => now()]);
        }

        // Clear cached coaching messages so the dashboard regenerates them with the new plan context
        $user->runnerProfile?->update([
            'today_recommendation' => null,
            'recommendation_date'  => null,
        ]);

        // Stellt sich der Plan nach Krankheit um (oder zurück), kommt kein
        // Push: der Athlet hat sie selbst gemeldet, die Karte auf Heute sagt
        // die Stufe, und die Prüfung läuft morgens um fünf.
        // Eine einzelne Woche hat der Athlet gerade selbst eingetragen und
        // sieht die Anpassung auf der Planseite.
        // Die Wochenvorschau vom Donnerstag gegen die geschriebene Woche
        // (WeekPreview): weicht sie ab, sagt die Mitteilung, was und warum.
        $previewLine = null;
        if ($this->reason === self::REASON_WEEKLY && $user->seesPreview()) {
            try {
                $previewLine = WeekPreview::pushLine(app(WeekPreview::class)->settle($user, $event));
            } catch (\Throwable $e) {
                Log::warning('Wochenvorschau: Vergleich fehlgeschlagen', ['user_id' => $user->id, 'error' => $e->getMessage()]);
            }
        }

        if ($user->push_notifications_enabled && $user->notify_plan_updated && ! in_array($this->reason, [self::REASON_WELLBEING, self::REASON_FIRST_CHECK], true) && ! $this->week) {
            $coachName = $user->coach?->name ?? 'Dein Coach';

            // Die Wochenplanung ist kein "wurde neu berechnet" — sie ist der
            // verabredete Zeitpunkt, an dem die Woche entsteht.
            [$title, $body] = $this->reason === self::REASON_WEEKLY
                ? ["Deine Woche steht 🗓️",
                   $previewLine
                       ? "{$coachName} hat deine Trainingswoche geschrieben. {$previewLine}"
                       : "{$coachName} hat deine Trainingswoche geschrieben. Schau sie dir an."]
                : ["{$coachName} hat deinen Plan aktualisiert",
                   "Dein Trainingsplan für {$event->name} wurde neu berechnet."];

            $webPush->sendToUser($user, $title, $body, "/events/{$event->id}/plan");
        }

        // Refresh race prediction in background
        GenerateRacePredictionJob::dispatch($newPlan->id)->delay(now()->addSeconds(10));

        Log::info('RegeneratePlanJob: plan regenerated', ['user_id' => $this->userId, 'event_id' => $event->id]);
    }




    /**
     * Der Plan, wie er nach dem Schreiben dasteht.
     *
     * Bewusst aus der Datenbank gelesen und nicht aus `$aiSessions`
     * zusammengesetzt: Validator, Anlege-Schleife und `sealGaps()` koennen
     * alle noch etwas veraendern, und was der Athlet im Verlauf liest, soll
     * das sein, was er im Plan sieht.
     *
     * Nur `planned` — dieselbe Auswahl wie beim Vorher-Stand, sonst
     * verglichen wir Aepfel mit Birnen.
     *
     * @return list<array<string, mixed>>
     */
    private function writtenPlan(TrainingPlan $plan): array
    {
        return TrainingSession::where('training_plan_id', $plan->id)
            ->where('status', 'planned')
            ->get()
            ->map(fn (TrainingSession $s) => [
                'date'         => $s->planned_date->format('Y-m-d'),
                'type'         => $s->type,
                'title'        => $s->title,
                'distance_km'  => $s->distance_km,
                'duration_min' => $s->duration_min,
            ])
            ->all();
    }

    /**
     * Kein Gerüsttag darf am Ende leer sein.
     *
     * Zweimal ist genau das passiert — am 31.08. und am 03.09. Beide Male
     * stand der Tag im Gerüst, beide Male meldete der Verlauf eine Änderung,
     * und beide Male gab es hinterher keine einzige Einheit an dem Datum. In
     * der App sah das aus wie ein Loch mitten in der Woche.
     *
     * Der Weg dahin ist lang: das Modell kann einen Tag weglassen, der
     * Validator trägt ihn nur nach, wenn er weder `finalized` noch `kept`
     * ist, und die Anlege-Schleife überspringt Tage, die sie für schon
     * belegt hält. Jede dieser Weichen ist für sich richtig; zusammen können
     * sie einen Tag fallen lassen, ohne dass irgendwo etwas rot wird.
     *
     * Statt jede Weiche einzeln abzusichern, wird hier am Ende nachgesehen,
     * was tatsächlich in der Datenbank steht. Das ist die einzige Stelle, an
     * der die Frage überhaupt beantwortbar ist: der Verlauf wird aus der
     * MODELLAUSGABE geschrieben, nicht aus dem Ergebnis — er hätte das Loch
     * nie gemeldet, und hat es auch nicht.
     *
     * Gefüllt wird mit einem Ruhetag. Ein erfundenes Training wäre schlimmer
     * als die ehrliche Aussage, dass hier nichts geplant ist — und der
     * Logeintrag sagt, dass etwas schiefging.
     *
     * @param  array<string, mixed>  $skeleton
     */
    private function sealGaps(User $user, Event $event, TrainingPlan $newPlan, array $skeleton): void
    {
        $days = $skeleton['days'] ?? [];
        if ($this->week) {
            $days = array_filter($days, fn ($date) => $this->inWeek($date), ARRAY_FILTER_USE_KEY);
        }
        if ($days === []) {
            return;
        }

        // Was an dem Tag ueberhaupt existiert — gleich welcher Plan, gleich
        // welcher Status. Nur ein wirklich leerer Tag ist ein Loch; eine
        // abgehakte oder ausgelassene Einheit ist keins.
        //
        // Ueber whereDate und einen Bereich, nicht ueber whereIn: MySQL legt
        // in einer date-Spalte `2026-08-27` ab, SQLite `2026-08-27 00:00:00`.
        // Ein whereIn mit blossen Datumsstrings trifft unter SQLite nichts —
        // dann saehe jeder Tag leer aus und die Kontrolle wuerde die ganze
        // Woche mit Ruhetagen zupflastern.
        $keys = array_keys($days);

        $occupied = TrainingSession::where('user_id', $user->id)
            ->whereDate('planned_date', '>=', min($keys))
            ->whereDate('planned_date', '<=', max($keys))
            ->pluck('planned_date')
            ->map(fn ($d) => $d->format('Y-m-d'))
            ->flip();

        $filled = [];

        foreach ($days as $date => $day) {
            if (isset($occupied[$date])) {
                continue;
            }

            TrainingSession::create([
                'user_id'          => $user->id,
                'training_plan_id' => $newPlan->id,
                'event_id'         => $event->id,
                'planned_date'     => $date,
                'type'             => 'rest',
                'title'            => 'Ruhetag',
                'description'      => 'Für diesen Tag kam keine Einheit zurück — eingetragen, damit der Plan keine Lücke hat.',
                'intensity'        => 'low',
                'status'           => 'planned',
                'sort_order'       => 0,
            ]);

            $filled[] = $date;
        }

        if ($filled !== []) {
            Log::warning('Plan hatte Lücken — mit Ruhetagen geschlossen', [
                'user_id' => $user->id,
                'event_id' => $event->id,
                'plan_id' => $newPlan->id,
                'dates'   => $filled,
                'reason'  => $this->reason,
            ]);
        }
    }
}
