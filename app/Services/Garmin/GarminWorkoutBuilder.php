<?php

namespace App\Services\Garmin;

use App\Models\TrainingSession;
use App\Services\Watch\AppleWorkoutWriter;
use InvalidArgumentException;

/**
 * Eine Laufeinheit als Workout fuer die Training API V2.
 *
 * Feldnamen nach der Training API Specification 2.0 (PDF im Portal,
 * Abschnitt 3). Die Schritte kommen in derselben Form wie bei der Apple
 * Watch, und sie werden auch genauso gelesen — zwei Uhren sollen dieselbe
 * Einheit nicht verschieden verstehen:
 *
 * - Eine Strecke ist die Ansage, die Minuten daneben sind nur geschaetzt.
 * - Aufeinanderfolgende Abschnitte mit derselben Wiederholungszahl sind ein
 *   Block (Belastung + Trabpause) → `WorkoutRepeatStep`.
 * - Jeder Abschnitt mit Pace bekommt sie als Ziel, auch Ein- und Auslaufen
 *   (Jan, 05.12.2026: sonst kam der lange Lauf mit Steigerungen fast ganz
 *   ohne Pace auf die Uhr, weil seine lockeren Teile als Ein-/Auslaufen
 *   gespeichert sind). Nur Trabpausen bleiben offen — die laeuft man nach
 *   Gefuehl. Eine einzelne Pace wird ±5 % Geschwindigkeit
 *   (`AppleWorkoutWriter::paceRange()`).
 */
class GarminWorkoutBuilder
{
    /** Garmin: ein Workout mit einer Sportart hat hoechstens 100 Schritte. */
    public const MAX_STEPS = 100;

    /** `workoutProvider` und `workoutSourceId`, je hoechstens 20 Zeichen. */
    public const PROVIDER = 'Zone3';

    public function __construct(
        private readonly AppleWorkoutWriter $steps,
        private readonly GarminStrengthBuilder $strength,
        private readonly GarminSwimBuilder $swim,
        private readonly GarminBikeBuilder $bike,
    ) {}

    /**
     * Was auf die Garmin-Uhr darf: Läufe (ohne Rennen und Rad, siehe
     * `AppleWorkoutWriter::supports()`), Kraft/Rumpf/Mobilität mit
     * Übungen aus dem Katalog, Beckenschwimmen und — nur im Triathlonplan —
     * Rad und Koppel ({@see GarminBikeBuilder}).
     */
    public static function supports(TrainingSession $session): bool
    {
        return AppleWorkoutWriter::supports($session)
            || GarminStrengthBuilder::supports($session)
            || GarminSwimBuilder::supports($session)
            || GarminBikeBuilder::supports($session);
    }

    /** @return array<string, mixed> */
    public function forSession(TrainingSession $session): array
    {
        if (GarminStrengthBuilder::supports($session)) {
            return $this->strength->forSession($session);
        }
        if (GarminSwimBuilder::supports($session)) {
            return $this->swim->forSession($session);
        }
        if (GarminBikeBuilder::supports($session)) {
            return $this->bike->forSession($session, $this);
        }

        return $this->build(
            $session->titleWithDayPart() ?: 'Training',
            $session->description,
            $this->steps->stepsFor($session),
        );
    }

    /**
     * Ersatz, wenn Garmin das Workout ablehnt: heute nur die Koppel, die
     * dann als zwei Workouts (Rad, Lauf) auf die Uhr geht. Sonst keiner.
     *
     * @return list<array<string, mixed>>
     */
    public function fallbackFor(TrainingSession $session): array
    {
        return GarminBikeBuilder::isBrick($session) && GarminBikeBuilder::supports($session)
            ? $this->bike->splitBrick($session, $this)
            : [];
    }

    /**
     * @param  list<array<string, mixed>>  $steps  Schritte im Format von `training_sessions.steps`
     * @return array<string, mixed>
     */
    public function build(string $name, ?string $description, array $steps): array
    {
        $order = 0;
        $out   = $this->blocks(array_values($steps), $order);

        if ($order > self::MAX_STEPS) {
            throw new InvalidArgumentException("Workout hat {$order} Schritte, Garmin nimmt hoechstens " . self::MAX_STEPS . '.');
        }

        return [
            'workoutName'                => mb_substr($name, 0, 50, 'UTF-8'),
            'description'                => $description ? mb_substr($description, 0, 1024, 'UTF-8') : null,
            'sport'                      => 'RUNNING',
            'workoutProvider'            => self::PROVIDER,
            'workoutSourceId'            => self::PROVIDER,
            'isSessionTransitionEnabled' => false,
            'segments'                   => [[
                'segmentOrder' => 1,
                'sport'        => 'RUNNING',
                'steps'        => $out,
            ]],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     * @return list<array<string, mixed>>
     */
    public function blocks(array $steps, int &$order, ?callable $make = null): array
    {
        $make ??= fn (array $step, int $n, bool $inRepeat) => $this->step($step, $n, $inRepeat);

        $out = [];

        for ($i = 0; $i < count($steps); $i++) {
            $reps  = max(1, (int) ($steps[$i]['repetitions'] ?? 1));
            $group = [$steps[$i]];

            while ($reps > 1 && isset($steps[$i + 1]) && (int) ($steps[$i + 1]['repetitions'] ?? 1) === $reps) {
                $group[] = $steps[++$i];
            }

            if ($reps === 1) {
                $out[] = $make($group[0], ++$order, false);
                continue;
            }

            // Die Wiederholung bekommt ihre Nummer vor ihren Schritten —
            // so zaehlt das Beispiel der Spezifikation (2, dann 3).
            $repeat = [
                'type'        => 'WorkoutRepeatStep',
                'stepOrder'   => ++$order,
                'repeatType'  => 'REPEAT_UNTIL_STEPS_CMPLT',
                'repeatValue' => $reps,
                'steps'       => [],
            ];
            foreach ($group as $step) {
                $repeat['steps'][] = $make($step, ++$order, true);
            }

            $out[] = $repeat;
        }

        return $out;
    }

    /** @param array<string, mixed> $step */
    public function step(array $step, int $order, bool $inRepeat): array
    {
        $type      = $step['type'] ?? 'work';
        $intensity = match ($type) {
            'warmup'             => 'WARMUP',
            'cooldown'           => 'COOLDOWN',
            'rest', 'recovery'   => 'RECOVERY',
            default              => $inRepeat ? 'INTERVAL' : 'ACTIVE',
        };

        $meters = (int) ($step['distance_m'] ?? 0);
        $sec    = (int) round(((float) ($step['duration_min'] ?? 0)) * 60);

        [$durationType, $durationValue, $durationUnit] = match (true) {
            $meters > 0 => ['DISTANCE', (float) $meters, 'METER'],
            $sec > 0    => ['TIME', (float) $sec, null],
            // Ohne beides beendet der Athlet den Abschnitt per Rundentaste.
            default     => ['OPEN', null, null],
        };

        $withPace = $intensity !== 'RECOVERY';
        $range    = $withPace ? AppleWorkoutWriter::paceRange($step['pace_target'] ?? null) : null;

        return [
            'type'              => 'WorkoutStep',
            'stepOrder'         => $order,
            'intensity'         => $intensity,
            'description'       => isset($step['label']) ? mb_substr((string) $step['label'], 0, 512, 'UTF-8') : null,
            'durationType'      => $durationType,
            'durationValue'     => $durationValue,
            'durationValueType' => $durationUnit,
            // PACE erwartet Geschwindigkeit in m/s; low ist die langsamere Grenze.
            'targetType'        => $range ? 'PACE' : 'OPEN',
            'targetValue'       => null,
            'targetValueLow'    => $range ? round($range[0], 4) : null,
            'targetValueHigh'   => $range ? round($range[1], 4) : null,
            'targetValueType'   => null,
        ];
    }
}
