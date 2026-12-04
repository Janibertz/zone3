<?php

namespace App\Services\Run;

use App\Models\Activity;
use App\Models\BestEffort;
use App\Models\User;
use App\Services\BestEffortService;
use App\Services\Vdot;
use Carbon\CarbonImmutable;

/**
 * Die Schwelle gerechnet statt geschätzt — **im Schattenbetrieb**.
 *
 * Bis jetzt schätzt ein Sprachmodell die Schwellenpace aus den letzten 20
 * Läufen (`calculateThresholdPaceWithAI()`). Dieselben Läufe können beim
 * nächsten Aufruf eine andere Zahl ergeben, und niemand kann sagen, woher
 * sie kommt — an ihr hängt aber jede Trainingspace (Plattform-Analyse
 * 04.12.2026). Diese Klasse rechnet aus denselben Läufen zwei Werte, beide
 * immer gleich und mit Herkunft:
 *
 * - **Leistung:** der schnellste zusammenhängende Abschnitt ab zehn Minuten
 *   (aufeinanderfolgende Runden, der ganze Lauf, die Bestzeiten), über Daniels in einen
 *   VDOT gerechnet, als wäre er voll gelaufen. Eine **Untergrenze**: wer das
 *   gelaufen ist, ist mindestens so fit.
 * - **Puls:** aus Tempo und Puls gleichmäßig gelaufener Runden. Der
 *   Sauerstoffbedarf des Tempos geteilt durch den Anteil, den der Puls
 *   anzeigt ({@see Vdot::fromHeartRate()}). Trägt durch Wochen ohne schnellen
 *   Lauf, hängt aber am Maximalpuls: fünf Schläge daneben sind rund vier
 *   Prozent im VDOT.
 *
 * Der Vorschlag ist der höhere von beiden. Jan hat die Vergleichstabelle am
 * 04.12.2026 gesehen und entschieden: **das Modell bleibt**, die Rechnung
 * läuft als Kontrolle im Diagnose-Bericht mit (an sechs Rennen war sie nicht
 * genauer). **Eine Stelle im Produkt liest sie:** ohne gemessene Schwelle
 * schlägt sie die VO2max der Uhr, wenn beide weit auseinanderliegen
 * ({@see \App\Services\VdotService}).
 */
final class ThresholdEstimate
{
    /** Dasselbe Fenster wie die Bestzeiten im VDOT. */
    public const WINDOW_DAYS = 42;

    /** Kürzer ist kein Abschnitt, aus dem man eine Dauerleistung liest. */
    private const MIN_EFFORT_SECONDS = 600;

    /** Schneller als 2:23/km über eine Runde ist ein Messfehler, kein Lauf. */
    private const MAX_SPEED = BestEffortService::MAX_SPEED;
    private const MIN_SPEED = 1.8;

    /** Ein VDOT außerhalb davon ist ein Messfehler (Apple-Fall: 134). */
    private const VDOT_RANGE = [20.0, BestEffortService::MAX_VDOT];

    /** Die ersten Minuten hinkt der Puls dem Tempo nach. */
    private const HR_SKIP_SECONDS = 480;

    /** Danach driftet er nach oben, ohne dass das Tempo steigt. */
    private const HR_UNTIL_SECONDS = 4500;

    private const HR_MIN_LAP_SECONDS = 180;
    private const HR_MIN_RUN_SECONDS = 720;
    private const HR_MIN_RUNS        = 3;

    /** Darunter und darüber ist Daniels' Zuordnung nicht belastbar. */
    private const HR_BAND = [0.70, 0.97];

    /**
     * @return array{
     *     runs: int,
     *     performance: array{vdot: float, pace: float, activity_id: int, date: string, meters: int, seconds: int}|null,
     *     heart_rate: array{vdot: float, pace: float, runs: int, minutes: int, low: float, high: float}|null,
     *     hr_max: array{value: int, source: string, profile: int|null, measured: int|null}|null,
     *     combined: array{vdot: float, pace: float, source: string}|null
     * }
     */
    public function forUser(User $user, ?CarbonImmutable $today = null, int $days = self::WINDOW_DAYS): array
    {
        $today = $today ?? CarbonImmutable::now();
        $from  = $today->subDays($days);

        $runs = Activity::where('user_id', $user->id)
            ->paceRuns()
            ->where('start_date', '>=', $from->toDateTimeString())
            ->where('start_date', '<=', $today->toDateTimeString())
            ->where('distance', '>', 0)
            ->orderBy('start_date')
            ->get(['id', 'start_date', 'distance', 'moving_time', 'elapsed_time', 'average_heartrate', 'laps']);

        $hrMax = $this->maxHeartRate($user, $today);

        $performance = null;
        $byPulse     = [];
        $minutes     = 0;

        foreach ($runs as $run) {
            $effort = $this->bestEffort($run);
            if ($effort && (! $performance || $effort['vdot'] > $performance['vdot'])) {
                $performance = $effort;
            }

            if ($hrMax && ($pulse = $this->pulseEstimate($run, $hrMax['value']))) {
                $byPulse[] = $pulse['vdot'];
                $minutes  += (int) round($pulse['seconds'] / 60);
            }
        }

        // Die gespeicherten Bestzeiten kommen aus den Messpunkten und finden
        // einen schnellen Abschnitt auch dort, wo die Runden fehlen oder
        // quer zu ihm liegen.
        foreach ($this->storedEfforts($runs->pluck('start_date', 'id')->all()) as $effort) {
            if (! $performance || $effort['vdot'] > $performance['vdot']) {
                $performance = $effort;
            }
        }

        $heartRate = null;
        if (count($byPulse) >= self::HR_MIN_RUNS) {
            sort($byPulse);
            $vdot      = self::quantile($byPulse, 0.5);
            $heartRate = [
                'vdot'    => $vdot,
                'pace'    => Vdot::paceAt($vdot, Vdot::THRESHOLD),
                'runs'    => count($byPulse),
                'minutes' => $minutes,
                'low'     => self::quantile($byPulse, 0.25),
                'high'    => self::quantile($byPulse, 0.75),
            ];
        }

        if ($performance) {
            $performance['pace'] = Vdot::paceAt($performance['vdot'], Vdot::THRESHOLD);
        }

        $combined = null;
        foreach (['performance' => $performance, 'heart_rate' => $heartRate] as $source => $estimate) {
            if ($estimate && (! $combined || $estimate['vdot'] > $combined['vdot'])) {
                $combined = ['vdot' => $estimate['vdot'], 'pace' => $estimate['pace'], 'source' => $source];
            }
        }

        return [
            'runs'        => $runs->count(),
            'performance' => $performance,
            'heart_rate'  => $heartRate,
            'hr_max'      => $hrMax,
            'combined'    => $combined,
        ];
    }

    /**
     * Der Maximalpuls, mit dem gerechnet wird: der im Profil (oft eine
     * Faustformel nach Alter), es sei denn, die Uhr hat im letzten Jahr
     * mehr gemessen. Der zweithöchste Wert, damit ein einzelner Ausreißer
     * des Sensors nichts verschiebt.
     *
     * @return array{value: int, source: string, profile: int|null, measured: int|null}|null
     */
    private function maxHeartRate(User $user, CarbonImmutable $today): ?array
    {
        $profile = (int) ($user->runnerProfile?->max_heart_rate ?? 0);

        $peaks = Activity::where('user_id', $user->id)
            ->runs()
            ->where('start_date', '>=', $today->subYear()->toDateTimeString())
            ->whereBetween('max_heartrate', [120, 220])
            ->orderByDesc('max_heartrate')
            ->limit(2)
            ->pluck('max_heartrate');

        $measured = $peaks->count() === 2 ? (int) round($peaks->last()) : 0;

        $both = ['profile' => $profile ?: null, 'measured' => $measured ?: null];

        if ($measured > $profile) {
            return ['value' => $measured, 'source' => 'measured'] + $both;
        }

        return $profile >= 120 ? ['value' => $profile, 'source' => 'profile'] + $both : null;
    }

    /**
     * Der Abschnitt mit dem höchsten VDOT in diesem Lauf: jede Folge
     * aufeinanderfolgender Runden ab zehn Minuten, dazu der ganze Lauf.
     * Gerechnet mit der Uhrzeit, nicht der Bewegungszeit — eine Pause
     * gehört zur Leistung.
     *
     * @return array{vdot: float, activity_id: int, date: string, meters: int, seconds: int}|null
     */
    private function bestEffort(Activity $run): ?array
    {
        $candidates = [];

        $seconds = (int) ($run->elapsed_time ?: $run->moving_time);
        if ($seconds >= self::MIN_EFFORT_SECONDS) {
            $candidates[] = [(float) $run->distance, $seconds];
        }

        $laps = $this->laps($run);
        $n    = count($laps);

        for ($i = 0; $i < $n; $i++) {
            [$meters, $time] = [0.0, 0];

            for ($j = $i; $j < $n; $j++) {
                if (! $laps[$j]['valid']) {
                    break; // über eine unbrauchbare Runde reicht kein Abschnitt
                }

                $meters += $laps[$j]['meters'];
                $time   += $laps[$j]['elapsed'];

                if ($time >= self::MIN_EFFORT_SECONDS) {
                    $candidates[] = [$meters, $time];
                }
            }
        }

        $best = null;
        foreach ($candidates as [$meters, $time]) {
            if ($meters / $time > self::MAX_SPEED) {
                continue;
            }

            $vdot = Vdot::fromPerformance($meters, $time);
            if ($vdot === null || $vdot < self::VDOT_RANGE[0] || $vdot > self::VDOT_RANGE[1]) {
                continue;
            }

            if (! $best || $vdot > $best['vdot']) {
                $best = [
                    'vdot'        => $vdot,
                    'activity_id' => $run->id,
                    'date'        => $run->start_date->toDateString(),
                    'meters'      => (int) round($meters),
                    'seconds'     => (int) $time,
                ];
            }
        }

        return $best;
    }

    /**
     * Die Bestzeiten dieser Läufe (5 km bis Marathon, ab zehn Minuten).
     *
     * @param  array<int, \Carbon\CarbonInterface>  $runDates  Lauf-ID → Start
     * @return list<array{vdot: float, activity_id: int, date: string, meters: int, seconds: int}>
     */
    private function storedEfforts(array $runDates): array
    {
        if ($runDates === []) {
            return [];
        }

        $efforts = [];

        $rows = BestEffort::whereIn('activity_id', array_keys($runDates))
            ->where('elapsed_time', '>=', self::MIN_EFFORT_SECONDS)
            ->get(['activity_id', 'distance_key', 'distance_m', 'elapsed_time']);

        foreach ($rows as $row) {
            $meters = (float) ($row->distance_m ?: (BestEffortService::DISTANCES[$row->distance_key] ?? 0));
            $vdot   = $meters > 0 && $meters / $row->elapsed_time <= self::MAX_SPEED
                ? Vdot::fromPerformance($meters, $row->elapsed_time)
                : null;

            if ($vdot !== null && $vdot >= self::VDOT_RANGE[0] && $vdot <= self::VDOT_RANGE[1]) {
                $efforts[] = [
                    'vdot'        => $vdot,
                    'activity_id' => (int) $row->activity_id,
                    'date'        => $runDates[$row->activity_id]->toDateString(),
                    'meters'      => (int) round($meters),
                    'seconds'     => (int) $row->elapsed_time,
                ];
            }
        }

        return $efforts;
    }

    /**
     * Der VDOT, den Tempo und Puls dieses Laufs anzeigen: über die Runden
     * gemittelt, nach Zeit gewichtet. Ohne Runden der ganze Lauf.
     *
     * @return array{vdot: float, seconds: int}|null
     */
    private function pulseEstimate(Activity $run, int $hrMax): ?array
    {
        $samples = [];
        $offset  = 0;
        $laps    = $this->laps($run);

        foreach ($laps as $lap) {
            $start   = $offset;
            $offset += $lap['elapsed'];

            if (! $lap['valid'] || ! $lap['hr']
                || $start < self::HR_SKIP_SECONDS || $start >= self::HR_UNTIL_SECONDS
                || $lap['moving'] < self::HR_MIN_LAP_SECONDS
                || $lap['moving'] < 0.9 * $lap['elapsed']) {
                continue;
            }

            if ($sample = $this->pulseSample($lap['meters'], $lap['moving'], $lap['hr'], $hrMax)) {
                $samples[] = $sample;
            }
        }

        // Ohne Runden (oder nur eine): der ganze Lauf, wenn er lang genug ist,
        // dass die ersten Minuten kaum ins Gewicht fallen.
        if ($samples === [] && count($laps) < 2 && $run->average_heartrate && $run->moving_time >= 1200) {
            if ($sample = $this->pulseSample((float) $run->distance, (int) $run->moving_time, (float) $run->average_heartrate, $hrMax)) {
                $samples[] = $sample;
            }
        }

        $seconds = array_sum(array_column($samples, 'seconds'));
        if ($seconds < self::HR_MIN_RUN_SECONDS) {
            return null;
        }

        $vdot = array_sum(array_map(fn ($s) => $s['vdot'] * $s['seconds'], $samples)) / $seconds;

        return ['vdot' => $vdot, 'seconds' => $seconds];
    }

    /** @return array{vdot: float, seconds: int}|null */
    private function pulseSample(float $meters, int $seconds, float $hr, int $hrMax): ?array
    {
        $fraction = $hr / $hrMax;
        $speed    = $seconds > 0 ? $meters / $seconds : 0;

        if ($fraction < self::HR_BAND[0] || $fraction > self::HR_BAND[1] || $speed < self::MIN_SPEED || $speed > self::MAX_SPEED) {
            return null;
        }

        $vdot = Vdot::fromHeartRate($speed * 60, $fraction);
        if ($vdot === null || $vdot < self::VDOT_RANGE[0] || $vdot > self::VDOT_RANGE[1]) {
            return null;
        }

        return ['vdot' => $vdot, 'seconds' => $seconds];
    }

    /**
     * Die Runden in einer Form: Meter, Uhrzeit, Bewegungszeit, Puls, und ob
     * die Runde brauchbar ist. Weichen die Runden zusammen deutlich von der
     * Strecke des Laufs ab, gelten sie nicht.
     *
     * @return list<array{meters: float, elapsed: int, moving: int, hr: float|null, valid: bool}>
     */
    private function laps(Activity $run): array
    {
        $laps = [];

        foreach ((array) ($run->laps ?? []) as $lap) {
            $meters  = (float) ($lap['distance'] ?? 0);
            $moving  = (int) ($lap['moving_time'] ?? $lap['elapsed_time'] ?? 0);
            $elapsed = (int) ($lap['elapsed_time'] ?? $moving);

            $laps[] = [
                'meters'  => $meters,
                'elapsed' => max($elapsed, $moving),
                'moving'  => $moving,
                'hr'      => ! empty($lap['average_heartrate']) ? (float) $lap['average_heartrate'] : null,
                'valid'   => $meters > 0 && $moving > 0 && $meters / $moving <= self::MAX_SPEED,
            ];
        }

        $total = array_sum(array_column($laps, 'meters'));
        if ($laps !== [] && abs($total - (float) $run->distance) > 0.05 * (float) $run->distance) {
            return [];
        }

        return $laps;
    }

    /** @param list<float> $sorted */
    private static function quantile(array $sorted, float $q): float
    {
        $pos   = (count($sorted) - 1) * $q;
        $lower = (int) floor($pos);
        $upper = (int) ceil($pos);

        return $sorted[$lower] + ($sorted[$upper] - $sorted[$lower]) * ($pos - $lower);
    }
}
