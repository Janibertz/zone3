<?php

namespace App\Services\Triathlon;

use App\Models\Event;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\PeriodizationService;
use App\Services\Run\WorkoutExecution;
use Carbon\CarbonImmutable;

/**
 * Die laufende Woche eines Triathlonplans in Stunden (Mockup T1, Bildschirm 4,
 * von Jan am 20.12.2026 abgenommen: „Woche in Stunden, darunter je Sportart
 * in ihrer eigenen Einheit“).
 *
 * Ring = Anteil der Zeit je Sportart, daneben Meter Schwimmen, Stunden Rad,
 * Kilometer Laufen und der Anteil harter Minuten über alle drei. Die Tage als
 * Balken, deren Länge die Dauer ist; die Koppel als ein geteilter Balken.
 *
 * Gelesen werden dieselben Einheiten wie überall ({@see TrainingSession::currentFor()}),
 * ohne ausgelassene. Kein Modellaufruf.
 */
final class TriathlonWeek
{
    /** Ab hier zählt ein Abschnitt als hart: Zone 4 oder ≥ 88 % FTP. */
    private const HARD_ZONE  = 4;
    private const HARD_POWER = 0.88;

    public static function for(User $user, Event $event, ?CarbonImmutable $today = null): ?array
    {
        if (! $event->isTriathlon()) {
            return null;
        }

        $today  = $today ?? CarbonImmutable::today();
        $monday = $today->startOfWeek();
        $sunday = $monday->addDays(6);

        $sessions = TrainingSession::currentFor($user)
            ->whereBetween(\DB::raw('DATE(planned_date)'), [$monday->toDateString(), $sunday->toDateString()])
            ->where('status', '!=', 'skipped')
            ->orderBy('planned_date')->orderBy('sort_order')
            ->get();

        $totals = ['swim' => 0.0, 'bike' => 0.0, 'run' => 0.0, 'other' => 0.0];
        $swimM  = 0;
        $runKm  = 0.0;
        $hard   = 0.0;
        $days   = [];

        for ($d = 0; $d < 7; $d++) {
            $date  = $monday->addDays($d);
            $items = [];

            foreach ($sessions->filter(fn ($s) => $s->planned_date->isSameDay($date)) as $s) {
                if ($s->type === 'rest') {
                    continue;
                }
                $item = self::item($s);
                $items[] = $item;

                foreach ($item['parts'] as $part) {
                    $totals[$part['sport']] += $part['minutes'];
                }
                $swimM += $item['swim_m'];
                $runKm += $item['run_km'];
                $hard  += $item['hard_min'];
            }

            $days[] = [
                'date'  => $date->toDateString(),
                'dow'   => $date->locale('de')->isoFormat('dd'),
                'today' => $date->isSameDay($today),
                'items' => array_map(fn ($i) => array_diff_key($i, ['hard_min' => 1, 'swim_m' => 1, 'run_km' => 1]), $items),
            ];
        }

        $three = $totals['swim'] + $totals['bike'] + $totals['run'];
        $all   = $three + $totals['other'];
        $progress = app(PeriodizationService::class)->progress($event);

        return [
            'week'      => $progress['week'] ?? null,
            'weeks'     => $progress['weeks'] ?? null,
            'phase'     => $progress['phase'] ?? null,
            'days_left' => $event->days_until,
            'total_min' => (int) round($all),
            'shares'    => [
                'swim' => $three > 0 ? round($totals['swim'] / $three, 3) : 0,
                'bike' => $three > 0 ? round($totals['bike'] / $three, 3) : 0,
                'run'  => $three > 0 ? round($totals['run'] / $three, 3) : 0,
            ],
            'swim_m'    => (int) (round($swimM / 50) * 50),
            'bike_min'  => (int) round($totals['bike']),
            'run_km'    => round($runKm, 1),
            'hard_pct'  => $three > 0 ? (int) round($hard / $three * 100) : 0,
            'max_min'   => (int) max(1, collect($days)->flatMap(fn ($d) => $d['items'])->max('minutes') ?? 1),
            'days'      => $days,
        ];
    }

    /** Eine Einheit als Balken: Sportart, Name, Dauer, bei der Koppel zwei Teile. */
    private static function item(TrainingSession $s): array
    {
        $steps   = is_array($s->steps) ? $s->steps : [];
        $minutes = (float) ($s->duration_min ?? 0);
        $sport   = self::sportOf($s);
        $hard    = 0.0;
        $swimM   = 0;

        foreach (WorkoutExecution::unfold($steps) as $st) {
            $min = (float) ($st['duration_min'] ?? 0);
            if ((int) ($st['zone'] ?? 0) >= self::HARD_ZONE || (float) ($st['power_low'] ?? 0) >= self::HARD_POWER) {
                $hard += $min;
            }
            if (! empty($st['swim']) && ($st['type'] ?? null) !== 'rest') {
                $swimM += (int) ($st['distance_m'] ?? 0);
            }
        }

        if ($sport === 'brick') {
            $bikeMin = 0.0;
            $runMin  = 0.0;
            foreach ($steps as $st) {
                $m = (float) ($st['duration_min'] ?? 0) * max(1, (int) ($st['repetitions'] ?? 1));
                ($st['part'] ?? 'bike') === 'run' ? $runMin += $m : $bikeMin += $m;
            }
            $parts = [['sport' => 'bike', 'minutes' => $bikeMin], ['sport' => 'run', 'minutes' => $runMin]];
            $minutes = $bikeMin + $runMin ?: $minutes;
        } else {
            $parts = [['sport' => $sport, 'minutes' => $minutes]];
        }

        $runKm = 0.0;
        if ($sport === 'run') {
            $runKm = (float) ($s->distance_km ?? 0);
        } elseif ($sport === 'brick') {
            // Der Koppellauf trägt keine Strecke, nur Dauer und Tempo.
            foreach ($steps as $st) {
                if (($st['part'] ?? null) === 'run' && preg_match('/^(\d{1,2}):(\d{2})/', (string) ($st['pace_target'] ?? ''), $m)) {
                    $runKm += (float) ($st['duration_min'] ?? 0) * 60 / ((int) $m[1] * 60 + (int) $m[2]);
                }
            }
        }

        return [
            'id'       => $s->id,
            'sport'    => $sport,
            'title'    => $s->title,
            'minutes'  => (int) round($minutes),
            'parts'    => array_map(fn ($p) => ['sport' => $p['sport'], 'minutes' => (int) round($p['minutes'])], $parts),
            'done'     => $s->status === 'completed',
            'hard_min' => $sport === 'other' ? 0 : $hard,
            'swim_m'   => $swimM,
            'run_km'   => $runKm,
        ];
    }

    private static function sportOf(TrainingSession $s): string
    {
        return match (true) {
            $s->sport_type === TrainingSession::SPORT_BRICK => 'brick',
            $s->sport_type === 'Swim'                         => 'swim',
            in_array($s->sport_type, TrainingSession::BIKE_SPORTS, true) => 'bike',
            $s->isRun()                                       => 'run',
            default                                           => 'other',
        };
    }
}
