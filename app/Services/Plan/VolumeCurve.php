<?php

namespace App\Services\Plan;

use App\Models\Activity;
use App\Models\Event;
use App\Models\User;
use App\Services\PeriodizationService;
use App\Services\PlanContextBuilder;
use Carbon\CarbonImmutable;

/**
 * Die Wochenkurve bis zum Rennen, für alle drei Stufen der Steigerung
 * (`events.volume_step`, Vorsichtig · Normal · Mutig).
 *
 * {@see weekBudget()} ist die eine Formel für den Wochendeckel: das Gerüst
 * ({@see \App\Services\WeeklyPatternService::applyVolumeBudget()}) und die
 * Leiter der langen Läufe ({@see \App\Services\LongRunPlanService}) rechnen
 * damit, und diese Kurve zeigt dasselbe. Kein Modellaufruf.
 */
class VolumeCurve
{
    /** So viele gelaufene Wochen stehen vor der ersten geplanten. */
    public const PAST_WEEKS = 4;

    public function __construct(
        private PlanContextBuilder $builder,
        private PeriodizationService $periodization,
    ) {}

    /**
     * Der Deckel einer Woche: Ausgangsumfang, gesteigert über die
     * Belastungswochen davor, mal Faktor der Woche (Entlastung, Taper).
     */
    public static function weekBudget(float $baseKm, float $pct, int $loadWeeks, float $factor = 1.0): float
    {
        return $baseKm * (1 + $pct / 100) ** $loadWeeks * $factor;
    }

    /**
     * Die Kurve für ein Laufrennen, oder null (kein Rennen, kein Umfang,
     * kein Tempo, um Kilometer in Zeit umzurechnen).
     *
     * @return array<string, mixed>|null
     */
    public function forEvent(User $user, Event $event, ?CarbonImmutable $today = null): ?array
    {
        if ($event->isOpen() || ($event->sport ?? 'run') !== 'run' || ! $event->event_date) {
            return null;
        }

        $today    = $today ?? CarbonImmutable::today();
        $race     = CarbonImmutable::parse($event->event_date->toDateString());
        $from     = $event->planStartsOn()->max($today);
        if ($from->gt($race)) {
            return null;
        }

        $raceWeek = $race->startOfWeek();
        $mondays  = [];
        for ($w = $from->startOfWeek(); $w->lte($raceWeek); $w = $w->addWeek()) {
            $mondays[] = $w;
        }

        $periods = [];
        foreach ($mondays as $monday) {
            $periods[] = $this->periodization->forWeek($event, $monday);
        }

        $timeMin = $this->weeklyMinutes($user);
        $steps   = [];
        $pace    = null;

        foreach (array_keys(Event::VOLUME_STEPS) as $step) {
            $volume = $this->builder->volumeFor($user, $event, $today, $step);
            $base   = (float) ($volume['next_week_max'] ?? 0);
            $pace ??= $this->builder->planningPaceFor($user, $event, $volume);
            if ($base <= 0 || ! $pace || (empty($volume['has_data']) && empty($volume['stated']))) {
                return null;
            }

            // Die Kurve zeigt jede Stufe; gezeigt wird sie nur mit Vorschau.
            $pct    = (float) Event::VOLUME_STEPS[$step];
            $timeKm = $timeMin ? round($timeMin * 60 / $pace, 1) : null;

            $weeks     = [];
            $loadWeeks = 0;
            foreach ($mondays as $i => $monday) {
                $period = $periods[$i];
                $budget = self::weekBudget($base, $pct, $loadWeeks, (float) ($period['volume_factor'] ?? 1.0));
                $capped = $timeKm !== null && $budget > $timeKm;
                $km     = round($capped ? $timeKm : $budget, 1);

                $weeks[] = [
                    'monday'   => $monday->toDateString(),
                    'budget'   => round($budget, 1),
                    'km'       => $km,
                    'min'      => (int) round($km * $pace / 60),
                    'phase'    => $period['phase'],
                    'recovery' => (bool) $period['recovery'],
                    'capped'   => $capped,
                    'now'      => $monday->eq($today->startOfWeek()),
                    'race'     => $monday->eq($raceWeek),
                ];

                if (empty($period['recovery'])) {
                    $loadWeeks++;
                }
            }

            $steps[$step] = [
                'pct'         => (int) $pct,
                'weeks'       => $weeks,
                'peak'        => $this->peak($weeks),
                'before_race' => count($weeks) >= 2 ? $this->fact($weeks, count($weeks) - 2) : null,
                'first_cap'   => $this->firstCap($weeks),
            ];
        }

        return [
            'step'     => $event->volumeStep(),
            'name'     => $event->name,
            'race_on'  => $race->toDateString(),
            'weeks'    => count($mondays),
            'pace_sec' => $pace,
            'time_min' => $timeMin,
            'time_km'  => $timeMin ? round($timeMin * 60 / $pace, 1) : null,
            'past'     => $this->past($user, $mondays[0]),
            'steps'    => $steps,
        ];
    }

    /** Die Minuten der Woche aus dem Wochenraster (ohne Abendfenster), oder null. */
    private function weeklyMinutes(User $user): ?int
    {
        $grid = $user->runnerProfile?->weekly_availability;
        if (! is_array($grid) || $grid === []) {
            return null;
        }

        $minutes = 0;
        foreach ($grid as $day) {
            if (is_array($day) && ! empty($day['available'])) {
                $minutes += (int) ($day['duration_min'] ?? 0);
            }
        }

        return $minutes > 0 ? $minutes : null;
    }

    /** @return array{index: int, km: float, min: int} */
    private function peak(array $weeks): array
    {
        $best = 0;
        foreach ($weeks as $i => $week) {
            if ($week['km'] > $weeks[$best]['km']) {
                $best = $i;
            }
        }

        return $this->fact($weeks, $best);
    }

    private function fact(array $weeks, int $i): array
    {
        return ['index' => $i, 'km' => $weeks[$i]['km'], 'min' => $weeks[$i]['min']];
    }

    private function firstCap(array $weeks): ?int
    {
        foreach ($weeks as $i => $week) {
            if ($week['capped']) {
                return $i;
            }
        }

        return null;
    }

    /**
     * Bis zu vier gelaufene Wochen vor der ersten geplanten, aus den
     * Aktivitäten (alle Läufe, auch Trail und Laufband).
     *
     * @return list<array{monday: string, km: float, min: int}>
     */
    private function past(User $user, CarbonImmutable $firstMonday): array
    {
        $start = $firstMonday->subWeeks(self::PAST_WEEKS);
        $runs  = Activity::where('user_id', $user->id)
            ->runs()
            ->where('start_date', '>=', $start)
            ->where('start_date', '<', $firstMonday)
            ->get(['start_date', 'distance', 'moving_time']);

        $weeks = [];
        for ($w = $start; $w->lt($firstMonday); $w = $w->addWeek()) {
            $weeks[$w->toDateString()] = ['monday' => $w->toDateString(), 'km' => 0.0, 'min' => 0];
        }
        foreach ($runs as $run) {
            $key = CarbonImmutable::parse($run->start_date)->startOfWeek()->toDateString();
            if (isset($weeks[$key])) {
                $weeks[$key]['km']  += (float) $run->distance / 1000;
                $weeks[$key]['min'] += (int) round((int) $run->moving_time / 60);
            }
        }

        // Leere Wochen vorn fallen weg: ein neues Konto hat keine Vergangenheit.
        $list = array_values(array_map(fn ($w) => ['km' => round($w['km'], 1)] + $w, $weeks));
        while ($list !== [] && $list[0]['km'] <= 0) {
            array_shift($list);
        }

        return $list;
    }
}
