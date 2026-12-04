<?php

namespace App\Services\Run;

use App\Models\Activity;
use App\Models\BestEffort;
use App\Models\Event;
use App\Models\User;
use App\Services\BestEffortService;
use App\Services\PaceFormat;
use App\Services\RacePredictionService;
use App\Services\Vdot;
use Carbon\CarbonImmutable;

/**
 * Die Vergleichstabelle zum Schattenbetrieb der gerechneten Schwelle: je
 * Konto die Schwelle des Modells neben den zwei gerechneten Werten
 * ({@see ThresholdEstimate}), den Bestzeiten, der VO2max der Uhr und den
 * gelaufenen Rennen. Alles als Schwellenpace, damit die Spalten vergleichbar
 * sind. Liest nur, ruft kein Modell.
 */
final class ThresholdComparison
{
    public function __construct(private ThresholdEstimate $estimate) {}

    /** @return list<array<string, mixed>> */
    public function rows(?CarbonImmutable $today = null, int $days = ThresholdEstimate::WINDOW_DAYS): array
    {
        $today = $today ?? CarbonImmutable::now();

        return User::query()->with('runnerProfile')->orderBy('id')->get()
            ->filter(fn (User $u) => $u->runnerProfile !== null)
            ->map(fn (User $u) => $this->row($u, $today, $days))
            ->values()->all();
    }

    /** @return array<string, mixed> */
    public function row(User $user, CarbonImmutable $today, int $days = ThresholdEstimate::WINDOW_DAYS): array
    {
        $profile  = $user->runnerProfile;
        $info     = $profile->vdotInfo();
        $history  = (array) ($profile->threshold_pace_history ?? []);
        $last     = $history ? end($history) : null;
        $computed = $this->estimate->forUser($user, $today, $days);

        $candidate = fn (string $key) => isset($info['candidates'][$key])
            ? self::entry($info['candidates'][$key]['vdot']) + ['label' => $info['candidates'][$key]['label']]
            : null;

        return [
            'id'          => $user->id,
            'first_name'  => strtok((string) $user->name, ' ') ?: '—',
            'source'      => $user->activitySource(),
            'model'       => $profile->threshold_speed > 0 ? [
                'pace'          => PaceFormat::fromMinutes((float) $profile->threshold_speed),
                'vdot'          => round((float) Vdot::fromThresholdPace($profile->threshold_speed * 60), 1),
                'calculated_at' => $profile->threshold_pace_calculated_at?->toDateString(),
                'confidence'    => $last['confidence'] ?? null,
                // Wie oft das Modell einen Wert durchgesetzt hat. 0 heißt: die
                // Zahl stammt aus dem Onboarding oder von Hand, jede
                // Berechnung seither wurde verworfen.
                'accepted'      => count($history),
                'last_accepted' => $last['date'] ?? null,
                // Was das Modell wann gesagt hat — um es an gelaufenen Rennen zu messen.
                'history'       => array_map(fn ($h) => [
                    'date'       => $h['date'] ?? null,
                    'pace'       => isset($h['pace']) ? PaceFormat::fromMinutes((float) $h['pace']) : null,
                    'confidence' => $h['confidence'] ?? null,
                ], array_values($history)),
            ] : null,
            'applies'     => $info ? self::entry($info['value']) + ['source' => $info['source']] : null,
            'best_effort' => $candidate('best_effort'),
            // Gespeicherte Bestzeiten, die nach der Prüfung vom 04.12.2026
            // nicht stimmen können — über alle Zeit, zum Nachsehen vor einem
            // Aufräumen.
            'best_efforts_rejected' => $this->rejectedEfforts($user),
            'watch'       => $candidate('garmin'),
            // Nur gesetzt, wenn die eigenen Läufe die Uhr schlagen
            // (VdotService, seit 04.12.2026).
            'own_runs'    => $candidate('runs'),
            'computed'    => [
                'runs'        => $computed['runs'],
                'hr_max'      => $computed['hr_max'],
                'performance' => $computed['performance'] ? self::entry($computed['performance']['vdot']) + [
                    'activity_id' => $computed['performance']['activity_id'],
                    'date'        => $computed['performance']['date'],
                    'km'          => round($computed['performance']['meters'] / 1000, 2),
                    'time'        => RacePredictionService::clock($computed['performance']['seconds']),
                ] : null,
                'heart_rate'  => $computed['heart_rate'] ? self::entry($computed['heart_rate']['vdot']) + [
                    'runs'    => $computed['heart_rate']['runs'],
                    'minutes' => $computed['heart_rate']['minutes'],
                    // Die mittlere Hälfte der Läufe, als Pace: so weit streut die Schätzung.
                    'range'   => PaceFormat::fromSeconds(Vdot::paceAt($computed['heart_rate']['high'], Vdot::THRESHOLD))
                        . '–' . PaceFormat::fromSeconds(Vdot::paceAt($computed['heart_rate']['low'], Vdot::THRESHOLD)),
                ] : null,
                'combined'    => $computed['combined']
                    ? self::entry($computed['combined']['vdot']) + ['source' => $computed['combined']['source']]
                    : null,
            ],
            'races'       => $this->races($user, $today),
        ];
    }

    /**
     * Gelaufene Rennen des letzten Jahres: der längste Lauf am Renntag, wenn
     * er die Renndistanz fast erreicht — die härteste Probe für jede Schwelle.
     *
     * @return list<array<string, mixed>>
     */
    private function races(User $user, CarbonImmutable $today): array
    {
        $races = [];

        $events = Event::where('user_id', $user->id)->races()
            ->whereDate('event_date', '>=', $today->subYear()->toDateString())
            ->whereDate('event_date', '<', $today->toDateString())
            ->orderBy('event_date')->get();

        foreach ($events as $event) {
            $km = $event->race_km;
            if (! $km) {
                continue;
            }

            $run = Activity::where('user_id', $user->id)->runs()
                ->whereDate('start_date', $event->event_date->toDateString())
                ->where('distance', '>=', $km * 900)
                ->orderByDesc('distance')
                ->first();

            $seconds = $run ? (int) ($run->elapsed_time ?: $run->moving_time) : 0;
            $vdot    = $run && $seconds > 0 ? Vdot::fromPerformance((float) $run->distance, $seconds) : null;

            if ($vdot) {
                $races[] = self::entry($vdot) + [
                    'date' => $event->event_date->toDateString(),
                    'km'   => round($run->distance / 1000, 1),
                    'time' => RacePredictionService::clock($seconds),
                    'road' => Activity::countsForPace($run->type),
                ];
            }
        }

        return $races;
    }

    /** @return array{pace: string, vdot: float} */
    /**
     * @return list<array{distance: string, time: string, date: string|null, activity_id: int|null, reason: string}>
     */
    private function rejectedEfforts(User $user): array
    {
        $rejected = [];

        $rows = BestEffort::where('user_id', $user->id)
            ->with('activity:id,distance,moving_time,elapsed_time')
            ->get();

        foreach ($rows as $row) {
            $meters = (int) ($row->distance_m ?: (BestEffortService::DISTANCES[$row->distance_key] ?? 0));
            $reason = BestEffortService::implausible($row->activity, $meters, (int) $row->elapsed_time);

            if ($reason !== null) {
                $rejected[] = [
                    'distance'    => $row->distance_key,
                    'time'        => RacePredictionService::clock((int) $row->elapsed_time),
                    'date'        => $row->achieved_at?->toDateString(),
                    'activity_id' => $row->activity_id,
                    'reason'      => $reason,
                ];
            }
        }

        return $rejected;
    }

    private static function entry(float $vdot): array
    {
        return ['pace' => PaceFormat::fromSeconds(Vdot::paceAt($vdot, Vdot::THRESHOLD)), 'vdot' => round($vdot, 1)];
    }
}
