<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\StravaAccount;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Was der Betrieb ueber sich selbst weiss.
 *
 * Dieselben Zahlen stehen an zwei Stellen: ausfuehrlich auf /admin/system
 * und als eine Warnzeile auf dem Admin-Dashboard. Sie zweimal zu berechnen
 * hiesse, zwei Wahrheiten zu haben — die haeufigste Fehlerquelle in diesem
 * Projekt. Deshalb hier, einmal.
 *
 * Gelesen wird durchgehend die Datenbank, nie eine Absicht. Genau daran
 * scheiterte die Fehlersuche zweimal: der Plan-Verlauf meldete Aenderungen
 * fuer Tage, an denen nie eine Einheit stand, weil er aus der Modellausgabe
 * geschrieben wird und nicht aus dem Ergebnis.
 */
class SystemHealth
{
    /** Ab wann eine wartende Aufgabe verdaechtig ist. */
    public const STALE_JOB_MINUTES = 10;

    /** Ab wann eine laufende Plangenerierung als haengend gilt. */
    public const STUCK_GENERATION_MINUTES = 20;

    /**
     * Wartende Aufgaben je Queue.
     *
     * `imports` und `default` werden von getrennten Workern bedient, und
     * genau diese Trennung war die Lösung des Webhook-Problems. Steht die
     * älteste wartende Aufgabe einer Queue seit Minuten, arbeitet ihr
     * Worker nicht — das ist die Zahl, auf die es ankommt, nicht die Menge.
     *
     * @return list<array<string, mixed>>
     */
    public function queues(): array
    {
        if (! Schema::hasTable('jobs')) {
            return [];
        }

        $rows = DB::table('jobs')
            ->selectRaw('queue, COUNT(*) as pending, MIN(available_at) as oldest, SUM(CASE WHEN reserved_at IS NOT NULL THEN 1 ELSE 0 END) as reserved')
            ->groupBy('queue')
            ->get();

        // Auch eine leere Queue gehört auf die Seite: „0 wartend" ist eine
        // Aussage, eine fehlende Zeile ist keine.
        $known = collect(['default', 'imports'])
            ->merge($rows->pluck('queue'))
            ->unique();

        return $known->map(function (string $queue) use ($rows) {
            $row     = $rows->firstWhere('queue', $queue);
            $oldest  = $row?->oldest ? Carbon::createFromTimestamp($row->oldest) : null;
            $waiting = $oldest ? (int) $oldest->diffInMinutes(now()) : 0;

            return [
                'queue'          => $queue,
                'pending'        => (int) ($row->pending ?? 0),
                'reserved'       => (int) ($row->reserved ?? 0),
                'oldest_at'      => $oldest?->toIso8601String(),
                'waiting_min'    => $waiting,
                'stale'          => $row && $waiting >= self::STALE_JOB_MINUTES,
            ];
        })->values()->all();
    }

    /**
     * Fehlgeschlagene Aufgaben, mit der ersten Zeile der Ausnahme.
     *
     * Der vollständige Stacktrace steht in der Detailansicht; hier zählt,
     * WAS fehlschlägt und wie oft — eine Klasse, die zwanzigmal auftaucht,
     * ist ein Fehler, nicht Pech.
     *
     * @return array<string, mixed>
     */
    public function failedJobs(): array
    {
        if (! Schema::hasTable('failed_jobs')) {
            return ['total' => 0, 'recent' => [], 'byClass' => []];
        }

        $recent = DB::table('failed_jobs')
            ->orderByDesc('id')
            ->limit(25)
            ->get()
            ->map(function ($row) {
                $payload = json_decode($row->payload, true) ?: [];

                return [
                    'id'        => $row->id,
                    'uuid'      => $row->uuid,
                    'queue'     => $row->queue,
                    'job'       => $payload['displayName'] ?? 'Unbekannt',
                    'failed_at' => $row->failed_at,
                    'reason'    => $this->firstLine($row->exception),
                ];
            });

        $byClass = DB::table('failed_jobs')
            ->get(['payload'])
            ->groupBy(fn ($r) => json_decode($r->payload, true)['displayName'] ?? 'Unbekannt')
            ->map->count()
            ->sortDesc()
            ->take(8)
            ->map(fn ($count, $job) => ['job' => $job, 'count' => $count])
            ->values();

        return [
            'total'   => DB::table('failed_jobs')->count(),
            'recent'  => $recent->all(),
            'byClass' => $byClass->all(),
        ];
    }

    private function firstLine(?string $exception): string
    {
        $line = strtok((string) $exception, "\n") ?: '';

        return mb_substr(trim($line), 0, 200);
    }

    /**
     * Was mit den Trainingsplänen nicht stimmt.
     *
     * Die Lückensuche kommt ohne Gerüst und ohne Modell aus: ein Loch ist
     * ein Datum INNERHALB der eigenen Spanne eines Plans, an dem keine
     * einzige Einheit steht. Genau so sahen die beiden gemeldeten Fälle
     * aus — Dienstag belegt, Mittwoch belegt, Donnerstag nichts.
     *
     * @return array<string, mixed>
     */
    public function planHealth(): array
    {
        $today = now()->startOfDay();

        $sessions = TrainingSession::query()
            ->whereHas('trainingPlan', fn ($q) => $q->where('is_active', true))
            ->whereDate('planned_date', '>=', $today->copy()->subDays(7)->toDateString())
            ->with('trainingPlan.event:id,plan_start_date')
            ->get(['id', 'user_id', 'planned_date', 'training_plan_id']);

        $gaps = [];

        foreach ($sessions->groupBy('user_id') as $userId => $ofUser) {
            $dates = $ofUser->map(fn ($s) => $s->planned_date->format('Y-m-d'))->unique()->sort()->values();

            // Vor dem Planstart steht absichtlich nichts — eine gepinnte
            // Einheit davor (Coach, eingeplantes Workout) ist keine Lücke.
            $starts = $ofUser->map(fn ($s) => $s->trainingPlan?->event?->plan_start_date?->format('Y-m-d'))->unique();
            $holes  = self::holes($dates, $starts->contains(null) ? null : $starts->min());

            if ($holes !== []) {
                $gaps[] = [
                    'user_id' => $userId,
                    'name'    => User::find($userId)?->name ?? "Nutzer {$userId}",
                    'dates'   => $holes,
                    'count'   => count($holes),
                ];
            }
        }

        usort($gaps, fn ($a, $b) => $b['count'] <=> $a['count']);

        // Einheiten ohne Plan sind da und trotzdem unsichtbar: die Planseite
        // lädt nur Einheiten des aktiven Plans.
        $orphans = TrainingSession::whereNull('training_plan_id');

        $stuck = TrainingPlan::query()
            ->join('events', 'events.id', '=', 'training_plans.event_id')
            ->whereNotNull('events.plan_generating_at')
            ->where('events.plan_generating_at', '<', now()->subMinutes(self::STUCK_GENERATION_MINUTES))
            ->get(['events.id as event_id', 'events.name', 'events.plan_generating_at', 'training_plans.user_id'])
            ->map(fn ($r) => [
                'event_id' => $r->event_id,
                'user_id'  => $r->user_id,
                'name'     => $r->name,
                'since'    => $r->plan_generating_at,
            ])->all();

        return [
            'gaps'           => $gaps,
            'orphans_total'  => (clone $orphans)->count(),
            'orphans_planned' => (clone $orphans)->where('status', 'planned')->count(),
            'stuck'          => $stuck,
        ];
    }

    /**
     * Strava und Garmin je Athlet.
     *
     * Die Frage, die eine Woche lang offen war, lautete: kommt bei diesem
     * Athleten überhaupt noch etwas herein? Die Antwort ist das Datum der
     * zuletzt importierten Aktivität — nicht der Verbindungsstatus, denn
     * der bleibt auch dann grün, wenn seit Tagen nichts mehr ankommt.
     *
     * @return array<string, mixed>
     */
    public function integrations(): array
    {
        // Nur was von Strava kam — eine Garmin-Aktivität sagt nichts
        // darüber, ob Strava zustellt.
        $lastActivity = Activity::selectRaw('user_id, MAX(start_date) as last_at, COUNT(*) as total')
            ->whereNotNull('strava_id')
            ->groupBy('user_id')
            ->get()
            ->keyBy('user_id');

        $lastImport = Activity::selectRaw('user_id, MAX(created_at) as imported_at')
            ->where('source', Activity::SOURCE_STRAVA)
            ->groupBy('user_id')
            ->get()
            ->keyBy('user_id');

        $strava = StravaAccount::with('user:id,name')
            ->get()
            ->map(function (StravaAccount $a) use ($lastActivity, $lastImport) {
                // NICHT die Frist des Access-Tokens. Der ist kurzlebig —
                // Strava gibt sechs Stunden — und wird beim naechsten Abruf
                // automatisch erneuert (StravaService::fetchActivity). Wer
                // laenger als das nichts hochgeladen hat, haette hier immer
                // „abgelaufen" stehen: eine Warnfarbe an einem voellig
                // normalen Zustand, und damit ein Alarm, den man lernt zu
                // ignorieren.
                //
                // Kaputt ist die Verbindung erst ohne Refresh-Token — dann
                // kann sich niemand mehr einen neuen Zugang holen, und der
                // Athlet muss Strava neu verbinden.
                // Ein vorhandener Refresh-Token ist nicht dasselbe wie ein
                // gueltiger. Wer Zone3 bei Strava entzieht, hinterlaesst
                // einen, der beim Abgleich mit 401 abgewiesen wird — und
                // stand hier trotzdem auf gruen.
                $connected = $a->isUsable();

                return [
                    'user_id'      => $a->user_id,
                    'name'         => $a->user?->name ?? "Nutzer {$a->user_id}",
                    'strava_id'    => $a->strava_id,
                    'connected'    => $connected,
                    'error'        => $a->sync_error,
                    'error_at'     => $a->sync_error_at?->toIso8601String(),
                    'expires_at'   => $a->token_expires_at?->toIso8601String(),
                    'last_activity_at' => $lastActivity[$a->user_id]->last_at ?? null,
                    'last_import_at'   => $lastImport[$a->user_id]->imported_at ?? null,
                    'activities'   => (int) ($lastActivity[$a->user_id]->total ?? 0),
                ];
            })
            ->sortBy('name')
            ->values()
            ->all();

        $garmin = [];
        if (Schema::hasTable('garmin_daily_metrics')) {
            $garmin = DB::table('garmin_daily_metrics')
                ->selectRaw('user_id, MAX(`date`) as last_date, COUNT(DISTINCT `date`) as days')
                ->groupBy('user_id')
                ->get()
                ->map(fn ($r) => [
                    'user_id'   => $r->user_id,
                    'name'      => User::find($r->user_id)?->name ?? "Nutzer {$r->user_id}",
                    'last_date' => $r->last_date,
                    'days'      => (int) $r->days,
                ])->all();
        }

        return ['strava' => $strava, 'garmin' => $garmin];
    }

    /** @return array<string, mixed> */
    public function environment(): array
    {
        $dbSize = null;

        // information_schema gibt es nur in MySQL — unter SQLite (Tests)
        // liefe die Abfrage auf einen Fehler statt auf eine leere Antwort.
        if (DB::connection()->getDriverName() === 'mysql') {
            try {
                $dbSize = (float) DB::selectOne(
                    'SELECT ROUND(SUM(data_length + index_length) / 1024 / 1024, 1) AS mb
                     FROM information_schema.tables WHERE table_schema = DATABASE()'
                )->mb;
            } catch (\Throwable) {
                $dbSize = null;
            }
        }

        return [
            // Welcher Stand läuft? Nach einem Push ließ sich von außen nicht
            // sagen, ob der Deploy durch ist (04.12.2026): `startup.sh`
            // bricht bei einer gescheiterten Migration ab, und dann läuft
            // der alte Container still weiter. Der Commit kommt von Coolify
            // (`SOURCE_COMMIT`), die Bauzeit vom Checkout, die letzte
            // Migration aus der Datenbank.
            'commit'         => $this->commit(),
            'built_at'       => $this->builtAt(),
            'last_migration' => $this->lastMigration(),
            // Das große Update (29.12.2026): ab wann das mutige Design für alle gilt.
            'big_update_live_at' => app(\App\Services\Release\BigUpdate::class)->liveAt()?->toIso8601String(),
            'big_update_live'    => app(\App\Services\Release\BigUpdate::class)->live(),
            'php'          => PHP_VERSION,
            'laravel'      => app()->version(),
            'env'          => app()->environment(),
            'debug'        => (bool) config('app.debug'),
            'queue_driver' => config('queue.default'),
            'cache_driver' => config('cache.default'),
            // Ob ueberhaupt in eine Datei geschrieben wird, entscheidet
            // sich hier — und war der Grund, warum die Log-Ansicht in
            // Produktion leer blieb.
            'log_channel'  => config('logging.default'),
            'log_stack'    => implode(',', config('logging.channels.stack.channels', [])),
            // Die Stufe entscheidet, ob ueberhaupt etwas geschrieben wird.
            // Steht sie auf `error`, verschwinden Info- und Warnzeilen, bevor
            // sie eine Datei erreichen — und die Log-Ansicht bleibt leer,
            // obwohl alles richtig konfiguriert aussieht.
            'log_level'    => env('LOG_LEVEL', 'debug'),
            'db_driver'    => DB::connection()->getDriverName(),
            'db_size_mb'   => $dbSize,
            'model'        => config('services.openai.model'),
            'model_mini'   => config('services.openai.model_mini'),
        ];
    }

    private function commit(): ?string
    {
        $commit = getenv('SOURCE_COMMIT');

        return is_string($commit) && $commit !== '' ? substr($commit, 0, 12) : null;
    }

    private function builtAt(): ?string
    {
        $time = @filemtime(base_path('artisan'));

        return $time ? date('Y-m-d H:i', $time) : null;
    }

    private function lastMigration(): ?string
    {
        try {
            return DB::table('migrations')->orderByDesc('id')->value('migration');
        } catch (\Throwable) {
            return null;
        }
    }


    /**
     * Tage ohne Einheit zwischen der ersten und der letzten, gezählt ab dem
     * Planstart.
     *
     * @param  \Illuminate\Support\Collection<int, string>  $dates  sortiert, Y-m-d
     * @return list<string>
     */
    public static function holes(\Illuminate\Support\Collection $dates, ?string $planStart): array
    {
        if ($planStart !== null) {
            $dates = $dates->filter(fn ($d) => $d >= $planStart)->values();
        }

        if ($dates->count() < 2) {
            return [];
        }

        $have   = $dates->flip();
        $cursor = Carbon::parse($dates->first());
        $last   = Carbon::parse($dates->last());
        $holes  = [];

        for (; $cursor->lte($last); $cursor->addDay()) {
            $key = $cursor->format('Y-m-d');
            if (! isset($have[$key])) {
                $holes[] = $key;
            }
        }

        return $holes;
    }

    /**
     * Derselbe Blick, aber auf einen Athleten.
     *
     * Was auf der Nutzerseite fehlte, war genau das, was bei der Suche nach
     * der Plan-Luecke gebraucht wurde: welche Neuberechnungen es gab und
     * warum, was im aktiven Plan tatsaechlich steht, und welche Einheiten
     * ohne Plan dastehen — die sind in der Datenbank, aber fuer den
     * Athleten unsichtbar, weil die Planseite nur den aktiven Plan laedt.
     *
     * @return array<string, mixed>
     */
    public function forUser(User $user): array
    {
        $plan = TrainingPlan::where('user_id', $user->id)
            ->where('is_active', true)
            ->latest()
            ->first();

        $sessions = $plan
            ? TrainingSession::where('training_plan_id', $plan->id)->get(['id', 'planned_date', 'type', 'status'])
            : collect();

        $dates = $sessions->map(fn ($s) => $s->planned_date->format('Y-m-d'))->unique()->sort()->values();
        $holes = self::holes($dates, $plan?->event?->plan_start_date?->format('Y-m-d'));

        $orphans = TrainingSession::where('user_id', $user->id)
            ->whereNull('training_plan_id')
            ->orderByDesc('planned_date')
            ->get(['id', 'planned_date', 'type', 'title', 'status'])
            ->map(fn ($s) => [
                'id'     => $s->id,
                'date'   => $s->planned_date->format('Y-m-d'),
                'type'   => $s->type,
                'title'  => $s->title,
                'status' => $s->status,
            ]);

        $revisions = \App\Models\PlanRevision::where('user_id', $user->id)
            ->latest('id')
            ->limit(12)
            ->get(['id', 'triggered_by', 'changes', 'corrections', 'created_at'])
            ->map(fn ($r) => [
                'id'          => $r->id,
                'trigger'     => $r->triggered_by,
                'label'       => \App\Models\PlanRevision::TRIGGER_LABELS[$r->triggered_by] ?? $r->triggered_by,
                'changes'     => count($r->changes ?? []),
                'corrections' => count($r->corrections ?? []),
                'at'          => $r->created_at?->toIso8601String(),
            ]);

        return [
            'plan' => $plan ? [
                'id'      => $plan->id,
                'created' => $plan->created_at?->toIso8601String(),
                'from'    => $dates->first(),
                'to'      => $dates->last(),
            ] : null,
            'counts' => [
                'planned'   => $sessions->where('status', 'planned')->count(),
                'completed' => $sessions->where('status', 'completed')->count(),
                'skipped'   => $sessions->where('status', 'skipped')->count(),
                'missed'    => $sessions->where('status', TrainingSession::STATUS_MISSED)->count(),
            ],
            'gaps'      => $holes,
            'orphans'   => $orphans->all(),
            'revisions' => $revisions->all(),
        ];
    }

    /**
     * Die letzten Anrufe von Strava — die Frage, die tagelang offen war.
     *
     * Produktion loggt in den Container-Stream, nicht in eine Datei; die
     * Log-Ansicht findet dort nichts. Diese Zeilen stehen deshalb in der
     * Datenbank und beantworten unabhaengig vom Logging: kommt ueberhaupt
     * etwas an, und was wird daraus?
     *
     * @return array<string, mixed>
     */
    /**
     * Live Activities der letzten sieben Tage und die gemeldeten Geräte, mit
     * Apples Antwort auf den letzten Push. Fehlt eine Activity hier, hat die
     * App ihr Update-Token nie gemeldet, und der Server kann sie nicht
     * beenden.
     */
    public function liveActivities(): array
    {
        if (! Schema::hasTable('live_activities') || ! Schema::hasColumn('live_activities', 'last_result')) {
            return ['devices' => [], 'activities' => []];
        }

        $at = fn ($v) => $v ? \Illuminate\Support\Carbon::parse($v)->toIso8601String() : null;

        return [
            'devices' => \App\Models\LiveActivityDevice::with('user:id,name')->latest('updated_at')->limit(20)->get()
                ->map(fn ($d) => [
                    'user'        => $d->user?->name,
                    'registered'  => $at($d->created_at),
                    'started_on'  => $d->started_on ? \Illuminate\Support\Carbon::parse($d->started_on)->toDateString() : null,
                    'last_result' => $d->last_result,
                    'last_push'   => $at($d->last_push_at),
                ])->all(),
            'activities' => \App\Models\LiveActivity::with('user:id,name')
                ->whereDate('day', '>=', now()->subDays(7)->toDateString())
                ->latest('id')->limit(30)->get()
                ->map(fn ($a) => [
                    'user'        => $a->user?->name,
                    'day'         => \Illuminate\Support\Carbon::parse($a->day)->toDateString(),
                    'registered'  => $at($a->created_at),
                    'ended'       => $at($a->ended_at),
                    'last_event'  => $a->last_event,
                    'last_result' => $a->last_result,
                    'last_push'   => $at($a->last_push_at),
                ])->all(),
        ];
    }

    public function webhookHits(int $limit = 15): array
    {
        if (! Schema::hasTable('strava_webhook_events')) {
            return ['total' => 0, 'last_at' => null, 'recent' => []];
        }

        $recent = \App\Models\StravaWebhookEvent::with('user:id,name')
            ->latest('id')
            ->limit($limit)
            ->get()
            ->map(fn ($e) => [
                'at'      => $e->created_at?->toIso8601String(),
                'aspect'  => trim(($e->object_type ?? '?') . ' / ' . ($e->aspect_type ?? '?')),
                'owner'   => $e->owner_id !== null ? (string) $e->owner_id : null, // 64 Bit, JS rundet ab 2^53
                'user'    => $e->user?->name,
                'outcome' => $e->outcome,
                'label'   => \App\Models\StravaWebhookEvent::OUTCOME_LABELS[$e->outcome] ?? ($e->outcome ?? 'offen'),
                'note'    => $e->note,
            ]);

        return [
            'total'   => \App\Models\StravaWebhookEvent::count(),
            'last_at' => \App\Models\StravaWebhookEvent::max('created_at'),
            'recent'  => $recent->all(),
        ];
    }

    /** Ergebnisse der WHOOP-, Polar- und ROUVY-Webhooks, deutsch für die Systemseite. */
    public const PROVIDER_OUTCOMES = [
        'received'         => 'angekommen',
        'bad_signature'    => 'Signatur falsch',
        'duplicate'        => 'doppelt',
        'unknown_user'     => 'unbekannter Athlet',
        'ignored'          => 'nicht gebraucht',
        'queued'           => 'in der Queue',
        'imported'         => 'importiert',
        'attached'         => 'angehängt',
        'known'            => 'schon da',
        'skipped'          => 'übersprungen',
        'other_source'     => 'andere Quelle gewählt',
        'not_found'        => 'nicht gefunden',
        'invalid'          => 'unbrauchbar',
        'unknown_activity' => 'Aktivität unbekannt',
        'detached'         => 'gelöst',
        'deleted'          => 'gelöscht',
        'other_client'     => 'andere ROUVY-App',
        'no_activity'      => 'ohne Fahrt',
        'disconnected'     => 'getrennt',
        'stored'           => 'gespeichert',
        'empty'            => 'leer',
    ];

    /**
     * Die letzten Aufrufe von WHOOP, Polar und ROUVY — kommt dort überhaupt etwas an?
     * Beide Tabellen halten jeden Aufruf vor jeder Filterung fest; der
     * Athlet wird über die Verbindung aufgelöst (die Tabellen kennen nur die
     * Kennung des Anbieters).
     *
     * @return array<string, array{total: int, last_at: ?string, recent: array<int, array<string, mixed>>}>
     */
    public function providerWebhooks(int $limit = 15): array
    {
        $sources = [
            'whoop' => ['whoop_webhook_events', 'type', 'whoop_user_id', 'whoop_connections'],
            'polar' => ['polar_webhook_events', 'event', 'polar_user_id', 'polar_connections'],
            'rouvy' => ['rouvy_webhook_events', 'type', 'owner_id', 'rouvy_connections', 'rouvy_user_id'],
            'suunto' => ['suunto_webhook_events', 'type', 'suunto_username', 'suunto_connections'],
        ];

        $out = [];
        foreach ($sources as $key => [$table, $eventCol, $idCol, $connections]) {
            // Die Kennung heißt in der Verbindung nicht immer wie im Protokoll.
            $connCol = $sources[$key][4] ?? $idCol;
            if (! Schema::hasTable($table)) {
                $out[$key] = ['total' => 0, 'last_at' => null, 'recent' => []];
                continue;
            }

            $rows = DB::table($table)->orderByDesc('id')->limit($limit)->get();

            $names = DB::table($connections)
                ->join('users', 'users.id', '=', "{$connections}.user_id")
                ->whereIn("{$connections}.{$connCol}", $rows->pluck($idCol)->filter()->unique())
                ->pluck('users.name', "{$connections}.{$connCol}");

            $out[$key] = [
                'total'   => DB::table($table)->count(),
                'last_at' => $this->iso(DB::table($table)->max('created_at')),
                'recent'  => $rows->map(fn ($e) => [
                    'at'      => $this->iso($e->created_at),
                    'event'   => $e->{$eventCol},
                    'user'    => $names[$e->{$idCol}] ?? ($e->{$idCol} ? "ID {$e->{$idCol}}" : null),
                    'outcome' => $e->outcome,
                    'label'   => self::PROVIDER_OUTCOMES[$e->outcome] ?? $e->outcome,
                ])->all(),
            ];
        }

        return $out;
    }

    private function iso(?string $at): ?string
    {
        return $at ? Carbon::parse($at)->toIso8601String() : null;
    }

    /**
     * Die Kurzfassung fuers Dashboard — genug, um zu entscheiden, ob man
     * hinsehen muss, und nicht mehr.
     *
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $plans = $this->planHealth();

        $stale  = collect($this->queues())->where('stale', true)->pluck('queue')->values()->all();
        $failed = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0;
        $gaps   = count($plans['gaps']);
        $stuck  = count($plans['stuck']);

        // Die Formulierungen gehoeren hierher, nicht in zwei Vue-Dateien.
        // Sonst urteilen Systemseite und Uebersicht ueber dieselben Daten
        // verschieden — genau das ist passiert: die Uebersicht meldete
        // „5 Einheit(en) ohne Plan", waehrend die Systemseite daneben
        // „Keine Auffaelligkeiten" schrieb.
        $issues = [];

        if ($stale !== []) {
            $issues[] = 'Queue steht: ' . implode(', ', $stale);
        }
        if ($failed > 0) {
            $issues[] = "{$failed} fehlgeschlagene Aufgabe(n)";
        }
        if ($stuck > 0) {
            $issues[] = "{$stuck} haengende Plangenerierung(en)";
        }
        if ($gaps > 0) {
            $issues[] = "{$gaps} Plan/Plaene mit Luecken";
        }
        if ($plans['orphans_planned'] > 0) {
            $issues[] = "{$plans['orphans_planned']} Einheit(en) ohne Plan";
        }

        return [
            'stale_queues'    => $stale,
            'failed'          => $failed,
            'plans_with_gaps' => $gaps,
            'orphans_planned' => $plans['orphans_planned'],
            'stuck'           => $stuck,
            'issues'          => $issues,
            // Eine stehende Queue ist ein Ausfall, alles andere eine
            // Auffaelligkeit.
            'severe'          => $stale !== [],
        ];
    }
}
