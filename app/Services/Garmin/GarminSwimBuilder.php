<?php

namespace App\Services\Garmin;

use App\Models\TrainingSession;
use InvalidArgumentException;

/**
 * Eine Schwimmeinheit aus einem eigenen Workout (Paket 4) als Beckenschwimmen
 * für die Training API V2 (`sport = LAP_SWIMMING`, Jan 08.12.2026: nur Garmin).
 *
 * - Bahnlänge am Workout (`poolLength` in Metern), Strecken in Metern.
 * - Abschnitt mit Wiederholungen → `WorkoutRepeatStep` aus Strecke und
 *   Pause (`FIXED_REST`, Sekunden, Intensität `REST`).
 * - Lage → `strokeType`, Technik → `strokeType = DRILL`, Beine/Arme →
 *   `drillType = KICK|PULL`, das erste Material → `equipmentType`.
 * - Kein Tempoziel auf der Uhr: das Tempo je 100 m steht in der
 *   Beschreibung des Schritts.
 *
 * Ungeprüft gegen einen echten Aufruf: die Namen der Aufzählungen
 * (`strokeType`, `drillType`, `equipmentType`, `FIXED_REST`) stammen aus der
 * Spezifikation, nicht aus einer Antwort von Garmin. Lehnt Garmin ein
 * Workout ab, überspringt der Abgleich nur dieses (siehe GarminWorkoutSync).
 */
class GarminSwimBuilder
{
    public const STROKES = [
        'free'   => 'FREESTYLE',
        'back'   => 'BACKSTROKE',
        'breast' => 'BREASTSTROKE',
        'fly'    => 'FLY',
        'im'     => 'IM',
        'choice' => 'MIXED',
    ];

    public const EQUIPMENT = [
        'pull_buoy' => 'SWIM_PULL_BUOY',
        'paddles'   => 'SWIM_PADDLES',
        'fins'      => 'SWIM_FINS',
        'kickboard' => 'SWIM_KICKBOARD',
    ];

    /** Eine geplante Schwimmeinheit mit Abschnitten aus dem Builder. */
    public static function supports(TrainingSession $session): bool
    {
        return $session->type === 'cross_training'
            && $session->sport_type === 'Swim'
            && is_array($session->steps)
            && collect($session->steps)->contains(fn ($s) => is_array($s) && ($s['swim'] ?? false) && ($s['distance_m'] ?? 0) > 0);
    }

    /** @return array<string, mixed> */
    public function forSession(TrainingSession $session): array
    {
        $steps = array_values(array_filter($session->steps ?? [], 'is_array'));
        $pool  = (int) (collect($steps)->firstWhere('pool_m')['pool_m'] ?? 25);
        $order = 0;
        $out   = [];

        for ($i = 0; $i < count($steps); $i++) {
            $step = $steps[$i];
            if (($step['type'] ?? null) === 'rest') {
                // Eine Pause ohne Abschnitt davor (kommt aus dem Builder nicht vor).
                $out[] = $this->rest($step, ++$order);
                continue;
            }

            $reps = max(1, (int) ($step['repetitions'] ?? 1));
            $rest = isset($steps[$i + 1]) && ($steps[$i + 1]['type'] ?? null) === 'rest'
                && max(1, (int) ($steps[$i + 1]['repetitions'] ?? 1)) === $reps
                ? $steps[++$i]
                : null;

            if ($reps === 1) {
                $out[] = $this->swim($step, ++$order);
                if ($rest) {
                    $out[] = $this->rest($rest, ++$order);
                }
                continue;
            }

            $repeat = [
                'type'        => 'WorkoutRepeatStep',
                'stepOrder'   => ++$order,
                'repeatType'  => 'REPEAT_UNTIL_STEPS_CMPLT',
                'repeatValue' => $reps,
                'steps'       => [],
            ];
            $repeat['steps'][] = $this->swim($step, ++$order, inRepeat: true);
            if ($rest) {
                $repeat['steps'][] = $this->rest($rest, ++$order);
            }
            $out[] = $repeat;
        }

        if ($order > GarminWorkoutBuilder::MAX_STEPS) {
            throw new InvalidArgumentException("Workout hat {$order} Schritte, Garmin nimmt hoechstens " . GarminWorkoutBuilder::MAX_STEPS . '.');
        }

        return [
            'workoutName'                => mb_substr($session->titleWithDayPart() ?: 'Schwimmen', 0, 50, 'UTF-8'),
            'description'                => $session->description ? mb_substr($session->description, 0, 1024, 'UTF-8') : null,
            'sport'                      => 'LAP_SWIMMING',
            'poolLength'                 => (float) $pool,
            'poolLengthUnit'             => 'METER',
            'workoutProvider'            => GarminWorkoutBuilder::PROVIDER,
            'workoutSourceId'            => GarminWorkoutBuilder::PROVIDER,
            'isSessionTransitionEnabled' => false,
            'segments'                   => [[
                'segmentOrder'   => 1,
                'sport'          => 'LAP_SWIMMING',
                'poolLength'     => (float) $pool,
                'poolLengthUnit' => 'METER',
                'steps'          => $out,
            ]],
        ];
    }

    /** @param array<string, mixed> $step */
    private function swim(array $step, int $order, bool $inRepeat = false): array
    {
        $drill = $step['drill'] ?? 'full';
        $equipment = array_values(array_filter(array_map(
            fn ($e) => self::EQUIPMENT[$e] ?? null,
            is_array($step['equipment'] ?? null) ? $step['equipment'] : [],
        )));

        $text = implode(' · ', array_filter([
            $step['label'] ?? null,
            ($step['detail'] ?? null) !== ($step['label'] ?? null) ? ($step['detail'] ?? null) : null,
            ! empty($step['pace_100m']) ? $step['pace_100m'] . ' /100 m' : null,
        ]));

        return [
            'type'              => 'WorkoutStep',
            'stepOrder'         => $order,
            'intensity'         => match ($step['type'] ?? 'work') {
                'warmup'   => 'WARMUP',
                'cooldown' => 'COOLDOWN',
                default    => $inRepeat ? 'INTERVAL' : 'ACTIVE',
            },
            'description'       => $text !== '' ? mb_substr($text, 0, 512, 'UTF-8') : null,
            'durationType'      => 'DISTANCE',
            'durationValue'     => (float) (int) ($step['distance_m'] ?? 0),
            'durationValueType' => 'METER',
            'targetType'        => 'OPEN',
            'targetValue'       => null,
            'targetValueLow'    => null,
            'targetValueHigh'   => null,
            'targetValueType'   => null,
            'strokeType'        => $drill === 'drill' ? 'DRILL' : (self::STROKES[$step['stroke'] ?? 'free'] ?? 'FREESTYLE'),
            'drillType'         => match ($drill) {
                'kick'  => 'KICK',
                'pull'  => 'PULL',
                default => null,
            },
            'equipmentType'     => $equipment[0] ?? 'NONE',
        ];
    }

    /** @param array<string, mixed> $step */
    private function rest(array $step, int $order): array
    {
        return [
            'type'              => 'WorkoutStep',
            'stepOrder'         => $order,
            'intensity'         => 'REST',
            'description'       => 'Pause',
            'durationType'      => 'FIXED_REST',
            'durationValue'     => (float) max(5, (int) round(((float) ($step['duration_min'] ?? 0)) * 60)),
            'durationValueType' => null,
            'targetType'        => 'OPEN',
            'targetValue'       => null,
            'targetValueLow'    => null,
            'targetValueHigh'   => null,
            'targetValueType'   => null,
        ];
    }
}
