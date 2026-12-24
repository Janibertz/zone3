<?php

namespace App\Services\Plan;

use App\Models\Event;
use App\Models\TrainingSession;
use App\Models\User;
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

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 1, ',', '.'), '0'), ',');
    }
}
