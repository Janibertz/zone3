<?php

namespace App\Services\Stats;

use App\Models\Activity;
use App\Models\GarminDailyMetric;
use App\Models\User;
use App\Services\Health\HealthSources;
use App\Services\IntensityDistributionService;
use App\Services\PaceFormat;
use App\Services\RacePredictionService;
use App\Services\Readiness\ReadinessService;
use App\Services\TrainingLoadService;

/**
 * Was über den Athleten zu sagen ist, jenseits von „was steht heute an“:
 * Form und Tempo, Erholung, die Körperwerte von heute.
 *
 * Bis 04.12.2026 stand das alles als Module auf „Heute“ und wurde in der
 * Dashboard-Route gerechnet, bei jedem Öffnen. Heute zeigt seither nur, was
 * jetzt zu tun ist; der Rest steht in der Statistik unter „Form“ und
 * „Erholung“. Diese Klasse ist die eine Stelle, die beide Seiten fragen —
 * kein Modellaufruf, nur Lesen.
 */
class AthleteInsights
{
    public function __construct(
        private TrainingLoadService $load,
        private IntensityDistributionService $intensity,
        private RacePredictionService $predictions,
        private ReadinessService $readiness,
    ) {}

    /**
     * Reiter „Form“: Belastung (Fitness, Ermüdung, Form), Locker/Hart und
     * das Tempo (Schwelle mit Herkunft, Zonen, Prognosen, Verlauf).
     *
     * @return array<string, mixed>
     */
    public function form(User $user): array
    {
        $profile = $user->runnerProfile;
        $vdot    = $profile?->vdot();

        return [
            'load'      => $this->load->calculate($user->id),
            // 80/20 nach dem, was gelaufen wurde — nicht nach dem Plan.
            'intensity' => $this->intensity->forUser($user->id, $vdot, null, $profile?->trainingModelOn() ?? 'polarized'),
            'tempo'     => [
                'measured'      => $profile?->threshold_speed ? PaceFormat::fromMinutes((float) $profile->threshold_speed) : null,
                // Für die Anzeige gilt die Schwelle aus dem VDOT, mit Herkunft (N10).
                'display'       => $profile?->thresholdDisplay(),
                'calculated_at' => $profile?->threshold_pace_calculated_at?->format('d.m.Y H:i'),
                'calculating'   => (bool) $profile?->threshold_pace_calculating,
                'zones'         => $profile?->pace_zones,
                'history'       => $profile?->threshold_pace_history ?? [],
                // Karte „Schwelle im Verlauf“ (30.12.2026): Messungen, Bestzeiten,
                // geltende Schwelle, bis ein Jahr zurück. Sie steht nur im
                // mutigen Design, also wird sie nur dafür gerechnet.
                'trend'         => $user->seesBold() ? \App\Services\Run\ThresholdTrend::forUser($user) : null,
                // Dieselbe Quelle wie auf der Planseite, aus dem VDOT.
                'predictions'   => $profile?->threshold_speed && $vdot ? $this->predictions->standardDistances($vdot) : null,
                'can_sync'      => (bool) $user->stravaAccount,
                // Welche Prognose die des Ziels ist (mutiges Design: blaue Karte „dein Ziel“).
                'goal_key'      => $this->goalKey($user),
            ],
        ];
    }

    /**
     * Die Distanz des Ziels als Schlüssel der Prognosen (`5k`, `10k`, `half`,
     * `marathon`): das Rennen des aktiven Plans, sonst das nächste. Ein Ziel
     * ohne Rennen oder eine freie Distanz hat keine.
     */
    private function goalKey(User $user): ?string
    {
        $goal = $user->activeTrainingPlan?->event;
        if (! $goal || $goal->days_until < 0) {
            $goal = $user->events()->races()->whereDate('event_date', '>=', today())->orderBy('event_date')->first();
        }
        if (! $goal || $goal->isOpen()) {
            return null;
        }

        return ['5km' => '5k', '10km' => '10k', 'half_marathon' => 'half', 'marathon' => 'marathon'][$goal->race_distance] ?? null;
    }

    /**
     * Reiter „Erholung“: die Werte der Uhr über 60 Tage und die Aktivitäten
     * dazu (Logbuch und Wochenkilometer).
     *
     * @return array{metrics: ?array, activities: array}
     */
    public function recovery(User $user): array
    {
        return [
            'metrics'    => $this->watchMetrics($user),
            'activities' => $this->recoveryActivities($user),
        ];
    }

    /**
     * Die Körperwerte von heute für die Kachelreihe: Readiness, Tagesform
     * und die Werte der Uhr (mit Verlauf, weil HRV und Ruhepuls gegen den
     * eigenen Normalbereich gezeichnet werden).
     *
     * @return array{readiness: ?array, wellbeing: ?array, metrics: ?array}
     */
    public function body(User $user): array
    {
        return [
            // Zone3s Readiness (seit 18.11.2026): eigener Wert aus den Uhr-Werten
            // der Nacht, Belastung und Tagesform — Garmins kommt über keine API.
            'readiness' => $this->readiness->forDay($user),
            'wellbeing' => $this->wellbeingToday($user),
            'metrics'   => $this->watchMetrics($user),
        ];
    }

    /**
     * Werte des heutigen Check-ins — speisen die Kacheln, wenn keine Uhr
     * Erholungswerte liefert.
     */
    public function wellbeingToday(User $user): ?array
    {
        $entry = $user->wellbeingEntries()
            ->whereDate('date', now()->toDateString())
            ->first(['energy_level', 'mood', 'sleep_quality', 'muscle_soreness', 'stress_level', 'is_sick', 'is_injured']);

        return $entry ? [
            'energy_level'    => $entry->energy_level,
            'mood'            => $entry->mood,
            'sleep_quality'   => $entry->sleep_quality,
            'muscle_soreness' => $entry->muscle_soreness,
            'stress_level'    => $entry->stress_level,
            'is_sick'         => (bool) $entry->is_sick,
            'is_injured'      => (bool) $entry->is_injured,
        ] : null;
    }

    /**
     * Erholungswerte der führenden Uhr (HRV, Schlaf, Ruhepuls, Body Battery,
     * Stress, Schritte). Ein fehlender Wert bleibt null („keine Daten“).
     */
    private function watchMetrics(User $user): ?array
    {
        if (! $user->receivesHealthMetrics()) {
            return null;
        }

        $rows = GarminDailyMetric::leading()->where('user_id', $user->id)
            ->whereDate('date', '>=', now()->subDays(60)->toDateString())
            ->orderBy('date')
            ->get([
                'date', 'hrv', 'resting_hr', 'sleep_hours', 'sleep_score',
                'body_battery_low', 'body_battery_high', 'recovery_score', 'stress_avg',
                'steps', 'vo2max',
            ]);

        if ($rows->isEmpty()) {
            return ['latest' => null, 'series' => [], 'source' => null];
        }

        $series = $rows->map(fn ($r) => [
            'date'              => $r->date->format('Y-m-d'),
            'hrv'               => $r->hrv,
            'resting_hr'        => $r->resting_hr,
            'sleep_hours'       => $r->sleep_hours,
            'sleep_score'       => $r->sleep_score,
            'body_battery_low'  => $r->body_battery_low,
            'body_battery_high' => $r->body_battery_high,
            'recovery_score'    => $r->recovery_score,
            'stress_avg'        => $r->stress_avg,
            'steps'             => $r->steps,
            'vo2max'            => $r->vo2max,
        ])->values();

        return [
            'latest' => $series->last(),
            'series' => $series,
            // Woher die Werte kommen — für die Beschriftung der Kacheln.
            'source' => HealthSources::label(HealthSources::leading($user)),
        ];
    }

    /** Aktivitäten der letzten 60 Tage für Logbuch und Wochenkilometer. */
    private function recoveryActivities(User $user): array
    {
        if (! $user->receivesHealthMetrics() && ! $user->stravaAccount) {
            return [];
        }

        return Activity::where('user_id', $user->id)
            ->where('start_date', '>=', now()->subDays(60))
            ->orderByDesc('start_date')
            ->limit(200)
            ->get(['id', 'name', 'source', 'type', 'distance', 'moving_time', 'average_speed', 'average_heartrate', 'start_date'])
            ->map(fn ($a) => [
                'date'        => $a->start_date?->format('Y-m-d'),
                'name'        => $a->display_name,
                'type'        => $a->type,
                'distance_km' => $a->distance ? round($a->distance / 1000, 2) : null,
                'moving_time' => $a->moving_time,
                'speed'       => $a->average_speed,   // m/s
                'avg_hr'      => $a->average_heartrate,
            ])
            ->values()
            ->all();
    }
}
