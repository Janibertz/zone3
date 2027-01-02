<?php

namespace App\Services\Plan;

use App\Models\CoachChange;
use App\Models\Event;
use App\Models\SessionMove;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\FatigueCheck;
use App\Services\PeriodizationService;
use App\Services\PlanContextBuilder;
use App\Services\WeeklyPatternService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Die Vorschau auf die nächste Trainingswoche (Jan, 23.12.2026: „Ist Sonntag
 * dafür nicht etwas spät?“). Ab Donnerstag zeigt Zone3, was nächste Woche
 * ungefähr ansteht: Art und ca. Dauer je Tag, ca. Kilometer und Stunden, den
 * langen Lauf in km. Fest wird die Woche wie bisher am Sonntag um 19 Uhr
 * (`plan:write-week`), mit Ablauf und Tempi.
 *
 * Ohne Modell: die Vorschau ist das Gerüst ({@see WeeklyPatternService}),
 * gerechnet über {@see PlanContextBuilder::build()} im Nachrechnen-Modus
 * (`persist: false`), der nichts speichert. Weil der Sonntag dasselbe Gerüst
 * liest, weicht er nur ab, wenn sich bis dahin etwas geändert hat; dann
 * steht der Grund dabei ({@see settle()}).
 *
 * Gespeichert am Ziel (`events.week_preview`), nicht am Plan: jede
 * Neuberechnung legt einen neuen Plan an. `first` ist die Vorschau, wie sie
 * am Donnerstag zum ersten Mal stand — gegen sie vergleicht der Sonntag.
 * `current` ist der Stand von heute (ändert sich, wenn der Athlet seine
 * Zeiten ändert), `settled` das Ergebnis nach dem Sonntag.
 *
 * Erst nur für Konten mit Vorschau ({@see User::seesPreview()}).
 */
class WeekPreview
{
    /** Ab diesem Wochentag (ISO, 4 = Donnerstag) steht die Vorschau. */
    public const FROM_WEEKDAY = 4;

    /** Der lange Lauf gilt als geändert ab dieser Abweichung. */
    private const LONG_RUN_TOLERANCE = 0.10;

    /** So lange gilt ein gerechneter Stand, wenn sich nichts geändert hat. */
    private const FRESH_MINUTES = 360;

    private const WEEKDAYS = [1 => 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag', 'Sonntag'];
    private const SHORT    = [1 => 'Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So'];

    /** Wofür ein Tag da ist, im Blatt der Vorschau (ohne Zahlen, die kommen Sonntag). */
    private const PURPOSES = [
        'easy_run'        => 'Locker laufen, damit die harten Tage wirken. Du kannst dich dabei unterhalten.',
        'tempo_run'       => 'Länger an der Schwelle: das Tempo, das du eine Weile gerade so halten kannst.',
        'interval'        => 'Kurze, schnelle Blöcke mit Pausen. Sie heben, was dein Körper an Sauerstoff aufnehmen kann.',
        'long_run'        => 'Ausdauer für den Renntag: ruhig und gleichmäßig, lieber zu langsam als zu schnell.',
        'progressive_run' => 'Locker anfangen, schneller aufhören.',
        'test_run'        => 'Ein Test, der zeigt, wo deine Form steht.',
        'race_prep'       => 'Dein Rennen. Davor wird es ruhiger.',
        'strength'        => 'Kraft für stabile Läufe und weniger Verletzungen.',
        'core'            => 'Rumpf für einen ruhigen, aufrechten Schritt.',
        'mobility'        => 'Beweglich bleiben, die Beine erholen sich.',
        'bike'            => 'Ausdauer auf dem Rad, die Beine bekommen eine Pause vom Aufprall.',
        'swim'            => 'Ausdauer im Wasser, ohne Aufprall.',
    ];

    /** Der Name im Satz („Intervalle auf Mittwoch, der lockere Lauf auf Freitag“). */
    /** Fassung des gespeicherten Vergleichs; eine ältere wird neu gerechnet. */
    private const SETTLED_VERSION = 2;

    private const PHRASES = [
        'easy_run'        => 'der lockere Lauf',
        'tempo_run'       => 'der Tempolauf',
        'interval'        => 'die Intervalle',
        'long_run'        => 'der lange Lauf',
        'progressive_run' => 'der Steigerungslauf',
        'test_run'        => 'der Test',
        'race_prep'       => 'das Rennen',
        'strength'        => 'die Kraft',
        'core'            => 'der Rumpf',
        'mobility'        => 'die Mobilität',
        'bike'            => 'das Rad',
        'swim'            => 'das Schwimmen',
        'cross_training'  => 'das Alternativtraining',
    ];

    public function __construct(private PlanContextBuilder $builder) {}

    /** Der Montag der Woche, die heute eine Vorschau bekommen kann, oder null. */
    public static function weekFor(?CarbonImmutable $today = null): ?CarbonImmutable
    {
        $today ??= CarbonImmutable::today();

        return $today->isoWeekday() >= self::FROM_WEEKDAY
            ? $today->startOfWeek()->addWeek()
            : null;
    }

    /**
     * Ziel und Plan, für die es heute eine Vorschau gibt — oder null.
     *
     * @return array{event: Event, plan: TrainingPlan, monday: CarbonImmutable}|null
     */
    public function due(User $user, ?CarbonImmutable $today = null): ?array
    {
        $today ??= CarbonImmutable::today();
        $monday = self::weekFor($today);
        if (! $monday || ! $user->seesPreview()) {
            return null;
        }

        $plan  = $user->activeTrainingPlan;
        $event = $plan?->event;
        if (! $plan || ! $event || $event->isTriathlon()) {
            return null;
        }

        // Ein Rennen vor Montag: danach plant ein neuer Plan, keine Vorschau.
        if (CarbonImmutable::parse($event->event_date->toDateString())->lt($monday)) {
            return null;
        }
        // Ein Plan, der erst nach dieser Woche beginnt, hat noch nichts zu zeigen.
        if ($event->plan_start_date && CarbonImmutable::parse($event->plan_start_date->toDateString())->gt($monday->addDays(6))) {
            return null;
        }
        if ($this->written($user, $event, $monday)) {
            return null;
        }

        return ['event' => $event, 'plan' => $plan, 'monday' => $monday];
    }

    /** Steht die Woche schon im Plan? Jeder Tag bis Sonntag (höchstens bis zum Rennen) hat einen Eintrag. */
    public function written(User $user, Event $event, CarbonImmutable $monday): bool
    {
        $last = $this->lastDay($event, $monday);
        $dates = TrainingSession::currentFor($user)
            ->whereDate('planned_date', '>=', $monday->toDateString())
            ->whereDate('planned_date', '<=', $last->toDateString())
            ->pluck('planned_date')
            ->map(fn ($d) => CarbonImmutable::parse($d)->toDateString())
            ->unique();

        return $dates->count() >= (int) $monday->diffInDays($last) + 1;
    }

    /**
     * Die Vorschau der Woche rechnen, ohne etwas zu speichern.
     *
     * @return array<string, mixed>
     */
    public function compute(User $user, Event $event, TrainingPlan $plan, CarbonImmutable $monday): array
    {
        $last = $this->lastDay($event, $monday);
        // Eine Kopie: der Nachrechnen-Modus setzt eine vorgezogene Entlastung
        // nur an ihr, nie am gespeicherten Ziel.
        $copy    = clone $event;
        $context = $this->builder->build($user, $copy, $plan->availability_overrides ?? [], $last, persist: false);
        $skeleton = $context->skeleton ?? [];
        $paceSec  = (int) ($context->paces['long_sec'] ?? 360) ?: 360;

        $days = [];
        for ($d = $monday; $d->lte($last); $d = $d->addDay()) {
            $key = $d->toDateString();
            $day = $skeleton['days'][$key] ?? null;
            $days[] = [
                'date'    => $key,
                'weekday' => self::SHORT[$d->isoWeekday()],
                'items'   => ! empty($day['finalized'])
                    ? $this->fromSessions($user, $key)
                    : $this->fromSkeleton($user, $day, $key, $paceSec),
            ];
        }

        $week   = $monday->format('o-\WW');
        $period = $skeleton['periods'][$week] ?? null;

        return [
            'week'     => $monday->toDateString(),
            'until'    => $last->toDateString(),
            'days'     => $days,
            'totals'   => $this->totals($days),
            'phase'    => $period['label'] ?? null,
            'recovery' => (bool) ($period['recovery'] ?? false),
            'plan_week' => $this->planWeek($event, $monday),
            'inputs'   => $this->inputs($user, $event, $plan, $monday),
            'early_recovery' => $copy->early_recovery_week?->toDateString() === $monday->toDateString(),
            'computed_at' => CarbonImmutable::now()->toIso8601String(),
        ];
    }

    /**
     * Der Stand für die Planseite: rechnet neu, wenn sich etwas geändert hat
     * oder der letzte Stand älter als ein paar Stunden ist. Der erste Stand
     * der Woche bleibt als `first` stehen (gegen ihn vergleicht der Sonntag).
     *
     * @return array<string, mixed>|null
     */
    public function current(User $user, ?CarbonImmutable $today = null): ?array
    {
        $due = $this->due($user, $today);
        if (! $due) {
            return null;
        }
        ['event' => $event, 'plan' => $plan, 'monday' => $monday] = $due;

        $stored = $event->week_preview ?? [];
        if (($stored['week'] ?? null) !== $monday->toDateString()) {
            $stored = ['week' => $monday->toDateString()];
        }

        $fingerprint = $this->fingerprint($user, $event, $plan, $monday);
        $current     = $stored['current'] ?? null;
        $fresh       = $current
            && ($current['fingerprint'] ?? null) === $fingerprint
            && CarbonImmutable::parse($current['computed_at'])->diffInMinutes(CarbonImmutable::now()) < self::FRESH_MINUTES;

        if (! $fresh) {
            try {
                $current = $this->compute($user, $event, $plan, $monday) + ['fingerprint' => $fingerprint];
            } catch (\Throwable $e) {
                Log::warning('Wochenvorschau: Rechnen fehlgeschlagen', ['user_id' => $user->id, 'error' => $e->getMessage()]);

                return $current;
            }
            $stored['current'] = $current;
            $stored['first'] ??= $current;
            $this->store($event, $stored);
        }

        return $current;
    }

    /**
     * Für die Oberfläche: je Tag eine Zeile wie im Mockup („Mi · Locker ·
     * + Kraft · ca. 45 min“, der lange Lauf in km), dazu Kopf und Summen.
     *
     * @return array<string, mixed>
     */
    public static function present(array $preview): array
    {
        $rows = [];
        foreach ($preview['days'] as $day) {
            $items = $day['items'] ?: [['type' => 'rest', 'sport' => null, 'title' => 'Ruhe', 'note' => '', 'minutes' => 0, 'km' => null, 'run' => false, 'hard' => false, 'long' => false]];
            // Vorn steht der Lauf, sonst das Erste des Tages.
            $main  = collect($items)->firstWhere('run', true) ?? $items[0];
            $extra = array_values(array_filter($items, fn ($i) => $i !== $main && $i['type'] !== 'rest'));
            // Jede weitere Einheit des Tages (Rad, Kraft) steht in der Zeile als
            // „+ Rad · ca. 55 min“ und im Blatt als eigener Block mit ihrem Zweck.
            // Vorher trug die Zeile nur den Zweck des Laufs und die Summe der
            // Minuten: wer auf die Radeinheit tippte, las „Locker laufen …“.
            $extras = array_map(fn ($i) => [
                'type'    => $i['type'],
                'sport'   => $i['sport'],
                'title'   => $i['title'],
                'minutes' => (int) $i['minutes'],
                'amount'  => self::amount($i),
                'purpose' => self::PURPOSES[self::kind($i)] ?? null,
            ], $extra);
            $note = $main['note'];
            if ($extras) {
                $plus = implode(' + ', array_map(fn ($e) => $e['title'] . ($e['amount'] ? ' · ' . $e['amount'] : ''), $extras));
                $note = trim($note . ($note ? ' · ' : '') . '+ ' . $plus);
            }
            $minutes = array_sum(array_map(fn ($i) => (int) $i['minutes'], $items));

            $rows[] = [
                'date'    => $day['date'],
                'weekday' => $day['weekday'],
                'type'    => $main['type'],
                'sport'   => $main['sport'],
                'title'   => $main['title'],
                'note'    => $note,
                // Der Hinweis zur vorderen Einheit allein (das Blatt zeigt die weiteren als Blöcke).
                'main_note' => $main['note'],
                'hard'    => $main['hard'],
                'long'    => $main['long'],
                // Die Minuten der vorderen Einheit; der ganze Tag steht in `day_minutes`.
                'minutes'     => (int) $main['minutes'],
                'day_minutes' => $minutes,
                'km'      => $main['km'] ? (int) round((float) $main['km']) : null,
                'run'     => $main['run'],
                'purpose' => self::PURPOSES[self::kind($main)] ?? null,
                'amount'  => self::amount($main),
                'extras'  => $extras,
            ];
        }

        return [
            'week'      => $preview['week'],
            'until'     => $preview['until'],
            'phase'     => $preview['phase'],
            'recovery'  => $preview['recovery'],
            'plan_week' => $preview['plan_week'],
            'totals'    => $preview['totals'],
            'rows'      => $rows,
            'sentence'  => self::sentence($preview),
        ];
    }

    /** „ca. 12 km“ beim langen Lauf, sonst „ca. 55 min“, beim Ruhetag nichts. */
    private static function amount(array $item): ?string
    {
        $minutes = (int) $item['minutes'];

        return match (true) {
            $item['type'] === 'rest'          => null,
            $item['long'] && $item['km']      => 'ca. ' . self::km((float) $item['km']) . ' km',
            $minutes > 0                      => 'ca. ' . (int) (round($minutes / 5) * 5) . ' min',
            default                           => null,
        };
    }

    /** Eine Zeile, die sagt, was nächste Woche ansteht (Sonntagsfrage, Telegram, Coach). */
    public static function sentence(array $preview, bool $withEnding = true): string
    {
        $t     = $preview['totals'];
        $parts = [];
        $parts[] = $t['runs'] === 1 ? '1 Lauf' : "{$t['runs']} Läufe";
        if ($t['run_km'] > 0) {
            $parts[0] .= ', ca. ' . $t['run_km'] . ' km';
        }
        $text = $parts[0] . '.';

        $bits = [];
        foreach ($t['hard'] as $hard) {
            $bits[] = $hard['title'] . ' am ' . self::WEEKDAYS[$hard['weekday']];
        }
        if ($t['long_km']) {
            $bits[] = 'langer Lauf am ' . self::WEEKDAYS[$t['long_weekday']];
        }
        if ($bits) {
            $text .= ' ' . self::upper(implode(', ', $bits)) . '.';
        }

        return $withEnding ? $text . ' Um 19 Uhr bekommst du die Woche mit allen Tempi.' : $text;
    }

    /**
     * Die Zeile im Telegram-Briefing am Donnerstag (Jan, 23.12.2026: nur
     * eine Zeile, kein eigener Push): „5 Läufe, ca. 42 km, langer Lauf ca.
     * 18 km am Sonntag. Genau kommt sie Sonntagabend."
     */
    public static function telegramLine(array $preview): string
    {
        $t    = $preview['totals'];
        $text = $t['runs'] === 1 ? '1 Lauf' : "{$t['runs']} Läufe";
        if ($t['run_km'] > 0) {
            $text .= ', ca. ' . $t['run_km'] . ' km';
        }
        if ($t['long_km']) {
            $text .= ', langer Lauf ca. ' . $t['long_km'] . ' km am ' . self::WEEKDAYS[$t['long_weekday']];
        }

        return $text . '. Genau kommt sie Sonntagabend.';
    }

    /**
     * Nach dem Sonntag: die geschriebene Woche gegen die Vorschau vom
     * Donnerstag. Merkt sich das Ergebnis (`settled`) und gibt es zurück.
     * Ohne Vorschau dieser Woche oder für eine Woche, die noch nicht steht,
     * passiert nichts.
     *
     * @return array<string, mixed>|null
     */
    public function settle(User $user, Event $event, ?CarbonImmutable $monday = null): ?array
    {
        $stored = $event->fresh()?->week_preview ?? [];
        $monday ??= isset($stored['week']) ? CarbonImmutable::parse($stored['week']) : null;
        if (! $monday || ($stored['week'] ?? null) !== $monday->toDateString() || empty($stored['first'])) {
            return null;
        }
        // Fassung 2 (27.12.2026): der Grund „mit dem Coach“ hängt nur noch an
        // der Einheit, die besprochen wurde; ältere Texte rechnet sie neu.
        if (! empty($stored['settled']) && ($stored['settled']['v'] ?? 1) >= self::SETTLED_VERSION) {
            return $stored['settled'];
        }
        if (! $this->written($user, $event, $monday)) {
            return null;
        }

        $first  = $stored['first'];
        $paceSec = 360;
        $written = [];
        foreach ($first['days'] as $day) {
            $written[] = ['date' => $day['date'], 'weekday' => $day['weekday'], 'items' => $this->fromSessions($user, $day['date'], $paceSec)];
        }

        $settled = [
            'v'       => self::SETTLED_VERSION,
            'at'      => CarbonImmutable::now()->toIso8601String(),
            'totals'  => $this->totals($written),
            'changes' => $this->changes($user, $event, $first, $written, $monday),
        ];
        $settled['dates'] = array_values(array_unique(array_merge(...array_map(fn ($c) => $c['dates'], $settled['changes']) ?: [[]])));

        $stored['settled'] = $settled;
        $this->store($event, $stored);

        return $settled;
    }

    /**
     * Was die Planseite nach dem Sonntag zeigt: die Karte „Deine Woche steht“,
     * am Sonntagabend und am Montag.
     *
     * @return array<string, mixed>|null
     */
    public function settledFor(User $user, Event $event, ?CarbonImmutable $today = null): ?array
    {
        $today ??= CarbonImmutable::today();
        if (! $user->seesPreview()) {
            return null;
        }
        $stored = $event->week_preview ?? [];
        if (empty($stored['week']) || empty($stored['first'])) {
            return null;
        }
        $monday = CarbonImmutable::parse($stored['week']);
        if ($today->lt($monday->subDay()) || $today->gt($monday)) {
            return null;
        }

        $settled = $this->settle($user, $event, $monday);
        if (! $settled) {
            return null;
        }

        return [
            'week'    => $stored['week'],
            'until'   => $stored['first']['until'] ?? $monday->addDays(6)->toDateString(),
            'totals'  => $settled['totals'],
            'changes' => $settled['changes'],
            'dates'   => $settled['dates'],
        ];
    }

    /** Ein kurzer Satz für die Mitteilung „Deine Woche steht“, nur bei echter Änderung. */
    public static function pushLine(?array $settled): ?string
    {
        $change = $settled['changes'][0] ?? null;
        if (! $change) {
            return null;
        }

        return 'Anders als die Vorschau: ' . $change['text'];
    }

    // ── Bausteine ───────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    private function fromSkeleton(User $user, ?array $day, string $date, int $paceSec): array
    {
        if (! $day) {
            return [];
        }
        if (! $day['available'] || ! empty($day['rest']) || empty($day['slots'])) {
            return [$this->rest($user, $day, $date)];
        }

        $slots = array_values(array_filter($day['slots'], fn ($s) => empty($s['optional'])));
        $items = [];
        foreach ($slots as $slot) {
            $items[] = $this->slotItem($slot, $paceSec);
        }

        return $items;
    }

    /** @return array<string, mixed> */
    private function slotItem(array $slot, int $paceSec): array
    {
        $type  = $slot['type'];
        $sport = $slot['sport'] ?? null;
        $min   = (int) round($slot['target_min'] ?? $slot['max_min'] ?? 0);
        $isRun = in_array($type, WeeklyPatternService::RUN_SLOT_TYPES, true) || $type === 'race_prep';

        $km = isset($slot['target_km']) ? (float) $slot['target_km'] : null;
        if (! empty($slot['race']['km'])) {
            $km = (float) $slot['race']['km'];
        }

        $title = match (true) {
            ! empty($slot['fixed']) && ! empty($slot['label']) => (string) $slot['label'],
            ! empty($slot['intro'])     => 'Kennenlernlauf',
            ! empty($slot['double'])    => 'Doppel-Schwelle',
            default                      => self::title($type, $sport),
        };

        $note = match (true) {
            ! empty($slot['race'])              => 'Rennen',
            ! empty($slot['fixed'])             => 'fester Termin',
            $type === 'long_run'                => ((float) ($slot['race_km'] ?? 0)) > 0 ? 'mit Renntempo-Teil' : '',
            ! empty($slot['hard'])              => 'harte Einheit',
            default                             => '',
        };

        return [
            'type'    => $type,
            'sport'   => $sport,
            'title'   => $title,
            'note'    => $note,
            'minutes' => $min,
            'km'      => $isRun ? ($km ?? ($min > 0 ? round($min * 60 / $paceSec, 1) : null)) : null,
            'run'     => $isRun,
            'hard'    => ! empty($slot['hard']),
            'long'    => $type === 'long_run',
        ];
    }

    /** @return array<string, mixed> */
    private function rest(User $user, array $day, string $date): array
    {
        $note = '';
        $profile = $user->runnerProfile;
        if ($profile && $profile->isPausedOn(CarbonImmutable::parse($date))) {
            $note = 'Pause';
        } elseif (($day['recovery']['state'] ?? null) !== null) {
            $note = 'Erholung nach dem Rennen';
        } elseif (! $day['available']) {
            $grid = WeekAvailability::days($user, CarbonImmutable::parse($date)->startOfWeek());
            $mine = collect($grid)->firstWhere('date', $date);
            $note = ($mine && $mine['changed']) ? 'von dir gesperrt' : 'wie immer';
        }

        return ['type' => 'rest', 'sport' => null, 'title' => 'Ruhe', 'note' => $note, 'minutes' => 0, 'km' => null, 'run' => false, 'hard' => false, 'long' => false];
    }

    /**
     * Was an einem Tag schon im Plan steht (gepinnt, erledigt oder nach dem
     * Sonntag die geschriebene Woche), in derselben Form wie die Vorschau.
     *
     * @return list<array<string, mixed>>
     */
    private function fromSessions(User $user, string $date, int $paceSec = 360): array
    {
        $sessions = TrainingSession::currentFor($user)
            ->whereDate('planned_date', $date)
            ->where('status', '!=', 'skipped')
            ->orderBy('sort_order')->orderBy('id')
            ->get();

        $items = [];
        foreach ($sessions as $s) {
            if ($s->type === 'rest') {
                continue;
            }
            $isRun = $s->isRun();
            $min   = (int) round((float) ($s->duration_min ?? 0));
            $items[] = [
                'type'    => $s->type,
                'sport'   => $s->sport_type,
                'title'   => self::title($s->type, $s->sport_type),
                'note'    => '',
                'minutes' => $min,
                'km'      => $isRun ? ($s->distance_km !== null ? (float) $s->distance_km : ($min > 0 ? round($min * 60 / $paceSec, 1) : null)) : null,
                'run'     => $isRun,
                'hard'    => in_array($s->type, WeeklyPatternService::HARD_TYPES, true),
                'long'    => $s->type === 'long_run',
            ];
        }

        return $items ?: [['type' => 'rest', 'sport' => null, 'title' => 'Ruhe', 'note' => '', 'minutes' => 0, 'km' => null, 'run' => false, 'hard' => false, 'long' => false]];
    }

    /** @return array<string, mixed> */
    private function totals(array $days): array
    {
        $km = 0.0;
        $min = 0;
        $runs = 0;
        $long = null;
        $hard = [];
        foreach ($days as $day) {
            $weekday = CarbonImmutable::parse($day['date'])->isoWeekday();
            foreach ($day['items'] as $item) {
                $min += (int) $item['minutes'];
                if (! $item['run']) {
                    continue;
                }
                $runs++;
                $km += (float) ($item['km'] ?? 0);
                if ($item['long'] && $item['km']) {
                    $long = ['km' => (int) round($item['km']), 'weekday' => $weekday];
                }
                if ($item['hard'] && $item['type'] !== 'race_prep') {
                    $hard[] = ['title' => self::title($item['type'], null), 'weekday' => $weekday];
                }
            }
        }

        return [
            'runs'         => $runs,
            'run_km'       => (int) round($km),
            'minutes'      => (int) (round($min / 5) * 5),
            'hours'        => self::hours((int) (round($min / 5) * 5)),
            'long_km'      => $long['km'] ?? null,
            'long_weekday' => $long['weekday'] ?? null,
            'hard'         => $hard,
        ];
    }

    private function planWeek(Event $event, CarbonImmutable $monday): ?array
    {
        if ($event->isOpen()) {
            return null;
        }
        $period = app(PeriodizationService::class);
        $began  = $period->planBegan($event);
        $race   = CarbonImmutable::parse($event->event_date->toDateString());
        $total  = (int) $began->diffInDays($race, false);
        if ($total <= 0) {
            return null;
        }
        $weeks = max(1, (int) ceil($total / 7));
        $done  = max(0, (int) $began->diffInDays($monday, false));

        return ['week' => min($weeks, intdiv($done, 7) + 1), 'weeks' => $weeks];
    }

    /** Was der Sonntag für den Grund einer Abweichung braucht. */
    private function inputs(User $user, Event $event, TrainingPlan $plan, CarbonImmutable $monday): array
    {
        $days = WeekAvailability::days($user, $monday, $plan);
        $profile = $user->runnerProfile;

        return [
            'days'    => array_map(fn ($d) => ['date' => $d['date'], 'available' => $d['available'], 'duration_min' => $d['duration_min']], $days),
            'paused'  => $profile ? array_values(array_filter(array_map(
                fn ($d) => $profile->isPausedOn(CarbonImmutable::parse($d['date'])) ? $d['date'] : null, $days
            ))) : [],
            'comeback' => $profile?->plan_comeback_key,
            // Wochenantwort und Stufe der Wochenkurve (beide nur mit Vorschau).
            'feel'     => \App\Models\WeekFeeling::answerFor($user->id, $monday->subWeek()),
            'step'     => \App\Services\PeriodizationService::volumeMark($event),
        ];
    }

    private function fingerprint(User $user, Event $event, TrainingPlan $plan, CarbonImmutable $monday): string
    {
        $profile = $user->runnerProfile;
        $overrides = array_filter(
            $plan->availability_overrides ?? [],
            fn ($k) => $k >= $monday->toDateString() && $k <= $monday->addDays(6)->toDateString(),
            ARRAY_FILTER_USE_KEY
        );

        return md5(json_encode([
            $plan->id, $overrides, $profile?->weekly_availability, $profile?->updated_at?->toIso8601String(),
            $event->event_date?->toDateString(), $event->plan_start_date?->toDateString(),
            CarbonImmutable::today()->toDateString(),
            \App\Models\WeekFeeling::answerFor($user->id, $monday->subWeek()), $event->volume_step,
            TrainingSession::currentFor($user)
                ->whereDate('planned_date', '>=', $monday->toDateString())
                ->whereDate('planned_date', '<=', $monday->addDays(6)->toDateString())
                ->max('updated_at'),
        ]));
    }

    /**
     * Die Abweichungen zwischen Vorschau und geschriebener Woche, mit Grund.
     *
     * @return list<array{label: string, text: string, dates: list<string>}>
     */
    private function changes(User $user, Event $event, array $first, array $written, CarbonImmutable $monday): array
    {
        $before = [];
        $after  = [];
        foreach ($first['days'] as $day) {
            $before[$day['date']] = $this->kinds($day['items']);
        }
        foreach ($written as $day) {
            $after[$day['date']] = $this->kinds($day['items']);
        }

        // Welche Art an welchen Tagen weggefallen bzw. dazugekommen ist.
        $gone = [];
        $came = [];
        foreach ($before as $date => $kinds) {
            foreach (array_diff($kinds, $after[$date] ?? []) as $kind) {
                $gone[$kind][] = $date;
            }
            foreach (array_diff($after[$date] ?? [], $kinds) as $kind) {
                $came[$kind][] = $date;
            }
        }

        $reason = $this->reason($user, $event, $first, $monday);
        $out    = [];

        // Einheiten, die der Athlet selbst (meist über den Coach) gesetzt hat:
        // nur sie tragen diesen Grund, der Rest folgt daraus (27.12.2026, Jan:
        // „Samstag fällt weg, weil du es mit dem Coach besprochen hast“ stand
        // da, obwohl er nur die Kraft verschoben hatte).
        $own      = $reason['own'] ?? [];
        $ownDates = array_values(array_unique(array_column($own, 'date')));
        $ownParts = [];
        $parts    = [];
        $effects  = [];
        $dates    = [];
        $day      = fn (string $d) => self::WEEKDAYS[CarbonImmutable::parse($d)->isoWeekday()];

        foreach ($came as $kind => $days) {
            foreach ($days as $date) {
                $dates[] = $date;
                $mine = collect($own)->first(fn ($o) => $o['date'] === $date && $o['kind'] === $kind);
                if ($mine) {
                    $how = match (true) {
                        $mine['coach'] && $mine['moved'] => 'hast du mit dem Coach verschoben',
                        $mine['coach']                   => 'hast du mit dem Coach besprochen',
                        $mine['moved']                   => 'hast du verschoben',
                        default                          => 'hast du selbst festgelegt',
                    };
                    $ownParts[] = self::PHRASES[$kind] . ' am ' . $day($date) . ' ' . $how;
                    continue;
                }
                // Nur wenn dieselbe Art an einem anderen Tag wegfiel, ist es ein
                // Umzug; sonst kam sie neu dazu (27.12.2026: Kraft dazu, nichts
                // weg, array_shift auf null warf einen 500 auf der Planseite).
                // Ein Tag, den eine selbst gesetzte Einheit belegt, gibt nichts
                // ab: was dort wegfiel, wurde verdrängt, nicht verschoben.
                $from = null;
                foreach ($gone[$kind] ?? [] as $i => $candidate) {
                    if (! in_array($candidate, $ownDates, true)) {
                        $from = $candidate;
                        unset($gone[$kind][$i]);
                        break;
                    }
                }
                if ($from) {
                    $dates[]   = $from;
                    $parts[]   = self::PHRASES[$kind] . ' auf ' . $day($date);
                    $effects[] = 'rückt ' . self::PHRASES[$kind] . ' vom ' . $day($from) . ' auf ' . $day($date);
                } else {
                    $parts[]   = self::PHRASES[$kind] . ' am ' . $day($date) . ' dazu';
                    $effects[] = 'kommt ' . self::PHRASES[$kind] . ' am ' . $day($date) . ' dazu';
                }
            }
        }
        $displaced = [];
        foreach ($gone as $kind => $days) {
            foreach ($days as $date) {
                $dates[] = $date;
                $parts[] = self::PHRASES[$kind] . ' am ' . $day($date) . ' fällt weg';
                $clause  = 'fällt ' . self::PHRASES[$kind] . ' am ' . $day($date) . ' weg';
                in_array($date, $ownDates, true) ? $displaced[] = $clause : $effects[] = $clause;
            }
        }
        $effects = array_merge($displaced, $effects);

        if ($parts || $ownParts) {
            $dates = array_values(array_unique($dates));
            sort($dates);
            if ($ownParts) {
                $text = self::upper(self::listing($ownParts)) . '.';
                if ($effects) {
                    $text .= ' Dadurch ' . self::listing($effects) . '.';
                }
            } else {
                // Selbst gesetzte Einheiten, die keine der Änderungen sind,
                // erklären sie nicht.
                $because = $own ? null : $reason['because'];
                $text = self::upper(implode(', ', $parts));
                $text .= $because ? ', ' . $because . '.' : '.';
                if ($reason['sentence']) {
                    $text .= ' ' . $reason['sentence'];
                } elseif ($own) {
                    $text .= ' Zone3 hat mit deinem Stand von Sonntag gerechnet.';
                }
            }
            $out[] = [
                'label' => implode(' · ', array_map(fn ($d) => self::SHORT[CarbonImmutable::parse($d)->isoWeekday()], $dates)),
                'text'  => $text,
                'dates' => $dates,
            ];
        }

        // Der lange Lauf in km, wenn er an seinem Tag blieb und sich deutlich geändert hat.
        $planned = $this->longRun($first['days']);
        $now     = $this->longRun($written);
        if ($planned && $now && $planned['date'] === $now['date'] && $planned['km'] > 0
            && abs($now['km'] - $planned['km']) / $planned['km'] > self::LONG_RUN_TOLERANCE) {
            $text = 'Langer Lauf ' . self::km($now['km']) . ' statt ca. ' . self::km($planned['km']) . ' km.';
            $text .= ' ' . ($reason['sentence'] ?: ($reason['because'] ? self::upper($reason['because']) . '.' : 'Zone3 hat mit deinem Stand von Sonntag gerechnet.'));
            $out[] = [
                'label' => self::SHORT[CarbonImmutable::parse($now['date'])->isoWeekday()],
                'text'  => trim($text),
                'dates' => [$now['date']],
            ];
        }

        return $out;
    }

    /** Die Arten eines Tages, die für den Vergleich zählen (Ruhe ist keine). */
    private function kinds(array $items): array
    {
        $kinds = [];
        foreach ($items as $item) {
            if ($item['type'] === 'rest') {
                continue;
            }
            $kinds[] = self::kind($item);
        }

        return array_values(array_unique($kinds));
    }

    /** Die Art eines Eintrags: Rad und Schwimmen nach Sport, sonst der Typ. */
    private static function kind(array $item): string
    {
        return match (true) {
            in_array($item['sport'] ?? null, TrainingSession::BIKE_SPORTS, true) => 'bike',
            in_array($item['sport'] ?? null, TrainingSession::SWIM_SPORTS, true) => 'swim',
            isset(self::PHRASES[$item['type']])                                  => $item['type'],
            default                                                              => 'cross_training',
        };
    }

    private function longRun(array $days): ?array
    {
        foreach ($days as $day) {
            foreach ($day['items'] as $item) {
                if ($item['long'] && $item['km']) {
                    return ['date' => $day['date'], 'km' => (float) $item['km']];
                }
            }
        }

        return null;
    }

    /**
     * Warum der Sonntag anders plant als der Donnerstag. Die erste Ursache,
     * die sich an den Daten zeigen lässt; sonst die ehrliche allgemeine.
     *
     * @return array{because: ?string, sentence: ?string}
     */
    private function reason(User $user, Event $event, array $first, CarbonImmutable $monday): array
    {
        // Frisch gelesen: im Plan-Job hängt am Konto womöglich noch der Plan
        // von vor dem Neubau.
        $now = WeekAvailability::days($user, $monday, $user->activeTrainingPlan()->first());
        $was = collect($first['inputs']['days'] ?? [])->keyBy('date');

        foreach ($now as $day) {
            $old = $was[$day['date']] ?? null;
            if ($old && $old['available'] && ! $day['available']) {
                return ['because' => 'weil du ' . self::WEEKDAYS[CarbonImmutable::parse($day['date'])->isoWeekday()] . ' gesperrt hast', 'sentence' => null];
            }
        }
        foreach ($now as $day) {
            $old = $was[$day['date']] ?? null;
            if ($old && ! $old['available'] && $day['available']) {
                return ['because' => 'weil du ' . self::WEEKDAYS[CarbonImmutable::parse($day['date'])->isoWeekday()] . ' freigegeben hast', 'sentence' => null];
            }
            if ($old && (int) $old['duration_min'] !== (int) $day['duration_min']) {
                return ['because' => 'weil du deine Zeiten geändert hast', 'sentence' => null];
            }
        }

        $profile = $user->runnerProfile;
        if ($profile) {
            foreach ($now as $day) {
                if ($profile->isPausedOn(CarbonImmutable::parse($day['date'])) && ! in_array($day['date'], $first['inputs']['paused'] ?? [], true)) {
                    return ['because' => 'wegen deiner Trainingspause', 'sentence' => null];
                }
            }
            if (($profile->fresh()->plan_comeback_key ?? null) !== ($first['inputs']['comeback'] ?? null)) {
                return ['because' => 'wegen deines Wiedereinstiegs', 'sentence' => null];
            }
        }

        // Die Antwort auf „Wie war deine Woche?“, gegeben nach der ersten Vorschau.
        $feel = \App\Models\WeekFeeling::answerFor($user->id, $monday->subWeek());
        if ($feel !== ($first['inputs']['feel'] ?? null)) {
            if ($feel === 'hard') {
                return ['because' => 'weil du die Woche zu hart fandest', 'sentence' => 'Du fandest die Woche zu hart.'];
            }
            if ($feel === 'easy') {
                return ['because' => 'weil du die Woche zu leicht fandest', 'sentence' => 'Du fandest die Woche zu leicht.'];
            }
        }

        if (empty($first['early_recovery']) && $event->fresh()?->early_recovery_week?->toDateString() === $monday->toDateString()) {
            $signals = count(app(FatigueCheck::class)->signals($user));
            $times   = [2 => 'zweimal', 3 => 'dreimal', 4 => 'viermal'][$signals] ?? 'mehrmals';

            return ['because' => 'weil die Woche zur Entlastung wird', 'sentence' => "Deine Werte der Uhr waren diese Woche {$times} auffällig."];
        }

        $since  = CarbonImmutable::parse($first['computed_at'] ?? $monday->subDays(4));
        $pinned = TrainingSession::currentFor($user)
            ->whereDate('planned_date', '>=', $monday->toDateString())
            ->whereDate('planned_date', '<=', $monday->addDays(6)->toDateString())
            ->where('pinned_at', '>=', $since)
            ->get(['id', 'planned_date', 'type', 'sport_type']);
        if ($pinned->isNotEmpty()) {
            $coachIds = [];
            foreach (CoachChange::where('user_id', $user->id)->whereNull('undone_at')->where('created_at', '>=', $since)->get() as $change) {
                $coachIds = array_merge($coachIds, array_column($change->before ?? [], 'id'), $change->created_ids ?? []);
            }
            $moved = SessionMove::where('user_id', $user->id)
                ->whereIn('training_session_id', $pinned->pluck('id'))
                ->where('created_at', '>=', $since)
                ->pluck('training_session_id')
                ->all();

            return ['because' => 'weil du es so mit dem Coach besprochen hast', 'sentence' => null, 'own' => $pinned->map(fn ($s) => [
                'date'  => $s->planned_date->toDateString(),
                'kind'  => self::kind(['type' => $s->type, 'sport' => $s->sport_type]),
                'coach' => in_array($s->id, $coachIds),
                'moved' => in_array($s->id, $moved),
            ])->values()->all()];
        }

        return ['because' => null, 'sentence' => 'Zone3 hat mit deinem Stand von Sonntag gerechnet.'];
    }

    /** „a, b und c“ */
    private static function listing(array $parts): string
    {
        $last = array_pop($parts);

        return $parts ? implode(', ', $parts) . ' und ' . $last : $last;
    }

    private function lastDay(Event $event, CarbonImmutable $monday): CarbonImmutable
    {
        $sunday = $monday->addDays(6);
        $race   = CarbonImmutable::parse($event->event_date->toDateString());

        return $race->lt($sunday) ? $race : $sunday;
    }

    private function store(Event $event, array $stored): void
    {
        // Ohne Modell-Hooks und ohne updated_at: die Vorschau ist keine
        // Änderung am Ziel (sonst zöge RacePaceRefresh los).
        DB::table('events')->where('id', $event->id)->update(['week_preview' => json_encode($stored)]);
        $event->setRawAttributes(array_merge($event->getAttributes(), ['week_preview' => json_encode($stored)]), true);
    }

    public static function title(string $type, ?string $sport): string
    {
        if (in_array($sport, TrainingSession::BIKE_SPORTS, true)) {
            return 'Rad';
        }
        if (in_array($sport, TrainingSession::SWIM_SPORTS, true)) {
            return 'Schwimmen';
        }

        return match ($type) {
            'easy_run'        => 'Locker',
            'tempo_run'       => 'Tempolauf',
            'interval'        => 'Intervalle',
            'long_run'        => 'Langer Lauf',
            'progressive_run' => 'Steigerungslauf',
            'test_run'        => 'Test',
            'race_prep'       => 'Rennen',
            'strength'        => 'Kraft',
            'core'            => 'Rumpf',
            'mobility'        => 'Mobilität',
            'rest'            => 'Ruhe',
            default           => 'Training',
        };
    }

    private static function hours(int $minutes): string
    {
        return intdiv($minutes, 60) . ':' . str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT);
    }

    private static function km(float $km): string
    {
        return str_replace('.', ',', (string) round($km, $km < 10 ? 1 : 0));
    }

    private static function upper(string $text): string
    {
        return mb_strtoupper(mb_substr($text, 0, 1)) . mb_substr($text, 1);
    }
}
