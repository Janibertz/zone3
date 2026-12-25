<?php

namespace App\Services\Ride;

use App\Models\Activity;
use App\Services\Run\StreamSampler;

/**
 * Fahrpunkte (Jan, 24.12.2026): wer in Zone3 Ride eine geplante Einheit fährt,
 * sammelt Punkte für die Zeit im Zielbereich. Die eine Stelle für die Regel;
 * {@see \App\Services\Points\Points} ruft sie nur auf.
 *
 *  - 1 Punkt je 2 Minuten im Zielbereich, in Belastungsabschnitten doppelt
 *  - höchstens 30 je Fahrt
 *  - der Zielbereich ist der des Abschnitts, mindestens ±3 % wie im Soll/Ist
 *  - freie Abschnitte (ERG aus) und FTP-Tests zählen nicht: dort gibt es kein Ziel
 *
 * Gerechnet aus den Messpunkten der Fahrt, nichts wird mitgeschrieben.
 */
class RidePoints
{
    public const SECONDS_PER_POINT = 120;
    public const WORK_FACTOR       = 2;
    public const MAX_PER_RIDE      = 30;

    /**
     * @return array{points:int, minutes:int}|null  null, wenn die Aktivität keine Fahrt aus Ride mit Zielbereichen ist
     */
    public function forActivity(Activity $activity): ?array
    {
        if ($activity->ride_start === null) {
            return null;
        }
        $laps = array_values(array_filter($activity->laps ?? [], fn ($l) => isset($l['ride']['target'])));
        if (! $laps || array_filter($laps, fn ($l) => ! empty($l['ride']['test']))) {
            return null;
        }
        $data = $activity->stream?->data;
        if (empty($data['t']) || empty($data['w'])) {
            return null;
        }

        $t0      = (int) $data['t'][0];
        $inZone  = 0;
        $credit  = 0.0;

        foreach ($laps as $lap) {
            $ride = $lap['ride'];
            if (! empty($ride['free'])) {
                continue;
            }
            $target = max(1, (int) $ride['target']);
            $low    = min((int) $ride['low'], (int) round($target * (1 - RideExecution::TOLERANCE)));
            $high   = max((int) $ride['high'], (int) round($target * (1 + RideExecution::TOLERANCE)));

            $seconds = 0;
            foreach ($data['t'] as $i => $t) {
                $rel = (int) $t - $t0;
                $w   = $data['w'][$i] ?? null;
                if ($rel >= (int) $ride['from'] && $rel < (int) $ride['to'] && $w !== null && $w >= $low && $w <= $high) {
                    $seconds += StreamSampler::INTERVAL;
                }
            }

            $inZone += $seconds;
            $credit += $seconds * (($ride['kind'] ?? 'work') === 'work' ? self::WORK_FACTOR : 1);
        }

        $points = min(self::MAX_PER_RIDE, (int) floor($credit / self::SECONDS_PER_POINT));

        return $points > 0 ? ['points' => $points, 'minutes' => (int) round($inZone / 60)] : null;
    }
}
