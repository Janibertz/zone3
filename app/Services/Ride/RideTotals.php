<?php

namespace App\Services\Ride;

use App\Models\Activity;

/**
 * Die Summen einer Fahrt aus Zone3 Ride, wenn ein anderes Gerät mitschrieb.
 *
 * Reißt am Laptop die Verbindung ab und der Edge am Lenker läuft weiter, ist
 * dessen Aufzeichnung viel länger als die Fahrt. Dann übernimmt die Fahrt nur
 * die Summen (Dauer, Strecke, Puls); Runden, Messpunkte, Watt und damit
 * Soll/Ist bleiben ihre eigenen. Es geht nichts verloren, und weil die eigenen
 * Summen in den Runden stehen, lässt sich das Übernommene zurücknehmen.
 */
class RideTotals
{
    /** Diese Felder übernimmt eine Fahrt von einer viel längeren Aufzeichnung. */
    public const FIELDS = ['moving_time', 'elapsed_time', 'distance', 'average_speed', 'average_heartrate'];

    /** Erst wenn so viel (gefahrene Sekunden) über die Fahrt hinausgeht. */
    public const REST_SECONDS = 1200;

    /**
     * Die Summen der Fahrt selbst, aus ihren Runden.
     *
     * @return array<string, int|float|null>|null  null ohne Runden aus Zone3 Ride
     */
    public static function own(?array $laps): ?array
    {
        $laps = array_values(array_filter($laps ?? [], fn ($l) => isset($l['ride']['to'])));
        if (! $laps) {
            return null;
        }

        $moving   = (int) array_sum(array_column($laps, 'moving_time'));
        $distance = (float) array_sum(array_column($laps, 'distance'));
        $withHr   = array_filter($laps, fn ($l) => ! empty($l['average_heartrate']));
        $hrTime   = array_sum(array_column($withHr, 'moving_time'));

        return [
            'moving_time'       => $moving,
            'elapsed_time'      => max($moving, (int) max(array_map(fn ($l) => $l['ride']['to'], $laps))),
            'distance'          => round($distance, 1),
            'average_speed'     => $moving > 0 && $distance > 0 ? round($distance / $moving, 3) : null,
            'average_heartrate' => $hrTime > 0
                ? round(array_sum(array_map(fn ($l) => $l['average_heartrate'] * $l['moving_time'], $withHr)) / $hrTime, 1)
                : null,
        ];
    }

    /** Trägt die Fahrt gerade die Summen einer längeren Aufzeichnung? */
    public static function borrowed(Activity $ride): bool
    {
        $own = self::own($ride->laps);

        return $own !== null && (int) $ride->moving_time > $own['moving_time'] + 60;
    }

    /** Wie lange die Leistung der Fahrt gemessen wurde — nie die übernommene Dauer. */
    public static function measuredSeconds(Activity $activity): int
    {
        return (int) (self::own($activity->laps)['moving_time'] ?? $activity->moving_time ?? 0);
    }

    /** Die Summen einer Aufzeichnung, ohne leere Felder. */
    public static function of(array|Activity $recording): array
    {
        $out = [];
        foreach (self::FIELDS as $field) {
            if (! empty($recording[$field])) {
                $out[$field] = $recording[$field];
            }
        }

        return $out;
    }
}
