<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\BestEffort;
use App\Services\PaceFormat;
use Illuminate\Support\Facades\Log;

/**
 * Imports Strava "best efforts" (fastest 1k/5k/10k/half/marathon section
 * within a run) into the best_efforts table and exposes read helpers for
 * the personal-records UI.
 */
class BestEffortService
{
    /** Tracked distances → canonical distance in meters. */
    public const DISTANCES = [
        '1k'       => 1000,
        '5k'       => 5000,
        '10k'      => 10000,
        'half'     => 21097,
        'marathon' => 42195,
    ];

    /** Display labels per distance key. */
    public const LABELS = [
        '1k'       => '1 km',
        '5k'       => '5 km',
        '10k'      => '10 km',
        'half'     => 'Halbmarathon',
        'marathon' => 'Marathon',
    ];

    /** Tolerance (meters) when matching a Strava effort to a canonical distance. */
    private const TOLERANCE_M = 5;

    /** Schneller ist kein Hobbyläufer auf einem Kilometer (2:23/km) — das ist ein Messfehler. */
    public const MAX_SPEED = 7.0;

    /** Ab 5 km: ein VDOT über Weltklasse ist ein Messfehler. */
    public const MAX_VDOT = 85.0;

    /** Ein Abschnitt darf höchstens so viel länger sein als der Lauf, zu dem er gehört. */
    private const LENGTH_TOLERANCE = 1.03;

    /**
     * Ab 5 km: so viel schneller als der Schnitt des ganzen Laufs darf ein
     * Abschnitt höchstens sein. 5 km in 4:00 in einem Lauf mit 6:24 im
     * Schnitt hieße, der Rest wurde gegangen — eine doppelte Streckenreihe
     * liefert genau das Doppelte.
     */
    private const MAX_OVER_AVERAGE = 1.6;

    /**
     * Extract best efforts from a Strava detail payload, upsert them, and
     * mark the activity as processed.
     *
     * @return string[] distance keys for which this activity is a *new* all-time
     *                  #1 (beating a pre-existing record). Callers decide whether
     *                  to celebrate — backfill of old runs should ignore this.
     */
    public function syncFromActivityData(Activity $activity, array $detail): array
    {
        // Always mark as processed so the backfill never re-fetches this run,
        // even when it has no best efforts (too short / no GPS data).
        $activity->forceFill(['best_efforts_synced_at' => now()])->save();

        $efforts = $detail['best_efforts'] ?? [];
        if (! is_array($efforts) || empty($efforts)) {
            return [];
        }

        $newRecords = [];

        foreach (self::DISTANCES as $key => $distanceM) {
            $effort = $this->matchEffort($efforts, $distanceM);
            if (! $effort) {
                continue;
            }

            $elapsed = (int) $effort['elapsed_time'];
            if ($elapsed <= 0) {
                continue;
            }

            // Eine Bestzeit, die nicht stimmen kann, wird nicht gespeichert:
            // sie stünde auf der Bestzeiten-Seite, löste den Jubel aus und
            // höbe über den VDOT jedes Tempo im Plan.
            if ($reason = self::implausible($activity, $distanceM, $elapsed)) {
                Log::warning('Bestzeit verworfen', [
                    'activity_id' => $activity->id,
                    'user_id'     => $activity->user_id,
                    'distance'    => $key,
                    'elapsed'     => $elapsed,
                    'reason'      => $reason,
                ]);

                continue;
            }

            // Is this the first time we store this distance for this activity?
            $existing = BestEffort::where('activity_id', $activity->id)
                ->where('distance_key', $key)
                ->first();

            // Previous all-time best for this user/distance, excluding this activity.
            $prevBest = BestEffort::where('user_id', $activity->user_id)
                ->where('distance_key', $key)
                ->where('activity_id', '!=', $activity->id)
                ->min('elapsed_time');

            BestEffort::updateOrCreate(
                ['activity_id' => $activity->id, 'distance_key' => $key],
                [
                    'user_id'      => $activity->user_id,
                    'distance_m'   => $distanceM,
                    'elapsed_time' => $elapsed,
                    'achieved_at'  => $activity->start_date,
                ],
            );

            // New record only when this is genuinely new data (not a re-sync)
            // and it beats a pre-existing record.
            if ($existing === null && $prevBest !== null && $elapsed < $prevBest) {
                $newRecords[] = $key;
            }
        }

        return $newRecords;
    }

    /**
     * Kann diese Bestzeit stimmen? Liefert den Grund, wenn nicht.
     *
     * Der höchste VDOT gewinnt ({@see VdotService}), also hebt **eine**
     * falsche Bestzeit sechs Wochen lang jedes Tempo an (03.12.2026: Apple
     * zählte die Strecke von iPhone und Watch zusammen, aus 7:27/km wurden
     * 5 km in 18:35, bei einem Konto VDOT 134). Drei Prüfungen, jede für
     * sich erklärbar:
     *
     * - schneller als 2:23/km, ab 5 km ein VDOT über 85 (Weltklasse)
     * - der Abschnitt ist länger als der Lauf, zu dem er gehört
     * - ab 5 km: mehr als 1,6-mal so schnell wie der ganze Lauf im Schnitt
     *
     * Bewusst **kein** Vergleich mit der bisherigen Form: ein echtes Rennen
     * darf 14 % über der gespeicherten Schwelle liegen (so gelaufen am
     * 12.08.2026), und genau das soll die Tempi heben. Ein GPS-Sprung von
     * wenigen hundert Metern fällt durch dieses Netz — er ändert Lauf und
     * Abschnitt zugleich.
     */
    public static function implausible(?Activity $activity, int $distanceM, int $elapsed): ?string
    {
        if ($distanceM <= 0 || $elapsed <= 0) {
            return 'ohne Strecke oder Zeit';
        }

        $speed = $distanceM / $elapsed;

        if ($speed > self::MAX_SPEED) {
            return 'schneller als 2:23/km';
        }

        $long = $distanceM >= self::DISTANCES['5k'];

        if ($long && (Vdot::fromPerformance($distanceM, $elapsed) ?? 0) > self::MAX_VDOT) {
            return 'VDOT über ' . (int) self::MAX_VDOT;
        }

        if (! $activity) {
            return null;
        }

        $length = (float) $activity->distance;

        if ($length > 0 && $distanceM > $length * self::LENGTH_TOLERANCE) {
            return 'länger als der Lauf';
        }

        $time = (int) ($activity->moving_time ?: $activity->elapsed_time);

        if ($long && $length > 0 && $time > 0 && $speed > $length / $time * self::MAX_OVER_AVERAGE) {
            return 'mehr als 1,6-mal so schnell wie der Lauf im Schnitt';
        }

        return null;
    }

    /**
     * Top 3 fastest efforts per tracked distance for a user, display-ready.
     *
     * @return array<int, array{key:string,label:string,distance_m:int,entries:array}>
     */
    public function topThree(int $userId): array
    {
        $rows = BestEffort::where('user_id', $userId)
            ->whereIn('distance_key', array_keys(self::DISTANCES))
            ->with('activity:id,name,source')
            ->orderBy('distance_key')
            ->orderBy('elapsed_time')
            ->get();

        $grouped = $rows->groupBy('distance_key');

        $result = [];
        foreach (self::DISTANCES as $key => $distanceM) {
            $entries = ($grouped[$key] ?? collect())
                ->take(3)
                ->values()
                ->map(fn (BestEffort $be, int $i) => [
                    'rank'           => $i + 1,
                    'time_formatted' => $this->formatDuration($be->elapsed_time),
                    'pace'           => $this->pacePerKm($be->elapsed_time, $be->distance_m),
                    'date'           => $be->achieved_at->format('d.m.Y'),
                    'activity_id'    => $be->activity_id,
                    'activity_name'  => $be->activity?->display_name,
                ])
                ->toArray();

            $result[] = [
                'key'        => $key,
                'label'      => self::LABELS[$key],
                'distance_m' => $distanceM,
                'entries'    => $entries,
            ];
        }

        return $result;
    }

    /**
     * Die Bestzeit, die eine Aktivität aufgestellt hat — für das Vollbild
     * „Neue Bestzeit“ auf dem Dashboard und das Story-Bild dazu.
     *
     * Hat ein Lauf mehrere Bestzeiten (5 km und 10 km), zählt die längste:
     * sie ist die größere Leistung. Verglichen wird mit dem besten Wert vor
     * diesem Lauf; gab es keinen, ist es keine neue Bestzeit, sondern eine
     * erste Zeit, und es gibt nichts zu feiern.
     *
     * @return array{distance: string, seconds: int, previous_seconds: int, pace: string, activity_id: int, activity_name: ?string, date: string}|null
     */
    public function celebration(int $userId, int $activityId): ?array
    {
        $efforts = BestEffort::where('user_id', $userId)
            ->where('activity_id', $activityId)
            ->with('activity:id,name,source,start_date')
            ->get()
            ->sortByDesc('distance_m');

        foreach ($efforts as $effort) {
            $previous = BestEffort::where('user_id', $userId)
                ->where('distance_key', $effort->distance_key)
                ->where('activity_id', '!=', $activityId)
                ->where('achieved_at', '<', $effort->achieved_at)
                ->min('elapsed_time');

            if ($previous === null || $effort->elapsed_time >= $previous) {
                continue;
            }

            return [
                'distance'         => self::LABELS[$effort->distance_key] ?? $effort->distance_key,
                'seconds'          => $effort->elapsed_time,
                'previous_seconds' => (int) $previous,
                'pace'             => $this->pacePerKm($effort->elapsed_time, $effort->distance_m),
                'activity_id'      => $activityId,
                'activity_name'    => $effort->activity?->display_name,
                'date'             => $effort->achieved_at->toDateString(),
            ];
        }

        return null;
    }

    /**
     * Per-distance time series of every effort (oldest → newest) for the chart.
     *
     * @return array<string, array<int, array{date:string,elapsed_time:int,time_formatted:string}>>
     */
    public function history(int $userId): array
    {
        $rows = BestEffort::where('user_id', $userId)
            ->whereIn('distance_key', array_keys(self::DISTANCES))
            ->orderBy('achieved_at')
            ->get(['distance_key', 'achieved_at', 'elapsed_time']);

        $history = [];
        foreach (array_keys(self::DISTANCES) as $key) {
            $history[$key] = [];
        }

        foreach ($rows as $be) {
            $history[$be->distance_key][] = [
                'date'           => $be->achieved_at->format('Y-m-d'),
                'elapsed_time'   => $be->elapsed_time,
                'time_formatted' => $this->formatDuration($be->elapsed_time),
            ];
        }

        return $history;
    }

    /**
     * Bestzeiten aus Messpunkten, in Stravas Form (`distance`, `elapsed_time`),
     * damit `syncFromActivityData()` sie unverändert verarbeitet.
     *
     * Garmin liefert keine `best_efforts`, nur Messpunkte mit Zeit und
     * zurückgelegter Strecke (Entscheidung von Jan: selbst berechnen). Gesucht
     * wird je Distanz das kürzeste Zeitfenster, in dem sie gelaufen wurde:
     * Start auf einem Messpunkt, das Ende zwischen zwei Punkten linear
     * eingepasst — bei einem Punkt pro Sekunde ein Fehler unter einer Sekunde.
     *
     * Gemessen wird Uhrzeit, nicht Bewegungszeit. Eine Ampelpause gehört zu
     * dieser Zeit dazu; sonst wären 5 km mit zwei Minuten Stehen eine
     * Bestzeit, die nie gelaufen wurde.
     *
     * @param  list<array{0: int|float, 1: int|float}>  $points  [Sekunden, Meter gesamt], zeitlich sortiert
     * @return list<array{name: string, distance: int, elapsed_time: int}>
     */
    public static function effortsFromStream(array $points): array
    {
        $count = count($points);
        if ($count < 2) {
            return [];
        }

        $total   = (float) $points[$count - 1][1] - (float) $points[0][1];
        $efforts = [];

        foreach (self::DISTANCES as $key => $distanceM) {
            if ($total < $distanceM) {
                continue;
            }

            $best = null;
            $end  = 0;

            for ($start = 0; $start < $count; $start++) {
                $target = (float) $points[$start][1] + $distanceM;

                if ($end < $start) {
                    $end = $start;
                }
                while ($end < $count && (float) $points[$end][1] < $target) {
                    $end++;
                }
                if ($end >= $count) {
                    break;
                }

                // Zwischen dem letzten Punkt davor und diesem einpassen.
                [$t1, $d1] = $points[$end];
                [$t0, $d0] = $points[max($end - 1, $start)];
                $reachedAt = $d1 > $d0
                    ? $t0 + ($target - $d0) / ($d1 - $d0) * ($t1 - $t0)
                    : $t1;

                $elapsed = $reachedAt - $points[$start][0];
                if ($elapsed > 0 && ($best === null || $elapsed < $best)) {
                    $best = $elapsed;
                }
            }

            if ($best !== null) {
                $efforts[] = ['name' => $key, 'distance' => $distanceM, 'elapsed_time' => (int) round($best)];
            }
        }

        return $efforts;
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /** Find the Strava effort whose distance matches the canonical distance. */
    private function matchEffort(array $efforts, int $distanceM): ?array
    {
        foreach ($efforts as $effort) {
            if (! isset($effort['distance'], $effort['elapsed_time'])) {
                continue;
            }
            if (abs((int) round($effort['distance']) - $distanceM) <= self::TOLERANCE_M) {
                return $effort;
            }
        }
        return null;
    }

    /** Seconds → "M:SS" or "H:MM:SS". */
    private function formatDuration(int $sec): string
    {
        $h = intdiv($sec, 3600);
        $m = intdiv($sec % 3600, 60);
        $s = $sec % 60;

        return $h > 0
            ? sprintf('%d:%02d:%02d', $h, $m, $s)
            : sprintf('%d:%02d', $m, $s);
    }

    /** Pace per km as "M:SS". */
    private function pacePerKm(int $sec, int $distanceM): string
    {
        if ($distanceM <= 0) {
            return '–';
        }
        $secPerKm = (int) round($sec * 1000 / $distanceM);

        return PaceFormat::fromSeconds($secPerKm);
    }
}
