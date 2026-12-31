<?php

namespace App\Services\Ride;

use App\Models\Activity;
use App\Services\Fit\FitWriter;
use Illuminate\Support\Str;

/**
 * Eine Fahrt aus Zone3 Ride als FIT-Datei, damit sie in eine andere
 * Trainings-App geladen werden kann (Garmin Connect, intervals.icu …).
 *
 * Garmin gibt Partnern keinen Weg, eine Aktivität hochzuladen — die Activity
 * API liefert nur heraus. Die Datei ist darum der Weg, den es gibt: der
 * Athlet lädt sie und importiert sie dort von Hand.
 *
 * Inhalt: Messpunkte alle zwei Sekunden (Watt, Puls, Tritt, Tempo, Strecke),
 * je Abschnitt des Workouts eine Runde, die Summen der Fahrt. Sportart
 * Radfahren, Unterart „virtuell“ wie bei Zwift und ROUVY.
 *
 * Kommt dieselbe Fahrt danach von der anderen App zurück (Garmin schickt
 * auch von Hand importierte Aktivitäten), hängt der gewöhnliche
 * Zwillingsabgleich sie an diese Zeile — es entsteht keine zweite.
 */
class RideFitFile
{
    private const SPORT_CYCLING = 2;
    private const SUB_SPORT_VIRTUAL = 58;

    /** FIT: „development“ — Zone3 hat keine Herstellernummer von Garmin. */
    private const MANUFACTURER = 255;

    /** ANT+-Gerätearten: Fitnessgerät (Rollentrainer) und Pulsgurt. */
    private const DEVICE_TRAINER = 17;
    private const DEVICE_HEART_RATE = 120;

    private const EVENT_TIMER = 0;
    private const EVENT_LAP = 9;
    private const EVENT_SESSION = 8;
    private const EVENT_ACTIVITY = 26;
    private const START = 0;
    private const STOP = 1;
    private const STOP_ALL = 4;

    /** Gibt es zu dieser Aktivität eine Datei? */
    public static function available(Activity $activity): bool
    {
        return $activity->ride_start !== null && $activity->stream()->exists();
    }

    public static function filename(Activity $activity): string
    {
        $name = Str::slug((string) $activity->name, '-', 'de') ?: 'fahrt';

        return 'zone3-ride-'.$activity->start_date->format('Y-m-d').'-'.Str::limit($name, 40, '').'.fit';
    }

    /** Die Datei, oder null ohne Messpunkte. */
    public static function for(Activity $activity): ?string
    {
        $data = $activity->stream?->data;
        if ($activity->ride_start === null || ! $data || empty($data['t'])) {
            return null;
        }

        // Nur die Fahrt selbst: übernommene Summen gehören nicht zu ihren Messpunkten.
        if (RideTotals::borrowed($activity)) {
            $activity = (clone $activity)->fill(RideTotals::own($activity->laps));
        }

        $t0   = (int) $activity->ride_start;
        $last = $t0 + (int) end($data['t']);
        $end  = max($last, $t0 + (int) $activity->elapsed_time);
        $w    = new FitWriter;

        $w->message(0, 0, [
            [0, FitWriter::ENUM, 4], // activity
            [1, FitWriter::UINT16, self::MANUFACTURER],
            [2, FitWriter::UINT16, 1],
            [3, FitWriter::UINT32Z, $activity->id],
            [4, FitWriter::UINT32, FitWriter::time($t0)],
        ]);

        // Wer aufgezeichnet hat: Zone3 als Ersteller, der Trainer und, mit
        // Puls, der Gurt. ROUVYs Datei nennt ihre Geräte genauso; ob Garmin
        // Connect davon die Trainingsbelastung abhängig macht, ist offen.
        $devices = [[0, null]];
        $devices[] = [1, self::DEVICE_TRAINER];
        if (array_filter($data['hr'] ?? [])) {
            $devices[] = [2, self::DEVICE_HEART_RATE];
        }
        foreach ($devices as [$index, $type]) {
            $w->message(6, 23, [
                [253, FitWriter::UINT32, FitWriter::time($t0)],
                [0, FitWriter::UINT8, $index],
                [1, FitWriter::UINT8, $type],
                [2, FitWriter::UINT16, $index === 0 ? self::MANUFACTURER : null],
            ]);
        }

        $w->message(1, 21, [
            [253, FitWriter::UINT32, FitWriter::time($t0)],
            [0, FitWriter::ENUM, self::EVENT_TIMER],
            [1, FitWriter::ENUM, self::START],
        ]);

        $maxWatts = 0;
        $work     = 0.0;
        foreach (self::everySecond($data) as $row) {
            $maxWatts = max($maxWatts, (int) $row['w']);
            $work    += (float) $row['w'];

            $w->message(2, 20, [
                [253, FitWriter::UINT32, FitWriter::time($t0 + $row['t'])],
                [3, FitWriter::UINT8, $row['hr']],
                [4, FitWriter::UINT8, $row['cad']],
                [5, FitWriter::UINT32, $row['d'] !== null ? $row['d'] * 100 : null],
                [6, FitWriter::UINT16, $row['v'] !== null ? $row['v'] * 1000 : null],
                [7, FitWriter::UINT16, $row['w']],
            ]);
        }

        $w->message(1, 21, [
            [253, FitWriter::UINT32, FitWriter::time($end)],
            [0, FitWriter::ENUM, self::EVENT_TIMER],
            [1, FitWriter::ENUM, self::STOP_ALL],
        ]);

        $laps = self::laps($activity, $t0, $end);
        foreach ($laps as $i => $lap) {
            $w->message(3, 19, [
                [254, FitWriter::UINT16, $i],
                [253, FitWriter::UINT32, FitWriter::time($lap['to'])],
                [2, FitWriter::UINT32, FitWriter::time($lap['from'])],
                [0, FitWriter::ENUM, self::EVENT_LAP],
                [1, FitWriter::ENUM, self::STOP],
                [7, FitWriter::UINT32, ($lap['to'] - $lap['from']) * 1000],
                [8, FitWriter::UINT32, $lap['moving'] * 1000],
                [9, FitWriter::UINT32, $lap['distance'] !== null ? $lap['distance'] * 100 : null],
                [13, FitWriter::UINT16, $lap['speed'] !== null ? $lap['speed'] * 1000 : null],
                [15, FitWriter::UINT8, $lap['hr']],
                [17, FitWriter::UINT8, $lap['cadence']],
                [19, FitWriter::UINT16, $lap['watts']],
                [24, FitWriter::ENUM, 0], // von Hand: die Runde folgt dem Workout
                [25, FitWriter::ENUM, self::SPORT_CYCLING],
                [39, FitWriter::ENUM, self::SUB_SPORT_VIRTUAL],
            ]);
        }

        $w->message(4, 18, [
            [254, FitWriter::UINT16, 0],
            [253, FitWriter::UINT32, FitWriter::time($end)],
            [2, FitWriter::UINT32, FitWriter::time($t0)],
            [0, FitWriter::ENUM, self::EVENT_SESSION],
            [1, FitWriter::ENUM, self::STOP],
            [5, FitWriter::ENUM, self::SPORT_CYCLING],
            [6, FitWriter::ENUM, self::SUB_SPORT_VIRTUAL],
            [7, FitWriter::UINT32, ($end - $t0) * 1000],
            [8, FitWriter::UINT32, (int) $activity->moving_time * 1000],
            [9, FitWriter::UINT32, $activity->distance !== null ? $activity->distance * 100 : null],
            [14, FitWriter::UINT16, $activity->average_speed ? $activity->average_speed * 1000 : null],
            [15, FitWriter::UINT16, $activity->max_speed ? $activity->max_speed * 1000 : null],
            [16, FitWriter::UINT8, $activity->average_heartrate ?: null],
            [17, FitWriter::UINT8, $activity->max_heartrate ?: null],
            [20, FitWriter::UINT16, $activity->average_watts],
            [21, FitWriter::UINT16, $maxWatts ?: null],
            [34, FitWriter::UINT16, $activity->weighted_average_watts],
            [48, FitWriter::UINT32, $work > 0 ? (int) round($work) : null], // Arbeit in Joule
            // Auf dem Rad entspricht ein Kilojoule Arbeit rund einer Kilokalorie.
            [11, FitWriter::UINT16, $work > 0 ? (int) round($work / 1000) : null],
            [59, FitWriter::UINT32, (int) $activity->moving_time * 1000],
            [25, FitWriter::UINT16, 0],
            [26, FitWriter::UINT16, count($laps)],
            [28, FitWriter::ENUM, 0], // activity_end
        ]);

        $w->message(5, 34, [
            [253, FitWriter::UINT32, FitWriter::time($end)],
            [0, FitWriter::UINT32, (int) $activity->moving_time * 1000],
            [1, FitWriter::UINT16, 1],
            [2, FitWriter::ENUM, 0], // manual
            [3, FitWriter::ENUM, self::EVENT_ACTIVITY],
            [4, FitWriter::ENUM, self::STOP],
            [5, FitWriter::UINT32, FitWriter::time($end + $activity->start_date->getOffset())],
        ]);

        return $w->bytes();
    }

    /**
     * Die Messpunkte im Sekundentakt. Gespeichert ist alle zwei Sekunden ein
     * Punkt; Garmin Connect rechnet aber jeden Punkt als eine Sekunde (Jans
     * Import vom 25.12.2026: 143 W im Schnitt, aber nur 91 kJ Arbeit und 73 W
     * über 20 min — genau die Hälfte). Zwischen zwei Punkten im Abstand von
     * zwei Sekunden steht darum ihr Mittel. Größere Lücken sind Pausen und
     * bleiben Lücken.
     *
     * @return list<array{t:int, w:?int, hr:?int, cad:?int, v:?float, d:?float}>
     */
    private static function everySecond(array $data): array
    {
        $at = fn (int $i) => [
            't'   => (int) $data['t'][$i],
            'w'   => isset($data['w'][$i]) ? (int) $data['w'][$i] : null,
            'hr'  => isset($data['hr'][$i]) ? (int) $data['hr'][$i] : null,
            'cad' => isset($data['cad'][$i]) ? (int) $data['cad'][$i] : null,
            'v'   => isset($data['v'][$i]) ? (float) $data['v'][$i] : null,
            'd'   => isset($data['d'][$i]) ? (float) $data['d'][$i] : null,
        ];
        $mid = fn ($a, $b) => $a === null || $b === null ? ($a ?? $b) : ($a + $b) / 2;

        $rows  = [];
        $count = count($data['t']);
        for ($i = 0; $i < $count; $i++) {
            $row = $at($i);
            if ($rows && $row['t'] - end($rows)['t'] === 2) {
                $prev   = end($rows);
                $rows[] = [
                    't'   => $prev['t'] + 1,
                    'w'   => ($m = $mid($prev['w'], $row['w'])) === null ? null : (int) round($m),
                    'hr'  => ($m = $mid($prev['hr'], $row['hr'])) === null ? null : (int) round($m),
                    'cad' => ($m = $mid($prev['cad'], $row['cad'])) === null ? null : (int) round($m),
                    'v'   => $mid($prev['v'], $row['v']),
                    'd'   => $mid($prev['d'], $row['d']),
                ];
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Die Runden der Fahrt mit ihrer Zeit nach der Uhr. Ohne Runden (sehr
     * alte Fahrt) ist die ganze Fahrt eine.
     *
     * @return list<array{from:int, to:int, moving:int, distance:?float, speed:?float, hr:?int, cadence:?int, watts:?int}>
     */
    private static function laps(Activity $activity, int $t0, int $end): array
    {
        $out = [];

        foreach ((array) $activity->laps as $lap) {
            $from = $lap['ride']['from'] ?? null;
            $to   = $lap['ride']['to'] ?? null;
            if ($from === null || $to === null || $to <= $from) {
                continue;
            }

            $out[] = [
                'from'     => $t0 + (int) $from,
                'to'       => $t0 + (int) $to,
                'moving'   => (int) ($lap['moving_time'] ?? $to - $from),
                'distance' => isset($lap['distance']) ? (float) $lap['distance'] : null,
                'speed'    => isset($lap['average_speed']) ? (float) $lap['average_speed'] : null,
                'hr'       => isset($lap['average_heartrate']) ? (int) round($lap['average_heartrate']) : null,
                'cadence'  => isset($lap['average_cadence']) ? (int) $lap['average_cadence'] : null,
                'watts'    => isset($lap['average_watts']) ? (int) round($lap['average_watts']) : null,
            ];
        }

        return $out ?: [[
            'from'     => $t0,
            'to'       => $end,
            'moving'   => (int) $activity->moving_time,
            'distance' => $activity->distance !== null ? (float) $activity->distance : null,
            'speed'    => $activity->average_speed ? (float) $activity->average_speed : null,
            'hr'       => $activity->average_heartrate ? (int) round($activity->average_heartrate) : null,
            'cadence'  => null,
            'watts'    => $activity->average_watts ? (int) round($activity->average_watts) : null,
        ]];
    }
}
