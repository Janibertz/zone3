<?php

namespace App\Services\Plan;

use App\Models\Activity;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\PaceFormat;
use App\Services\PeriodizationService;
use App\Services\RacePredictionService;
use Carbon\CarbonImmutable;

/**
 * Der erste Plan eines Kontos entsteht ohne Interview (Jan, 04.12.2026,
 * Design-Prüfung: 18 Bildschirme bis zum Plan, das Interview fragte die Zeit
 * ein zweites Mal). Das Onboarding hat Ziel und Zeit gerade erst gefragt;
 * das Interview kommt ab dem zweiten Plan, wenn es etwas zu besprechen gibt
 * (Rückblick, Ausfälle, was sich geändert hat).
 *
 * Diese Klasse sagt, **ob** ein Plan der erste ist, und liefert, was die
 * Seite „Dein Plan steht“ zeigt: drei Zeilen dazu, woraus der Plan gebaut
 * ist, und die erste Woche. Alles aus den Daten, kein Modellaufruf.
 */
class FirstPlan
{
    /** So lange nach dem ersten Plan zeigt die Seite noch „Dein Plan steht“. */
    private const FRESH_HOURS = 24;

    private const DAYS = [
        'monday'    => ['Mo', 'Montag'],
        'tuesday'   => ['Di', 'Dienstag'],
        'wednesday' => ['Mi', 'Mittwoch'],
        'thursday'  => ['Do', 'Donnerstag'],
        'friday'    => ['Fr', 'Freitag'],
        'saturday'  => ['Sa', 'Samstag'],
        'sunday'    => ['So', 'Sonntag'],
    ];

    public function __construct(
        private TrainingWeek $week,
        private RacePredictionService $prediction,
        private PeriodizationService $periods,
    ) {}

    /** Hat dieses Konto noch nie einen Plan gehabt? */
    public static function pending(User $user): bool
    {
        return $user->first_plan_at === null;
    }

    /** Der erste Plan steht seit Kurzem — die Seite darf ihn noch feiern. */
    public static function fresh(User $user): bool
    {
        return $user->first_plan_at !== null
            && $user->first_plan_at->gt(now()->subHours(self::FRESH_HOURS));
    }

    /**
     * Woraus der Plan gebaut ist: Form, Zeit, Weg zum Ziel.
     *
     * @return list<array{key: string, title: string, detail: string}>
     */
    public function rows(User $user, Event $event): array
    {
        return array_values(array_filter([
            $this->formRow($user, $event),
            $this->timeRow($user),
            $this->pathRow($event),
        ]));
    }

    /**
     * Die Einheiten der ersten sieben Tage, ohne Ruhetage.
     *
     * @return list<array<string, mixed>>
     */
    public function firstWeek(User $user, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();

        return $this->week->sessions($user, $today, $today->addDays(6))
            ->filter(fn (TrainingSession $s) => $s->type !== 'rest')
            ->map(fn (TrainingSession $s) => [
                'id'           => $s->id,
                'date'         => $s->planned_date->toDateString(),
                'day'          => $s->planned_date->isSameDay($today)
                    ? 'Heute'
                    : self::DAYS[strtolower($s->planned_date->englishDayOfWeek)][0],
                'today'        => $s->planned_date->isSameDay($today),
                'type'         => $s->type,
                'run'          => $s->isRun(),
                'sport_label'  => $s->isRun() || $s->sport_type === null ? null : $s->sportLabel(),
                'sport_type'   => $s->sport_type,
                'title'        => $s->title,
                'day_part'     => $s->dayPartLabel(),
                'intro'        => $s->isIntroRun(),
                'distance_km'  => $s->distance_km !== null ? round((float) $s->distance_km, 1) : null,
                'duration_min' => $s->duration_min !== null ? (int) $s->duration_min : null,
            ])
            ->values()
            ->all();
    }

    /**
     * Ein Satz des Coaches zur ersten Einheit. Steht der Kennenlernlauf in
     * der Woche, ist es dessen Satz ({@see IntroRun::text()}) in der Ich-Form
     * (er steht in der Sprechblase des Coaches) — derselbe Inhalt wie auf
     * Heute, nichts, was der Plan nicht hält.
     *
     * @param  list<array<string, mixed>>  $week
     */
    public function sentence(User $user, array $week): ?string
    {
        $first = $week[0] ?? null;
        if (! $first) {
            return null;
        }

        $when = $first['today'] ? 'Heute' : 'Am '.self::DAYS[strtolower(CarbonImmutable::parse($first['date'])->englishDayOfWeek)][1];

        if ($first['intro']) {
            $minutes = $first['duration_min'] ? ' nur '.$first['duration_min'].' Minuten' : '';

            return "{$when}{$minutes}: ".lcfirst(IntroRun::text($user, spoken: true));
        }

        return "{$when} geht es los. Alles Weitere steht jeden Tag auf Heute.";
    }

    private function formRow(User $user, Event $event): array
    {
        $info = $user->runnerProfile?->vdotInfo();

        if (! $info || empty($info['value'])) {
            return [
                'key'    => 'form',
                'title'  => 'Tempo nach Gefühl',
                'detail' => 'Tempovorgaben kommen, sobald Läufe von deiner Uhr da sind oder du eine Bestzeit einträgst.',
            ];
        }

        // Ohne Rennen zählt die Prognose für 5 km, wie auf der Planseite.
        $distance = $event->isOpen() ? '5km' : $event->race_distance;
        $forecast = $this->prediction->forVdot((float) $info['value'], $distance, $event->isOpen() ? null : $event->race_km);
        $name     = RacePredictionService::ANCHORS[$distance]['label'] ?? $event->distance_label;

        return [
            'key'    => 'form',
            'title'  => 'Form geschätzt',
            'detail' => implode(' · ', array_filter([
                $info['label'] ?? null,
                $forecast ? "Prognose {$name} {$forecast['time']}" : null,
            ])),
        ];
    }

    private function timeRow(User $user): ?array
    {
        $grid = (array) ($user->runnerProfile?->weekly_availability ?? []);

        $days    = [];
        $minutes = 0;
        foreach (self::DAYS as $key => [$short]) {
            if (! empty($grid[$key]['available'])) {
                $days[]   = $short;
                $minutes += (int) ($grid[$key]['duration_min'] ?? 0);
            }
        }

        if ($days === []) {
            return null;
        }

        $hours = round($minutes / 60, 1);
        $long  = $this->longRunDay($user);

        return [
            'key'    => 'time',
            'title'  => (count($days) === 1 ? '1 Tag' : count($days).' Tage').', '
                .($hours == 1.0 ? '1 Stunde' : self::number($hours).' Stunden'),
            'detail' => implode(' · ', array_filter([
                implode(', ', $days),
                $long ? "langer Lauf {$long}" : null,
            ])),
        ];
    }

    private function pathRow(Event $event): array
    {
        if ($event->isOpen()) {
            return [
                'key'    => 'path',
                'title'  => 'Zwölf Wochen im Block',
                'detail' => 'Drei Wochen Belastung, eine leichter'
                    .($event->open_test ? ' · am Ende ein 5-km-Test' : ''),
            ];
        }

        $weeks  = max(1, (int) ceil(max(0, (int) $event->days_until) / 7));
        $phases = array_map(
            fn (array $s) => PeriodizationService::label($s['key']),
            $this->periods->segments($event),
        );

        return [
            'key'    => 'path',
            'title'  => ($weeks === 1 ? '1 Woche' : $weeks.' Wochen').' rückwärts vom Renntag',
            'detail' => implode(', ', array_values(array_unique($phases))),
        ];
    }

    /** Der Wochentag des ersten langen Laufs im Plan, ausgeschrieben. */
    private function longRunDay(User $user): ?string
    {
        $today = CarbonImmutable::today();

        $long = $this->week->query($user)
            ->where('type', 'long_run')
            ->where('status', 'planned')
            ->whereDate('planned_date', '>=', $today->toDateString())
            ->orderBy('planned_date')
            ->first();

        return $long ? self::DAYS[strtolower($long->planned_date->englishDayOfWeek)][1] : null;
    }

    // ── Passt / Ändern (Schritt 6, nur mit Vorschau) ──────────────────────

    /** So weit zurück zählt „Deine Läufe“. */
    public const RUNS_DAYS = 28;

    /** Die Stufen der Startangabe ohne Läufe, wie im Onboarding. */
    public const LEVEL_LABELS = [
        'none'   => 'Noch gar nicht',
        'upto10' => 'Bis 10 km',
        '10to25' => '10–25 km',
        '25to40' => '25–40 km',
        'more'   => 'Mehr',
    ];

    /**
     * Die drei Karten auf „Dein Plan steht“: woraus der Plan gebaut ist, mit
     * „Passt“ und „Ändern“ (enduco Schritt 6, Jan 02.01.2027, nur mit
     * Vorschau). Jede Karte trägt ihren Zustand aus `events.first_plan_check`
     * (offen, `ok`, `changed`). Alles aus den gespeicherten Daten, kein Modell.
     *
     * @return list<array<string, mixed>>
     */
    public function readings(User $user, Event $event): array
    {
        if ($event->isTriathlon()) {
            return []; // nie im Triathlonplan (Jan, Antwort 10)
        }

        $checks = (array) ($event->first_plan_check ?? []);
        $state  = fn (string $key) => $checks[$key]['state'] ?? null;

        // Zahl und Einheit bleiben zusammen, auch bei 320 px.
        $keep = fn (?array $card) => $card === null ? null : array_merge($card, array_map(
            fn ($v) => SessionReasons::keepUnits((string) $v),
            array_intersect_key($card, array_flip(['value', 'detail'])),
        ));

        return array_values(array_filter(array_map($keep, [
            ($runs = $this->runsReading($user)) ? $runs + ['state' => $state('runs')] : null,
            ($start = $this->startReading($user, $event, $runs !== null)) ? $start + ['state' => $state('start')] : null,
            $this->thresholdReading($user, $event) + ['state' => $state('threshold')],
        ])));
    }

    /**
     * Die erste volle Planwoche, wie sie gespeichert ist: Lauf-Minuten und
     * Lauf-Kilometer (ohne Ausgelassenes), oder null ohne Läufe darin.
     *
     * @return array{monday: CarbonImmutable, minutes: int, km: float}|null
     */
    public function startWeek(User $user, Event $event): ?array
    {
        $monday = StartWeek::firstFullWeek($event);
        $runs   = $this->week->sessions($user, $monday, $monday->addDays(6))
            ->filter(fn (TrainingSession $s) => $s->isRun() && $s->status !== 'skipped');

        $minutes = (int) $runs->sum(fn (TrainingSession $s) => (int) ($s->duration_min ?? 0));
        if ($runs->isEmpty() || $minutes <= 0) {
            return null;
        }

        return [
            'monday'  => $monday,
            'minutes' => $minutes,
            'km'      => round((float) $runs->sum(fn (TrainingSession $s) => (float) ($s->distance_km ?? 0)), 1),
        ];
    }

    /**
     * Der Ausgangspunkt für „Ändern“: die Woche, die zuerst gezeigt wurde
     * (gemerkt beim ersten Ändern), sonst die gespeicherte. Die Grenzen
     * 60 % und +10 % gelten immer zu ihr, nie zu einer schon geänderten.
     *
     * @return array{minutes: int, km: float}|null
     */
    public function startBase(User $user, Event $event): ?array
    {
        $base = $event->first_plan_check['start']['base'] ?? null;
        if (is_array($base) && ! empty($base['minutes'])) {
            return ['minutes' => (int) $base['minutes'], 'km' => (float) ($base['km'] ?? 0)];
        }

        $week = $this->startWeek($user, $event);

        return $week ? ['minutes' => $week['minutes'], 'km' => $week['km']] : null;
    }

    /**
     * Welche Minuten „Ändern“ erlaubt: in 15-min-Schritten von der gezeigten
     * Woche, nach unten bis 60 %, nach oben höchstens +10 % (Jan). Die Grenzen
     * selbst sind erreichbar: der letzte Schritt endet genau auf ihnen. Die
     * Schritte liegen auf dem Raster der gezeigten Woche (Basis ± k · 15),
     * damit man von einer Grenze aus wieder genau auf sie zurückkommt
     * ({@see startAllowed()}).
     *
     * @return array{min: int, max: int, step: int}
     */
    public static function startLimits(int $base): array
    {
        $step = StartWeek::STEP_MIN;

        return [
            'min'  => (int) ceil(round($base * StartWeek::MIN_SHARE, 6)),
            'max'  => (int) floor(round($base * StartWeek::MAX_SHARE, 6)),
            'step' => $step,
        ];
    }

    /**
     * Ist das eine Zahl, die der Regler liefern kann? Eine Grenze oder ein
     * Punkt auf dem Raster der gezeigten Woche dazwischen.
     */
    public static function startAllowed(int $base, int $minutes): bool
    {
        $limits = self::startLimits($base);

        if ($minutes < $limits['min'] || $minutes > $limits['max']) {
            return false;
        }

        return $minutes === $limits['min'] || $minutes === $limits['max']
            || ($minutes - $base) % $limits['step'] === 0;
    }

    /** Hat das Konto Läufe in den letzten {@see RUNS_DAYS} Tagen? */
    public function hasRecentRuns(User $user): bool
    {
        return Activity::where('user_id', $user->id)->runs()
            ->where('start_date', '>=', CarbonImmutable::today()->subDays(self::RUNS_DAYS - 1))
            ->exists();
    }

    private function runsReading(User $user): ?array
    {
        $runs = Activity::where('user_id', $user->id)->runs()
            ->where('start_date', '>=', CarbonImmutable::today()->subDays(self::RUNS_DAYS - 1))
            ->get(['id', 'distance', 'moving_time', 'elapsed_time']);

        if ($runs->isEmpty()) {
            return null;
        }

        $weeks   = self::RUNS_DAYS / 7;
        $hours   = $runs->sum(fn ($a) => (int) ($a->moving_time ?: $a->elapsed_time)) / 3600 / $weeks;
        $km      = $runs->sum(fn ($a) => (float) $a->distance) / 1000 / $weeks;
        $longest = $runs->max(fn ($a) => (float) $a->distance) / 1000;
        $count   = $runs->count();

        return [
            'key'    => 'runs',
            'title'  => 'Deine Läufe',
            'value'  => ($count === 1 ? '1 Lauf' : "{$count} Läufe").' in 4 Wochen',
            'detail' => 'Im Schnitt '.self::number(round($hours, 1)).' h und '.self::number(round($km)).' km pro Woche, der längste '.self::number(round($longest, 1)).' km.',
            'fix'    => ['label' => 'Stimmt nicht', 'href' => route('more.devices')],
        ];
    }

    private function startReading(User $user, Event $event, bool $hasRuns): ?array
    {
        $week  = $this->startWeek($user, $event);
        $grows = PeriodizationService::progressionPct($event) > 0;
        $from  = $week ? 'Deine erste volle Woche ab '.str_replace(' ', "\u{00A0}", $week['monday']->locale('de')->translatedFormat('D j. M')).'.' : null;

        // Ohne Läufe ist es die Angabe aus dem Onboarding.
        $profile = $user->runnerProfile;
        if (! $hasRuns && $profile?->starting_weekly_km !== null) {
            $level = array_search((int) $profile->starting_weekly_km, RunnerProfile::STARTING_VOLUMES, true) ?: null;

            return [
                'key'    => 'start',
                'title'  => 'Damit startet dein Plan',
                'value'  => ($level ? self::LEVEL_LABELS[$level] : self::number((float) $profile->starting_weekly_km).' km').' pro Woche',
                'detail' => implode(' ', array_filter([
                    $week ? $from.' '.PaceFormat::hoursFromMinutes($week['minutes']).' h, '.self::number($week['km']).' km.' : null,
                    $grows ? 'Von hier aus steigert der Plan langsam.' : null,
                ])),
                'change' => [
                    'kind'    => 'level',
                    'level'   => $level,
                    'options' => array_map(fn ($k) => ['key' => $k, 'label' => self::LEVEL_LABELS[$k]], array_keys(self::LEVEL_LABELS)),
                ],
            ];
        }

        $base = $this->startBase($user, $event);
        if (! $week || ! $base) {
            return null;
        }

        return [
            'key'    => 'start',
            'title'  => 'Damit startet dein Plan',
            'value'  => PaceFormat::hoursFromMinutes($week['minutes']).' h · '.self::number($week['km']).' km',
            'detail' => implode(' ', array_filter([
                $from,
                $grows ? 'Von hier aus steigert der Plan langsam.' : null,
            ])),
            'change' => [
                'kind'    => 'minutes',
                'minutes' => $week['minutes'],
                'base'    => $base['minutes'],
            ] + self::startLimits($base['minutes']),
        ];
    }

    private function thresholdReading(User $user, Event $event): array
    {
        $display = $user->runnerProfile?->thresholdDisplay();

        if (! $display) {
            return [
                'key'    => 'threshold',
                'title'  => 'Deine Schwelle',
                'value'  => 'Tempo nach Gefühl',
                'detail' => 'Tempovorgaben kommen, sobald Läufe von deiner Uhr da sind oder du eine Schwelle einträgst.',
                'change' => ['kind' => 'pace', 'pace' => null],
            ];
        }

        $distance = $event->isOpen() ? '5km' : $event->race_distance;
        $forecast = $this->prediction->forVdot((float) $user->runnerProfile->vdot(), $distance, $event->isOpen() ? null : $event->race_km);
        $name     = RacePredictionService::ANCHORS[$distance]['label'] ?? $event->distance_label;

        return [
            'key'    => 'threshold',
            'title'  => 'Deine Schwelle',
            'value'  => $display['pace'].' /km',
            'detail' => implode(' · ', array_filter([
                $display['label'] ?? null,
                $forecast ? "Prognose {$name} {$forecast['time']}" : null,
            ])),
            'change' => ['kind' => 'pace', 'pace' => $display['pace']],
        ];
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1, ',', '.'), '0'), ',');
    }
}
