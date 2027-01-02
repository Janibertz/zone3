<?php

namespace App\Services\Plan;

use App\Models\CoachChange;
use App\Models\Event;
use App\Models\TrainingSession;
use App\Models\WeekFeeling;
use App\Services\PeriodizationService;
use App\Services\ReturnToRunService;
use App\Services\Run\RunWorkouts;
use App\Services\WeeklyPatternService;
use Carbon\CarbonImmutable;

/**
 * „Warum heute?“ (Schritt 6, Teil A, nur mit Vorschau): warum eine geplante
 * Laufeinheit an ihrem Tag so aussieht, in höchstens vier Zeilen.
 *
 * Die eine Stelle dafür. Sie liest nur, was gespeichert ist (die Woche aus
 * {@see TrainingWeek}) und die Regel der Woche ({@see PeriodizationService::forWeek()}),
 * baut kein Gerüst und ruft kein Modell. So kann kein Satz dem Plan
 * widersprechen: er nennt, was steht, und die Regel, nach der es steht.
 * Jede Zahl im Text kommt aus einer Konstante oder aus der Datenbank.
 *
 * Reihenfolge der Zeilen: Woche/Phase (immer), Platz in der Woche, Anteil
 * hart bzw. Tempo, Ziel. Eine gepinnte Einheit bekommt nur Woche und Ziel
 * (Jan, 02.01.2027: „eingetragen von dir / vom Coach“).
 */
class SessionReasons
{
    private const WEEKDAYS = [1 => 'Montag', 2 => 'Dienstag', 3 => 'Mittwoch', 4 => 'Donnerstag', 5 => 'Freitag', 6 => 'Samstag', 7 => 'Sonntag'];

    private const SHORT_DAYS = [1 => 'Mo', 2 => 'Di', 3 => 'Mi', 4 => 'Do', 5 => 'Fr', 6 => 'Sa', 7 => 'So'];

    /**
     * Der feste Satz je Phase — er sagt nur, was das Gerüst in der Phase tut.
     * Grundlage: eine harte Einheit, Schwelle oder Fahrtspiel/Bergintervalle
     * im Wechsel (`RunWorkouts::PHASES`); erst Aufbau und Spitze erlauben zwei.
     */
    private const PHASE_TEXT = [
        'base'      => 'Ausdauer zuerst: höchstens eine harte Einheit in der Woche.',
        'build'     => 'Der Umfang wächst, bis zu zwei harte Einheiten in der Woche.',
        'peak'      => 'Die längsten Läufe des Plans, mit Abschnitten im Renntempo.',
        'taper'     => 'Weniger Umfang, die Intensität bleibt.',
        'race_week' => 'Die Woche vor dem Rennen.',
    ];

    /**
     * Dasselbe im norwegischen Modell: Schwellentage statt Intervalle, der
     * lange Lauf bleibt locker (siehe „Norwegisches Modell“ in CLAUDE.md).
     */
    private const PHASE_TEXT_NORWEGIAN = [
        'base'      => 'Ausdauer zuerst: ein Schwellentag, keine schnelle Einheit.',
        'build'     => 'Zwei Schwellentage und eine kurze schnelle Einheit, der Rest locker.',
        'peak'      => 'Zwei Schwellentage und eine kurze schnelle Einheit, der lange Lauf bleibt locker.',
        'taper'     => 'Weniger Umfang, die Intensität bleibt.',
        'race_week' => 'Die Woche vor dem Rennen, ein Schwellentag.',
    ];

    public function __construct(
        private readonly PeriodizationService $periods,
        private readonly TrainingWeek $week,
    ) {}

    /**
     * @return array{title: string, rows: list<array>, source: string}|null
     */
    public function for(TrainingSession $s): ?array
    {
        $user = $s->user;
        if (! $user || ! $user->seesPreview()) {
            return null;
        }
        if ($s->status !== 'planned' || ! $s->isRun() || $s->type === 'race_prep' || ! $s->planned_date) {
            return null;
        }

        $plan = $user->activeTrainingPlan;
        if (! $plan || (int) $s->training_plan_id !== (int) $plan->id) {
            return null;
        }
        $event = $plan->event;
        if (! $event || $event->isTriathlon()) {
            return null;
        }

        $day    = CarbonImmutable::parse($s->planned_date->toDateString())->startOfDay();
        $monday = $day->startOfWeek();
        $period = $this->periods->forWeek($event, $monday);
        $week   = $this->week->week($user, $day);

        $fixed  = $s->isFixedAppointment() && ! $s->carriesOwnWorkout();
        $pinned = $s->pinned_at !== null && ! $fixed;

        $rows = [$this->phaseRow($s, $event, $period, $day, $pinned, $fixed)];

        if (! $pinned) {
            $rows[] = $this->weekRow($s, $week, $day);
            if (! $fixed) {
                $third = $this->hardRow($s, $week, $day) ?? $this->paceRow($s);
                if ($third) {
                    $rows[] = $third;
                }
            }
        }

        $goal = $this->goalRow($event, $day);
        if ($goal) {
            $rows[] = $goal;
        }

        $rows = array_values(array_filter($rows));

        return [
            'title'  => $day->eq(CarbonImmutable::today()) ? 'Warum heute?' : 'Warum am ' . self::WEEKDAYS[$day->dayOfWeekIso] . '?',
            'rows'   => array_slice($rows, 0, 4),
            'source' => 'Aus deinem Plan und den Regeln dieser Woche, ohne KI.',
        ];
    }

    // ── Zeile 1: Woche und Phase ─────────────────────────────────────────

    private function phaseRow(TrainingSession $s, Event $event, array $period, CarbonImmutable $day, bool $pinned, bool $fixed): array
    {
        $progress = $this->periods->progressOn($event, $day);
        $badge    = $progress ? $progress['week'] . '/' . $progress['weeks'] : null;
        $where    = $progress ? $period['label'] . ', Woche ' . $progress['week'] . ' von ' . $progress['weeks'] : $period['label'];

        if ($fixed) {
            return $this->row('phase', $badge, 'Dein fester Termin', 'Den Ablauf gibt dein Termin vor. ' . $where . '.');
        }

        if ($pinned) {
            $text = $this->byCoach($s)
                ? 'Vom Coach eingetragen, der Plan plant drumherum.'
                : 'Von dir oder dem Coach festgelegt, der Plan plant drumherum.';

            return $this->row('phase', $badge, $where, $text);
        }

        $user = $s->user;

        if ($s->isIntroRun()) {
            return $this->row('phase', $badge, 'Dein Kennenlernlauf', \App\Services\Plan\IntroRun::text($user));
        }

        if ($s->comeback_key) {
            // Die Stufe von heute gilt nur für die Einheit von heute; eine
            // spätere nennt nur ihre eigene Dauer (Stufen zählen gelaufene Läufe).
            $step  = app(ReturnToRunService::class)->forPlan($user);
            $head  = 'Wiedereinstieg nach ' . ($step['trigger_label'] ?? 'der Pause');
            $today = $day->isSameDay(CarbonImmutable::today());
            if ($today && $step && ! empty($step['step'])) {
                $text = 'Stufe ' . $step['step'] . ' von ' . ReturnToRunService::TOTAL_STEPS
                    . (! empty($step['max_min']) ? ', höchstens ' . $step['max_min'] . ' min.' : '.');

                return $this->row('phase', $step['step'] . '/' . ReturnToRunService::TOTAL_STEPS, $head, $text);
            }
            if ($step || ! $today) {
                $minutes = (int) ($s->duration_min ?? 0);

                return $this->row('phase', null, $head, 'Kurz und locker'
                    . ($minutes > 0 ? ', diese Einheit ' . $minutes . ' min.' : '.'));
            }
        }

        $recovery = app(RaceRecovery::class)->on($user, $day);
        if ($recovery) {
            $text = 'Tag ' . $recovery['day'] . ' von ' . $recovery['of'] . ', nur locker'
                . ($recovery['state'] === RaceRecovery::STATE_SHORT ? ', höchstens ' . RaceRecovery::SHORT_MAX_MIN . ' min.' : '.');

            return $this->row('phase', $recovery['day'] . '/' . $recovery['of'], 'Erholung nach ' . $recovery['race'], $text);
        }

        $pct = (int) round((float) $period['volume_factor'] * 100);

        $norwegian = $user->runnerProfile?->trainingModelOn($day->toDateString()) === 'norwegian';
        $texts     = $norwegian ? self::PHASE_TEXT_NORWEGIAN : self::PHASE_TEXT;

        if (in_array($period['phase'], ['race_week', 'taper'], true)) {
            return $this->row('phase', $pct . ' %', $where,
                'Rund ' . $pct . ' % des Umfangs deiner stärksten Woche. ' . $texts[$period['phase']]);
        }

        if ($period['recovery'] ?? false) {
            $share = (float) $period['volume_factor'] === PeriodizationService::RECOVERY_FACTOR && PeriodizationService::RECOVERY_FACTOR === 0.5
                ? 'halb so viel Laufen wie sonst'
                : 'rund ' . $pct . ' % des Laufumfangs';
            $early = $event->early_recovery_week
                && CarbonImmutable::parse($event->early_recovery_week->toDateString())->startOfWeek()->eq($day->startOfWeek());

            return $this->row('phase', $pct . ' %', 'Entlastungswoche',
                'Diese Woche ' . $share . ', ' . ($norwegian
                    ? 'ein Schwellentag ohne schnelle Einheit'
                    : 'höchstens ' . ((int) $period['max_hard'] === 1 ? 'eine harte Einheit' : $period['max_hard'] . ' harte Einheiten'))
                . ($early ? '. Vorgezogen, weil Uhr oder Tagesform Ermüdung zeigten.' : '.'));
        }

        $feel = $period['feel'] ?? 'none';
        if ($feel !== 'none') {
            $effect = WeekFeeling::effectFor($event, $day->startOfWeek());
            if ($effect['kind'] === 'easier') {
                return $this->row('phase', $badge, $where, 'Du fandest die Woche davor zu hart: diese Woche etwas weniger'
                    . ((int) $effect['max_hard_delta'] < 0 ? ', eine harte Einheit weniger.' : '.'));
            }
            if ($effect['kind'] === 'harder') {
                return $this->row('phase', $badge, $where, 'Du fandest die Woche davor zu leicht: diese Woche darf etwas mehr kommen.');
            }
        }

        $text = $event->isOpen()
            ? $this->openText($event, $period, $texts)
            : ($texts[$period['phase']] ?? '');

        return $this->row('phase', $badge, $where, $text);
    }

    private function openText(Event $event, array $period, array $texts): string
    {
        return match ($event->open_focus) {
            'maintain' => 'Fit bleiben: der Umfang bleibt, wie er ist.',
            'base'     => 'Wieder anfangen: vor allem locker.',
            default    => $texts[$period['phase']] ?? '',
        };
    }

    /** Hat der Coach die Einheit eingetragen (ein Paket aus `coach_changes`)? */
    private function byCoach(TrainingSession $s): bool
    {
        return CoachChange::where('user_id', $s->user_id)
            ->whereNull('undone_at')
            ->latest('id')->limit(200)->get(['created_ids', 'before'])
            ->contains(function (CoachChange $c) use ($s) {
                if (in_array($s->id, array_map('intval', (array) $c->created_ids), true)) {
                    return true;
                }

                return collect((array) $c->before)->contains(fn ($row) => (int) ($row['id'] ?? 0) === (int) $s->id);
            });
    }

    // ── Zeile 2: Platz in der Woche ──────────────────────────────────────

    private function weekRow(TrainingSession $s, array $week, CarbonImmutable $day): array
    {
        $parts = [];
        $yesterday = $this->mainOn($s, $day->subDay());
        $tomorrow  = $this->mainOn($s, $day->addDay());

        if ($yesterday && $this->isHard($yesterday)) {
            $parts[] = 'Gestern: ' . $this->label($yesterday) . '.';
        } elseif (! $yesterday) {
            $other   = $this->otherOn($s, $day->subDay());
            $parts[] = $other ? 'Gestern: ' . $other . '.' : 'Davor frei.';
        }

        if ($tomorrow && $tomorrow->type === 'long_run') {
            $parts[] = 'Morgen der lange Lauf' . ($this->km($tomorrow) ? ' (' . $this->km($tomorrow) . ' km).' : '.');
        } elseif ($tomorrow && $this->isHard($tomorrow)) {
            $parts[] = 'Morgen: ' . $this->label($tomorrow) . '.';
        } elseif (! $tomorrow) {
            $other   = $this->otherOn($s, $day->addDay());
            $parts[] = $other ? 'Morgen: ' . $other . '.' : 'Danach frei.';
        }

        // Der lange Lauf der Woche, wenn er nicht heute, gestern oder morgen steht.
        if ($s->type !== 'long_run') {
            foreach ($week['days'] as $d) {
                foreach ($d['items'] as $item) {
                    $other = $item['session'] ?? null;
                    if (! $other || $other->type !== 'long_run' || $item['status'] === 'appointment') {
                        continue;
                    }
                    $date = CarbonImmutable::parse($item['date']);
                    if (abs($date->diffInDays($day, false)) <= 1) {
                        continue;
                    }
                    $km = $this->km($other);
                    $parts[] = self::WEEKDAYS[$date->dayOfWeekIso] . ($km ? ' ' . $km . ' km' : '') . ' langer Lauf.';
                    break 2;
                }
            }
        }

        // Gestern und morgen ruhig, kein langer Lauf woanders: dann die beiden
        // Tage nennen statt einer leeren Zeile.
        if ($parts === [] && $yesterday && $tomorrow) {
            $parts[] = 'Gestern: ' . $this->label($yesterday) . '. Morgen: ' . $this->label($tomorrow) . '.';
        }

        $bars = [];
        foreach ($week['days'] as $d) {
            $date  = CarbonImmutable::parse($d['date']);
            $items = array_values(array_filter($d['items'], fn ($i) => $i['type'] !== 'rest'));
            $main  = $items[0] ?? null;
            $bars[] = [
                'day'        => self::SHORT_DAYS[$date->dayOfWeekIso],
                'minutes'    => (int) array_sum(array_map(fn ($i) => (int) ($i['duration_min'] ?? 0), $items)),
                'type'       => $main['type'] ?? null,
                'sport_type' => $main['sport_type'] ?? null,
                'done'       => $main && $main['status'] === 'completed',
                'this'       => $date->eq($day),
            ];
        }

        return $this->row('week', self::SHORT_DAYS[$day->dayOfWeekIso], 'Dein Platz in der Woche', implode(' ', $parts), ['bars' => $bars]);
    }

    /** Die wichtigste Laufeinheit an einem Tag (ohne Ruhetage, ohne ausgelassene), oder null. */
    private function mainOn(TrainingSession $s, CarbonImmutable $date): ?TrainingSession
    {
        return $this->week->query($s->user)
            ->whereDate('planned_date', $date->toDateString())
            ->where('status', '!=', 'skipped')
            ->where('type', '!=', 'rest')
            ->get()
            ->filter(fn (TrainingSession $t) => $t->isRun())
            ->sortByDesc(fn (TrainingSession $t) => $t->type === 'long_run' ? 2 : ($this->isHard($t) ? 1 : 0))
            ->first();
    }

    /**
     * Was an einem Tag ohne Lauf steht (Rad, Schwimmen, Kraft), als Wort;
     * null nur, wenn der Tag wirklich frei ist (Ruhetag oder nichts).
     */
    private function otherOn(TrainingSession $s, CarbonImmutable $date): ?string
    {
        $names = $this->week->query($s->user)
            ->whereDate('planned_date', $date->toDateString())
            ->where('status', '!=', 'skipped')
            ->where('type', '!=', 'rest')
            ->orderBy('sort_order')
            ->get()
            ->map(fn (TrainingSession $t) => match (true) {
                in_array($t->sport_type, TrainingSession::BIKE_SPORTS, true) => 'Rad',
                $t->type === 'cross_training' && $t->sport_type !== null    => $t->sportLabel(),
                default => TrainingSession::TYPE_LABELS[$t->type] ?? $t->title,
            })
            ->filter()->unique()->values();

        return $names->isEmpty() ? null : $names->implode(' und ');
    }

    private function isHard(TrainingSession $t): bool
    {
        return in_array($t->type, WeeklyPatternService::HARD_TYPES, true) || $t->type === 'race_prep';
    }

    private function label(TrainingSession $t): string
    {
        return TrainingSession::TYPE_LABELS[$t->type] ?? $t->title ?? 'Einheit';
    }

    private function km(TrainingSession $t): ?string
    {
        $km = TrainingWeek::plannedKm($t);

        return $km > 0 ? str_replace('.', ',', (string) round($km, 1)) : null;
    }

    // ── Zeile 3: Anteil hart oder Tempo ──────────────────────────────────

    /** Harte Minuten einer Einheit aus den gespeicherten Schritten (Belastung ab Zone 3). */
    public static function hardMinutes(TrainingSession $t): float
    {
        if (! in_array($t->type, WeeklyPatternService::HARD_TYPES, true) && $t->type !== 'long_run') {
            return 0.0;
        }

        $sum = 0.0;
        foreach ((array) $t->steps as $step) {
            if (($step['type'] ?? null) !== 'work' || (int) ($step['zone'] ?? 0) < 3) {
                continue;
            }
            $sum += (float) ($step['duration_min'] ?? 0) * max(1, (int) ($step['repetitions'] ?? 1));
        }

        return $sum;
    }

    /** Laufminuten einer Einheit: aus den Schritten, sonst die Dauer. */
    public static function runMinutes(TrainingSession $t): float
    {
        $steps = (array) $t->steps;

        return $steps !== [] ? app(RunWorkouts::class)->totalMinutes($steps) : (float) ($t->duration_min ?? 0);
    }

    private function hardRow(TrainingSession $s, array $week, CarbonImmutable $day): ?array
    {
        if (self::hardMinutes($s) <= 0) {
            return null;
        }

        $hard  = 0.0;
        $total = 0.0;
        foreach ($week['days'] as $d) {
            foreach ($d['items'] as $item) {
                $t = $item['session'] ?? null;
                if (! $t || ! $t->isRun() || $t->type === 'race_prep') {
                    continue;
                }
                $hard  += self::hardMinutes($t);
                $total += self::runMinutes($t);
            }
        }
        if ($total <= 0) {
            return null;
        }

        $pct        = (int) round($hard / $total * 100);
        $norwegian  = $s->user->runnerProfile?->trainingModelOn($day->toDateString()) === 'norwegian';

        if ($norwegian) {
            $sub  = (int) round(WeeklyPatternService::SUB_THRESHOLD_SHARE * 100);
            $fast = (int) round(WeeklyPatternService::FAST_SHARE * 100);

            return $this->row('hard', $pct . ' %', 'Norwegisches Modell',
                'Diese Woche ' . (int) round($hard) . ' von ' . (int) round($total) . ' min im Bereich der Schwelle oder schneller. '
                . 'Die Grenze: höchstens ' . $sub . ' % Sub-Schwelle und ' . $fast . ' % schneller als die Schwelle.',
                ['meter' => ['value' => $pct, 'limit' => $sub + $fast]]);
        }

        $limit = (int) round(WeeklyPatternService::HARD_SHARE * 100);

        return $this->row('hard', $pct . ' %', 'Anteil hart diese Woche',
            (int) round($hard) . ' von ' . (int) round($total) . ' min Laufzeit sind hart. Die Grenze liegt bei ' . $limit . ' %, der Rest ist locker.',
            ['meter' => ['value' => $pct, 'limit' => $limit]]);
    }

    private function paceRow(TrainingSession $s): ?array
    {
        $main = collect((array) $s->steps)->first(fn ($step) => ($step['type'] ?? null) === 'work' && ! empty($step['pace_target']));
        if (! $main) {
            return null;
        }
        $pace = str_replace('-', '–', preg_replace('/\s*(min)?\s*\/\s*km\.?\s*$/i', '', (string) $main['pace_target']));

        return $this->row('pace', 'Z' . (int) ($main['zone'] ?? 2), 'Tempo ' . $pace . ' /km',
            'Locker heißt: du kannst dabei in ganzen Sätzen sprechen. Lieber langsamer als schneller.');
    }

    // ── Zeile 4: Ziel ────────────────────────────────────────────────────

    private function goalRow(Event $event, CarbonImmutable $day): ?array
    {
        $end  = CarbonImmutable::parse($event->event_date->toDateString());
        $left = (int) $day->diffInDays($end, false);
        if ($left < 0) {
            return null;
        }

        $segments = $this->periods->segments($event, $day);
        $next     = '';
        if (count($segments) > 1) {
            $from = $day->addDays((int) $segments[0]['days']);
            $next = ' Ab ' . $from->format('d.m.') . ' ' . PeriodizationService::label($segments[1]['key']) . '.';
        }

        if ($event->isOpen()) {
            $text = 'Block ' . max(1, (int) $event->block_number) . ' endet am ' . $end->format('d.m.')
                . ($event->open_test ? ' mit dem 5-km-Test.' : '.') . $next;

            return $this->row('goal', $left . ' T', 'Noch ' . $left . ' ' . ($left === 1 ? 'Tag' : 'Tage') . ' im Block', $text);
        }

        $text = trim($next);
        if (PeriodizationService::stepApplies($event)) {
            $step = $event->volumeStep();
            $text = trim($text . ' Stufe ' . Event::VOLUME_STEP_LABELS[$step] . ': +'
                . Event::VOLUME_STEPS[$step] . ' % je Belastungswoche.');
        }

        return $this->row('goal', $left . ' T', 'Noch ' . $left . ' ' . ($left === 1 ? 'Tag' : 'Tage') . ' bis ' . $event->name, $text);
    }

    private function row(string $key, ?string $badge, string $head, string $text, array $extra = []): array
    {
        return ['key' => $key, 'badge' => $badge, 'head' => self::keepUnits($head), 'text' => self::keepUnits($text)] + $extra;
    }

    /**
     * Zahl und Einheit bleiben zusammen (geschütztes Leerzeichen), damit
     * „20 %“ bei 320 px nicht zwischen 20 und % bricht — wie `keepUnits()`
     * in `useFormat.js`.
     */
    public static function keepUnits(string $text): string
    {
        return (string) preg_replace('/(\d) (?=(%|km|min|h|\/km|T)(?![\p{L}]))/u', "$1\u{00A0}", $text);
    }
}
