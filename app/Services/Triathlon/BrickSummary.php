<?php

namespace App\Services\Triathlon;

use App\Models\Activity;
use App\Models\TrainingSession;
use App\Services\PaceFormat;

/**
 * „Koppel erkannt“ auf der Aktivitätsseite (T1-Mockup, Bildschirm 6): Rad
 * und Lauf einer erledigten Koppel als ein Strang, der Wechsel dazwischen,
 * Soll und Ist je Teil. Nur Messwerte der beiden Aktivitäten, kein Modell.
 *
 * Erledigt ist eine Koppel, wenn das Rad die Einheit erfüllt hat
 * (`activity_id`) und der Lauf sich angehängt hat (`brick_run_activity_id`,
 * siehe {@see \App\Services\ActivityImportService::brickFor()}).
 */
class BrickSummary
{
    /** Ist gegen Soll gilt als „wie geplant“ innerhalb dieser Abweichung. */
    public const TOLERANCE = 0.15;

    public static function forActivity(Activity $activity): ?array
    {
        $brick = TrainingSession::where('user_id', $activity->user_id)
            ->where('sport_type', TrainingSession::SPORT_BRICK)
            ->where(fn ($q) => $q->where('activity_id', $activity->id)->orWhere('brick_run_activity_id', $activity->id))
            ->whereNotNull('activity_id')
            ->whereNotNull('brick_run_activity_id')
            ->first();

        if (! $brick) {
            return null;
        }

        $ride = Activity::find($brick->activity_id);
        $run  = Activity::find($brick->brick_run_activity_id);
        if (! $ride?->start_date || ! $run?->start_date) {
            return null;
        }

        $rideEnd    = $ride->start_date->copy()->addSeconds((int) $ride->elapsed_time);
        $transition = max(0, (int) $rideEnd->diffInSeconds($run->start_date, false));
        $total      = (int) $ride->start_date->diffInSeconds($run->start_date->copy()->addSeconds((int) $run->elapsed_time));

        $rideSec = (int) ($ride->moving_time ?: $ride->elapsed_time);
        $runSec  = (int) ($run->moving_time ?: $run->elapsed_time);
        $runKm   = $run->distance ? $run->distance / 1000 : null;

        $steps    = collect($brick->steps ?? []);
        $planBike = (int) round($steps->where('part', 'bike')->sum(fn ($s) => (float) ($s['duration_min'] ?? 0) * max(1, (int) ($s['repetitions'] ?? 1))));
        $planRun  = (int) round($steps->where('part', 'run')->sum(fn ($s) => (float) ($s['duration_min'] ?? 0)));
        $mainBike = $steps->where('part', 'bike')->whereNotNull('watts')->sortByDesc('duration_min')->first();
        $runPace  = $steps->firstWhere('part', 'run')['pace_target'] ?? null;

        return [
            'date'       => $brick->planned_date->locale('de')->isoFormat('dd DD.MM.'),
            'total'      => self::clock($total),
            'transition' => self::clock($transition),
            'ride'       => [
                'id' => $ride->id, 'km' => $ride->distance ? round($ride->distance / 1000, 1) : null,
                'time' => self::clock($rideSec), 'share' => $rideSec,
            ],
            'run'        => [
                'id' => $run->id, 'km' => $runKm ? round($runKm, 1) : null, 'time' => self::clock($runSec),
                // Dieselbe Pace wie oben auf der Aktivitätsseite (aus der Geschwindigkeit).
                'pace' => $runKm && $runKm > 0.2
                    ? ($run->average_speed ? PaceFormat::fromSpeed((float) $run->average_speed) : PaceFormat::fromSeconds($runSec / $runKm))
                    : null,
                'share' => $runSec,
            ],
            'rows'       => array_values(array_filter([
                $planBike ? [
                    'label'  => "Rad {$planBike}′" . ($mainBike ? ' · ' . $mainBike['watts'] : ''),
                    'status' => self::status($rideSec / 60, $planBike),
                ] : null,
                $planRun ? [
                    'label'  => "Lauf {$planRun}′" . ($runPace ? " · {$runPace}" : ''),
                    'status' => self::status($runSec / 60, $planRun),
                ] : null,
            ])),
        ];
    }

    /** „wie geplant“, „kürzer“ oder „länger“ nach der Dauer. */
    private static function status(float $actual, int $planned): string
    {
        $ratio = $actual / max(1, $planned);

        return match (true) {
            $ratio < 1 - self::TOLERANCE => 'kürzer',
            $ratio > 1 + self::TOLERANCE => 'länger',
            default                       => 'wie geplant',
        };
    }

    /** 6730 → „1:52:10“, 130 → „2:10“. */
    private static function clock(int $sec): string
    {
        $h = intdiv($sec, 3600);
        $m = intdiv($sec % 3600, 60);
        $s = $sec % 60;

        return $h ? sprintf('%d:%02d:%02d', $h, $m, $s) : sprintf('%d:%02d', $m, $s);
    }
}
