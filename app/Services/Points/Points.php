<?php

namespace App\Services\Points;

use App\Models\Activity;
use App\Models\BestEffort;
use App\Models\Cheer;
use App\Models\CrewMember;
use App\Models\CrewWeek;
use App\Models\PointEntry;
use App\Models\TrainingSession;
use App\Models\User;
use App\Models\WellbeingEntry;
use App\Services\BestEffortService;
use App\Services\Friends\Crews;
use App\Services\Friends\Friends;
use App\Services\Friends\Meetups;
use App\Services\Ride\RideExecution;
use App\Services\Run\WorkoutExecution;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Punkte, Paket P1 (Jan, 23.12.2026: „Ja und nur sichtbar für mich“). Die eine
 * Stelle für Regeln, Buch und Stufen.
 *
 * - **Punkte gibt es für Plantreue, nicht für Umfang** (Jans Antworten vom
 *   23.12.2026): wer mehr läuft als geplant, bekommt nicht mehr. Krank oder
 *   Pause kostet nichts, es gibt keine Serie, nichts verfällt, nichts wird
 *   abgezogen. Alle Sportarten zählen.
 * - **Das Buch wird abgeleitet, nie hochgezählt:** `sync()` rechnet aus Plan,
 *   Aktivitäten, Crews, Anfeuern und Tagesform, welche Gutschriften es geben
 *   muss, und gleicht `point_entries` damit ab. Jede Gutschrift hat einen
 *   Schlüssel, der je Konto nur einmal vorkommt, also zählt nichts doppelt;
 *   fällt der Grund weg (Lauf gelöscht), fällt die Gutschrift mit.
 * - **Wer Punkte hat, sagt `enabledFor()`**: mit Vorschau, ab dem großen Update für alle (`BigUpdate::points()`).
 * - **Stufen aus allen je verdienten Punkten**, sie sinken nie. Schwelle der
 *   Stufe n ist 50 · n · (n − 1): Stufe 2 ab 100, 5 ab 1.000, 10 ab 4.500.
 */
class Points
{
    /** Ab diesem Tag zählt Zone3 Punkte (damit Jan beim Start schon etwas sieht). */
    public const START = '2026-12-01';

    /** So weit rechnet ein gewöhnlicher Abgleich zurück. */
    public const WINDOW_DAYS = 14;

    /** Ab diesem Soll/Ist-Wert ist der Ablauf getroffen. */
    public const EXECUTION_MIN = 80;

    /** Freunde anfeuern zählt höchstens so oft am Tag. */
    public const CHEERS_PER_DAY = 3;

    /**
     * Die Regeln in der Reihenfolge der Seite „So gibt es Punkte“:
     * Titel, Bedingung, Punkte, Farbe des Balkens (Mockup Board 4).
     */
    public const RULES = [
        'session'   => ['title' => 'Einheit aus deinem Plan', 'detail' => 'Lauf, Rad, Schwimmen, Kraft', 'points' => 20, 'color' => '#2BD67B'],
        'execution' => ['title' => 'Ablauf getroffen', 'detail' => 'Soll und Ist ab 80', 'points' => 10, 'color' => '#FFC21A'],
        // Zone3 Ride (25.12.2026): je 2 min im Zielbereich ein Punkt, Belastung doppelt; die Rechnung steht in RidePoints.
        'ride'      => ['title' => 'Im Zielbereich gefahren', 'detail' => 'Zone3 Ride: 1 je 2 min, Belastung doppelt, höchstens 30', 'points' => 30, 'color' => '#7B5CFF'],
        'week'      => ['title' => 'Woche geschafft', 'detail' => 'jede geplante Einheit erledigt', 'points' => 50, 'color' => '#FF7A1A'],
        'crew'      => ['title' => 'Crew-Ziel erreicht', 'detail' => 'einmal je Crew und Woche', 'points' => 30, 'color' => '#7B5CFF'],
        'together'  => ['title' => 'Zusammen gelaufen', 'detail' => 'Treffpunkt, beide waren da', 'points' => 25, 'color' => '#00B4D8'],
        'cheered'   => ['title' => 'Angefeuert und gelaufen', 'detail' => 'je Tag mit Anfeuerung', 'points' => 5, 'color' => '#FF7FBF'],
        'cheer'     => ['title' => 'Freund angefeuert', 'detail' => 'höchstens 3 am Tag', 'points' => 2, 'color' => '#FF7FBF'],
        'wellbeing' => ['title' => 'Tagesform eingetragen', 'detail' => 'einmal am Tag', 'points' => 2, 'color' => '#A8A8B8'],
        'unplanned' => ['title' => 'Einheit ohne Plan', 'detail' => 'höchstens eine am Tag', 'points' => 10, 'color' => '#A8A8B8'],
        'best'      => ['title' => 'Bestzeit oder Rennen', 'detail' => 'je Lauf einmal', 'points' => 100, 'color' => '#FF4D6D'],
    ];

    /** Von einem Admin vergeben (Jan, 24.12.2026): kein Abgleich nimmt sie weg. */
    public const ADMIN = 'admin';

    public function __construct(
        private readonly Crews $crews,
        private readonly Meetups $meetups,
        private readonly BestEffortService $bestEfforts,
    ) {}

    /** Fahrpunkte: nur mit Zone3 Ride und Vorschau, auch nach dem großen Update (Jan). */
    public function ridePointsFor(User $user): bool
    {
        return $user->hasRide() && $user->seesPreview();
    }

    public function enabledFor(?User $user): bool
    {
        // Mit Vorschau, ab dem großen Update für alle (Zeitpunkt im Admin).
        return $user !== null && app(\App\Services\Release\BigUpdate::class)->points($user);
    }

    /**
     * Gleicht das Buch eines Kontos mit dem ab, was es geben muss. Ohne
     * eigenen Zeitraum die letzten 14 Tage, beim ersten Mal ab `START`.
     */
    public function sync(User $user, ?CarbonImmutable $from = null): bool
    {
        if (! $this->enabledFor($user)) {
            return true;
        }

        $today = CarbonImmutable::today();
        $start = CarbonImmutable::parse(self::START);
        // Beim ersten Abgleich eines Kontos immer ab dem Starttag, egal wer
        // ruft (Heute fragt nur 7 Tage): so bekommt beim großen Update jeder
        // dieselben Punkte seit dem 01.12. Gemerkt in `points_synced_at`,
        // sonst rechnete ein Konto ohne Punkte bei jedem Aufruf ab dem 01.12.
        $first = $user->points_synced_at === null;
        if ($first) {
            $from = $start;
        } elseif ($from === null) {
            $from = $today->subDays(self::WINDOW_DAYS);
        }
        $from = $from->max($start)->startOfDay();
        if ($from->gt($today)) {
            return true;
        }

        // Ein Abgleich je Konto zur Zeit: Heute, points:sync und Kaufen können
        // gleichzeitig kommen und legten sonst denselben Schlüssel zweimal an.
        $lock = Cache::lock("points-sync:{$user->id}", 120);
        if (! $lock->get()) {
            return true;
        }
        try {
            $this->syncLocked($user, $from, $today, $first);

            return true;
        } catch (\Throwable $e) {
            // Punkte sind Beiwerk: ein Fehler hier darf Heute nie aufhalten.
            // points:sync meldet gescheiterte Konten als Fehler (Sofort-Push).
            Log::warning('Punkte: Abgleich fehlgeschlagen', ['user_id' => $user->id, 'error' => $e->getMessage()]);

            return false;
        } finally {
            $lock->release();
        }
    }

    private function syncLocked(User $user, CarbonImmutable $from, CarbonImmutable $today, bool $first): void
    {
        $wanted = $this->wanted($user, $from, $today);

        DB::transaction(function () use ($user, $from, $today, $wanted) {
            PointEntry::where('user_id', $user->id)
                ->whereDate('occurred_on', '>=', $from->toDateString())
                ->whereDate('occurred_on', '<=', $today->toDateString())
                ->whereNotIn('key', array_keys($wanted))
                // Was ein Admin vergeben hat, steht in keinen Daten und bleibt.
                ->where('kind', '!=', self::ADMIN)
                ->delete();

            $existing = PointEntry::where('user_id', $user->id)->whereIn('key', array_keys($wanted))->get()->keyBy('key');
            foreach ($wanted as $key => $row) {
                $entry = $existing->get($key) ?? new PointEntry(['user_id' => $user->id, 'key' => $key]);
                $entry->fill($row);
                if ($entry->isDirty()) {
                    $entry->save();
                }
            }
        });

        if ($first) {
            $user->forceFill(['points_synced_at' => now()])->saveQuietly();
        }
        $this->levelOf($user);
    }

    /**
     * Die Stufe eines Kontos: aus den Lebenspunkten, aber nie unter der je
     * erreichten (CLAUDE.md P1). Fällt eine Gutschrift weg (Aktivität gelöscht,
     * Admin nimmt zurück), bleibt die Stufe.
     */
    public function levelOf(User $user, ?int $lifetime = null): int
    {
        $lifetime ??= (int) PointEntry::where('user_id', $user->id)->sum('points');
        $level = self::levelFor($lifetime);
        $best  = (int) ($user->points_best_level ?? 0);
        if ($level > $best) {
            // Atomar und nur nach oben: zwei Aufrufe überschreiben sich nie.
            User::whereKey($user->id)->where('points_best_level', '<', $level)->update(['points_best_level' => $level]);
            $user->setRawAttributes(['points_best_level' => $level] + $user->getAttributes(), true);

            return $level;
        }

        return max($level, $best);
    }

    /**
     * Alle Gutschriften, die es im Zeitraum geben muss.
     *
     * @return array<string, array{kind:string,points:int,occurred_on:string,training_session_id:?int,meta:?array}>
     */
    private function wanted(User $user, CarbonImmutable $from, CarbonImmutable $until): array
    {
        $out  = [];
        $put  = function (string $key, string $kind, string $day, ?int $sessionId = null, ?array $meta = null, ?int $points = null) use (&$out) {
            $out[$key] = [
                'kind'                => $kind,
                'points'              => $points ?? self::RULES[$kind === 'race' ? 'best' : $kind]['points'],
                'occurred_on'         => $day,
                'training_session_id' => $sessionId,
                'meta'                => $meta,
            ];
        };
        $fromDay  = $from->toDateString();
        $untilDay = $until->toDateString();

        $sessions = TrainingSession::with('activity')
            ->where('user_id', $user->id)
            ->where('status', 'completed')
            ->where('type', '!=', 'rest')
            ->whereDate('planned_date', '>=', $fromDay)
            ->whereDate('planned_date', '<=', $untilDay)
            ->orderBy('planned_date')->orderBy('sort_order')->orderBy('id')
            ->get();

        $paceZones   = $user->runnerProfile?->pace_zones;
        $unplannedOn = [];
        $byActivity  = [];
        foreach ($sessions as $session) {
            $day  = $session->planned_date->toDateString();
            $meta = ['title' => $session->titleWithDayPart(), 'type' => $session->type, 'sport_type' => $session->sport_type];

            if ($session->was_unplanned) {
                // Alltag (Gehen, kurze Wege) bringt nichts; eine Einheit am Tag.
                if ($session->activity?->isEveryday() || isset($unplannedOn[$day])) {
                    continue;
                }
                $unplannedOn[$day] = true;
                $put("unplanned:{$day}", 'unplanned', $day, $session->id, $meta);
            } else {
                $put("session:{$session->id}", 'session', $day, $session->id, $meta);

                $score = $this->executionScore($session, $paceZones);
                if ($score !== null && $score >= self::EXECUTION_MIN) {
                    $put("execution:{$session->id}", 'execution', $day, $session->id, ['score' => $score]);
                }
                // Fahrpunkte: nur die geplante Einheit, gefahren in Zone3 Ride.
                // Bleibt hinter der Vorschau, auch wenn Punkte für alle offen sind (Jan).
                $ride = $session->activity && $this->ridePointsFor($user)
                    ? app(\App\Services\Ride\RidePoints::class)->forActivity($session->activity) : null;
                if ($ride) {
                    $put("ride:{$session->activity_id}", 'ride', $day, $session->id, ['minutes' => $ride['minutes']], $ride['points']);
                }
                if ($session->type === 'race_prep' && $session->activity_id) {
                    $put("race:{$session->id}", 'race', $day, $session->id, ['title' => $session->title]);
                    $byActivity[$session->activity_id] = true;
                }
            }

            if ($this->meetups->together($session, $user)) {
                $put("together:{$session->id}", 'together', $day, $session->id);
            }
        }

        // Angefeuert und gelaufen: je Tag einmal, an der ersten Einheit des Tages.
        $firstOn = $sessions->filter(fn (TrainingSession $s) => ! $s->was_unplanned || isset($out["unplanned:{$s->planned_date->toDateString()}"]))
            ->groupBy(fn (TrainingSession $s) => $s->planned_date->toDateString())
            ->map(fn (Collection $day) => $day->first());
        if ($firstOn->isNotEmpty()) {
            $cheers = Cheer::with('from')
                ->where('to_user_id', $user->id)
                ->whereDate('for_date', '>=', $fromDay)->whereDate('for_date', '<=', $untilDay)
                ->get()
                ->groupBy(fn (Cheer $c) => $c->for_date->toDateString());
            foreach ($cheers as $day => $list) {
                $session = $firstOn->get($day);
                if (! $session) {
                    continue;
                }
                $names = $list->map(fn (Cheer $c) => $c->from ? Friends::first($c->from) : null)->filter()->unique()->values()->all();
                $put("cheered:{$day}", 'cheered', $day, $session->id, ['names' => $names]);
            }
        }

        // Bestzeit: einmal je Lauf, nicht neben einem Rennen.
        $activityIds = BestEffort::where('user_id', $user->id)
            ->where('achieved_at', '>=', $from)
            ->where('achieved_at', '<', $until->addDay())
            ->distinct()->pluck('activity_id');
        foreach ($activityIds as $activityId) {
            if (isset($byActivity[$activityId])) {
                continue;
            }
            $record = $this->bestEfforts->celebration($user->id, (int) $activityId);
            if (! $record) {
                continue;
            }
            $activity = Activity::find($activityId, ['id', 'start_date']);
            if (! $activity?->start_date) {
                continue;
            }
            $sessionId = $sessions->firstWhere('activity_id', $activityId)?->id;
            $put("best:{$activityId}", 'best', $activity->start_date->toDateString(), $sessionId, ['distance' => $record['distance']]);
        }

        // Woche geschafft: jede geplante Einheit erledigt, mindestens zwei.
        // Gezählt wie die Crew (Krankheit und Pause zählen nicht dagegen).
        for ($monday = $from->startOfWeek(); $monday->lte($until); $monday = $monday->addWeek()) {
            $sunday = $monday->endOfWeek()->startOfDay();
            $tally  = $this->crews->tally(collect([$user->id]), $monday, $sunday)[$user->id] ?? null;
            if (! $tally || $tally['total'] < 2 || $tally['open'] > 0 || $tally['done'] < $tally['total']) {
                continue;
            }
            $last = TrainingSession::where('user_id', $user->id)->where('status', 'completed')
                ->where('type', '!=', 'rest')->where('was_unplanned', false)
                ->whereDate('planned_date', '>=', $monday->toDateString())
                ->whereDate('planned_date', '<=', $sunday->toDateString())
                ->max('planned_date');
            if (! $last) {
                continue;
            }
            $day = CarbonImmutable::parse($last)->toDateString();
            if ($day < self::START) {
                continue;
            }
            $put('week:'.$monday->toDateString(), 'week', $day, null, ['done' => $tally['done']]);
        }

        // Crew-Ziel: abgeschlossene, erreichte Wochen einer Crew, in der das Konto schon war.
        $memberships = CrewMember::where('user_id', $user->id)->where('status', 'active')->get(['crew_id', 'joined_at']);
        if ($memberships->isNotEmpty()) {
            $weeks = CrewWeek::with('crew:id,name')
                ->whereIn('crew_id', $memberships->pluck('crew_id'))
                ->where('reached', true)
                ->whereNotNull('closed_at')
                ->where('closed_at', '>=', $from)
                ->where('closed_at', '<', $until->addDay())
                ->get();
            foreach ($weeks as $week) {
                $joined = $memberships->firstWhere('crew_id', $week->crew_id)?->joined_at;
                if ($joined && CarbonImmutable::parse($joined)->gt($week->week_start->copy()->endOfWeek())) {
                    continue;
                }
                $put("crew:{$week->crew_id}:{$week->week_start->toDateString()}", 'crew', $week->closed_at->toDateString(), null, ['crew' => $week->crew?->name]);
            }
        }

        // Freunde anfeuern: höchstens drei am Tag.
        $given = Cheer::where('from_user_id', $user->id)
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $until->addDay())
            ->orderBy('created_at')->orderBy('id')
            ->get(['id', 'created_at'])
            ->groupBy(fn (Cheer $c) => $c->created_at->toDateString());
        foreach ($given as $day => $list) {
            foreach ($list->take(self::CHEERS_PER_DAY) as $cheer) {
                $put("cheer:{$cheer->id}", 'cheer', $day);
            }
        }

        // Tagesform: einmal am Tag.
        $days = WellbeingEntry::where('user_id', $user->id)
            ->whereDate('date', '>=', $fromDay)->whereDate('date', '<=', $untilDay)
            ->pluck('date');
        foreach ($days as $date) {
            $day = CarbonImmutable::parse($date)->toDateString();
            $put("wellbeing:{$day}", 'wellbeing', $day);
        }

        return $out;
    }

    /** Soll/Ist wie auf der Aktivitätsseite; null ohne Vergleich. */
    private function executionScore(TrainingSession $session, ?array $paceZones): ?int
    {
        $activity = $session->activity;
        if (! $activity || $session->sport_type === 'Brick') {
            return null;
        }
        $result = app(RideExecution::class)->compare($activity)
            ?? (empty($session->steps) ? null
                : app(WorkoutExecution::class)->compare($session->steps, $activity, $paceZones, $activity->stream?->data));

        return isset($result['score']) ? (int) round($result['score']) : null;
    }

    // ── Stufen ──────────────────────────────────────────────────────────────

    /** Ab wie vielen Punkten Stufe n beginnt. */
    public static function threshold(int $level): int
    {
        return 50 * $level * max(0, $level - 1);
    }

    public static function levelFor(int $lifetime): int
    {
        $level = 1;
        while (self::threshold($level + 1) <= $lifetime) {
            $level++;
        }

        return $level;
    }

    /** Stand für Seite und Karte. */
    /** Name der Stufe, neutral formuliert (Paket P2). */
    public static function levelName(int $level): string
    {
        return match (true) {
            $level >= 20 => 'Legende',
            $level >= 15 => 'Unbeirrbar',
            $level >= 10 => 'Eisern',
            $level >= 7  => 'Fest im Plan',
            $level >= 5  => 'Dranbleiben',
            $level >= 3  => 'Im Takt',
            default      => 'Am Start',
        };
    }

    public function summary(User $user): array
    {
        $lifetime = (int) PointEntry::where('user_id', $user->id)->sum('points');
        $level    = $this->levelOf($user, $lifetime);
        $from     = self::threshold($level);
        $to       = self::threshold($level + 1);

        return [
            'lifetime'   => $lifetime,
            // Ausgeben senkt nur den Stand, nie die Stufe (Paket P2).
            'balance'    => max(0, $lifetime - AvatarShop::spent($user)),
            'spent'      => AvatarShop::spent($user),
            'level'      => $level,
            'next_level' => $level + 1,
            'next_at'    => $to,
            // Hält die gemerkte Stufe über den Punkten, beginnt der Balken bei 0.
            'missing'    => max(0, $to - max($lifetime, $from)),
            'progress'   => $to > $from ? round(min(1, max(0, ($lifetime - $from) / ($to - $from))), 3) : 1.0,
            'week'       => (int) PointEntry::where('user_id', $user->id)
                ->whereDate('occurred_on', '>=', CarbonImmutable::today()->startOfWeek()->toDateString())
                ->sum('points'),
        ];
    }

    /**
     * Punkte von einem Admin (Jan, 24.12.2026): eine eigene Zeile im
     * Punktebuch, die kein Abgleich anfasst. Sie zählt zu den Lebenspunkten,
     * hebt also auch die Stufe, und steht im Verlauf als „Von Zone3“.
     */
    public function grant(User $user, int $points, ?string $reason, User $admin): PointEntry
    {
        return PointEntry::create([
            'user_id'     => $user->id,
            'key'         => self::ADMIN.':'.\Illuminate\Support\Str::uuid(),
            'kind'        => self::ADMIN,
            'points'      => $points,
            'occurred_on' => CarbonImmutable::today()->toDateString(),
            'meta'        => array_filter(['reason' => $reason, 'by' => $admin->id]),
            'seen_at'     => now(),
        ]);
    }

    /**
     * Für die Athletenseite im Admin: Stand, Punkte je Woche (zwölf Wochen)
     * und die letzten Gutschriften mit Datum.
     */
    public function forAdmin(User $user): array
    {
        $monday = CarbonImmutable::today()->startOfWeek();
        $first  = $monday->subWeeks(11);
        $byDay  = PointEntry::where('user_id', $user->id)
            ->whereDate('occurred_on', '>=', $first->toDateString())
            ->get(['occurred_on', 'points']);
        $weeks = [];
        for ($i = 0; $i < 12; $i++) {
            $from    = $first->addWeeks($i);
            $weeks[] = [
                'from'   => $from->toDateString(),
                'points' => (int) $byDay->filter(fn ($e) => $e->occurred_on->between($from, $from->addDays(6)))->sum('points'),
            ];
        }
        $entries = PointEntry::where('user_id', $user->id)
            ->orderByDesc('occurred_on')->orderByDesc('id')->limit(40)->get();

        $summary = $this->summary($user);

        return [
            'enabled' => $this->enabledFor($user),
            'summary' => $summary + ['level_name' => self::levelName($summary['level'])],
            'weeks'   => $weeks,
            'entries' => $entries->map(fn (PointEntry $e) => $this->line($e) + [
                'id'    => $e->id,
                'date'  => $e->occurred_on->toDateString(),
                'admin' => $e->kind === self::ADMIN,
            ])->all(),
        ];
    }

    /** Die letzten Gutschriften für die Seite, je Zeile Text und Punkte. */
    public function recent(User $user, int $limit = 12): array
    {
        return PointEntry::where('user_id', $user->id)
            ->orderByDesc('occurred_on')->orderByDesc('id')
            ->limit($limit)->get()
            ->map(fn (PointEntry $e) => $this->line($e) + ['date' => $e->occurred_on->toDateString()])
            ->all();
    }

    /** Eine Zeile wie auf der Karte: Titel, Unterzeile, Punkte, Farbe. */
    public function line(PointEntry $entry): array
    {
        $rule = self::RULES[$entry->kind === 'race' ? 'best' : $entry->kind] ?? ['title' => $entry->kind, 'color' => '#A8A8B8'];
        $meta = $entry->meta ?? [];
        $names = $meta['names'] ?? [];

        [$title, $detail] = match ($entry->kind) {
            'session'   => ['Einheit aus deinem Plan', $meta['title'] ?? null],
            'unplanned' => ['Einheit ohne Plan', $meta['title'] ?? null],
            'execution' => ['Ablauf getroffen', isset($meta['score']) ? "Soll und Ist {$meta['score']} von 100" : null],
            'ride'      => ['Im Zielbereich gefahren', isset($meta['minutes']) ? "{$meta['minutes']} min in Zone3 Ride" : null],
            'race'      => ['Rennen gelaufen', $meta['title'] ?? null],
            'best'      => ['Neue Bestzeit', $meta['distance'] ?? null],
            'cheered'   => [$names ? self::nameList($names).' '.(count($names) > 1 ? 'haben' : 'hat').' dich angefeuert' : 'Angefeuert und gelaufen', 'und du bist gelaufen'],
            'together'  => ['Zusammen gelaufen', 'am Treffpunkt'],
            'week'      => ['Woche geschafft', 'jede geplante Einheit erledigt'],
            'crew'      => ['Crew-Ziel erreicht', $meta['crew'] ?? null],
            'cheer'     => ['Freund angefeuert', null],
            'wellbeing' => ['Tagesform eingetragen', null],
            self::ADMIN => ['Von Zone3', $meta['reason'] ?? null],
            default     => [$rule['title'], null],
        };

        return ['kind' => $entry->kind, 'title' => $title, 'detail' => $detail, 'points' => $entry->points, 'color' => $rule['color']];
    }

    private static function nameList(array $names): string
    {
        if (count($names) <= 1) {
            return $names[0] ?? '';
        }
        $last = array_pop($names);

        return implode(', ', $names).' und '.$last;
    }

    // ── Karte nach der Einheit ──────────────────────────────────────────────

    /**
     * Die Karte für die jüngste erledigte Einheit von heute oder gestern, die
     * noch nicht gesehen wurde. Null ohne Vorschau oder ohne solche Einheit.
     */
    public function pendingCard(User $user): ?array
    {
        if (! $this->enabledFor($user)) {
            return null;
        }
        $entry = PointEntry::where('user_id', $user->id)
            ->whereIn('kind', ['session', 'unplanned'])
            ->whereNull('seen_at')
            ->whereNotNull('training_session_id')
            ->whereDate('occurred_on', '>=', CarbonImmutable::today()->subDay()->toDateString())
            ->orderByDesc('occurred_on')->orderByDesc('id')
            ->first();

        return $entry ? $this->card($user, $entry->training_session_id) : null;
    }

    /** Was die Karte nach einer Einheit zeigt. */
    public function card(User $user, int $sessionId): ?array
    {
        $session = TrainingSession::with('activity')->where('user_id', $user->id)->find($sessionId);
        if (! $session) {
            return null;
        }
        $entries = PointEntry::where('user_id', $user->id)->where('training_session_id', $sessionId)
            ->orderByRaw("CASE kind WHEN 'session' THEN 0 WHEN 'unplanned' THEN 0 WHEN 'execution' THEN 1 WHEN 'ride' THEN 2 WHEN 'race' THEN 3 WHEN 'best' THEN 3 WHEN 'together' THEN 4 ELSE 5 END")
            ->orderBy('id')->get();
        if ($entries->isEmpty()) {
            return null;
        }

        $activity = $session->activity;

        return [
            'session_id' => $session->id,
            'title'      => $session->titleWithDayPart(),
            'type'       => $session->type,
            'sport_type' => $session->sport_type,
            'unplanned'  => (bool) $session->was_unplanned,
            'distance_m' => $activity?->distance ? (int) round($activity->distance) : null,
            'seconds'    => $activity ? (int) ($activity->moving_time ?: $activity->elapsed_time) : null,
            'activity_type' => $activity?->type,
            'points'     => (int) $entries->sum('points'),
            'rows'       => $entries->map(fn (PointEntry $e) => $this->line($e))->values()->all(),
            'week'       => $this->weekOf($user, CarbonImmutable::parse($session->planned_date)),
            'summary'    => $this->summary($user),
            'avatar'     => app(AvatarShop::class)->figure($user, 'run'),
        ];
    }

    /** Die Woche der Einheit: Säulen je Planeinheit und der Stand des Bonus. */
    private function weekOf(User $user, CarbonImmutable $day): array
    {
        $monday = $day->startOfWeek();
        $sunday = $monday->endOfWeek()->startOfDay();
        $tally  = $this->crews->tally(collect([$user->id]), $monday, $sunday)[$user->id] ?? ['done' => 0, 'total' => 0, 'open' => 0];

        $sessions = TrainingSession::currentFor($user)
            ->where('type', '!=', 'rest')->where('was_unplanned', false)
            ->where('status', '!=', 'skipped')
            ->whereDate('planned_date', '>=', $monday->toDateString())
            ->whereDate('planned_date', '<=', $sunday->toDateString())
            ->orderBy('planned_date')->orderBy('sort_order')->orderBy('id')
            ->get(['id', 'title', 'type', 'sport_type', 'status', 'planned_date', 'day_part']);

        $earned = PointEntry::where('user_id', $user->id)->where('key', 'week:'.$monday->toDateString())->exists();
        $open   = $sessions->whereIn('status', TrainingSession::OPEN)
            ->filter(fn ($s) => $s->planned_date->gte(CarbonImmutable::today()));
        $missed = $sessions->where('status', TrainingSession::STATUS_MISSED)->count();

        $hint = match (true) {
            $earned                => 'Jede Einheit der Woche erledigt. Der Bonus ist drin.',
            $tally['total'] < 2    => null,
            $missed > 0            => 'Diesmal gibt es keinen Wochenbonus. Nächste Woche wieder.',
            $open->count() === 1   => 'Noch '.$open->first()->title.' am '.$open->first()->planned_date->locale('de')->isoFormat('dddd').', dann gibt es den Wochenbonus.',
            $open->count() > 1     => 'Noch '.$open->count().' Einheiten, dann gibt es den Wochenbonus.',
            default                => null,
        };

        return [
            'done'   => $tally['done'],
            'total'  => $tally['total'],
            'bonus'  => self::RULES['week']['points'],
            'earned' => $earned,
            'hint'   => $hint,
            'bars'   => $sessions->map(fn ($s) => [
                'type'       => $s->type,
                'sport_type' => $s->sport_type,
                'done'       => $s->status === 'completed',
            ])->values()->all(),
        ];
    }

    public function markSeen(User $user, int $sessionId): void
    {
        PointEntry::where('user_id', $user->id)->where('training_session_id', $sessionId)
            ->whereNull('seen_at')->update(['seen_at' => now()]);
    }
}
