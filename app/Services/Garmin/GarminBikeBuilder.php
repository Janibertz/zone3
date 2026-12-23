<?php

namespace App\Services\Garmin;

use App\Models\TrainingSession;
use InvalidArgumentException;

/**
 * Rad und Koppel aus dem Triathlonplan für die Training API V2 (Paket T2,
 * Jan 23.12.2026).
 *
 * - **Nur im Triathlonplan.** Das Rad im Laufplan bleibt bei Zwift (Jan,
 *   28.10.2026: „Rad geht zu Zwift“) — dort ändert sich nichts.
 * - Eine Radeinheit ist `sport = CYCLING`. Ziel je Abschnitt: Watt, wenn
 *   die FTP bekannt ist (`watts`), sonst der Pulsbereich (`hr_low`/`hr_high`,
 *   siehe `TriathlonWorkouts::withHeartRate()`), sonst offen.
 * - Die Koppel ist `sport = MULTI_SPORT` mit zwei Segmenten (CYCLING, dann
 *   RUNNING) und `isSessionTransitionEnabled = true`: die Uhr führt durch
 *   Rad, Wechsel und Lauf in einer Aufzeichnung.
 *
 * Ungeprüft gegen einen echten Aufruf: `CYCLING`, `MULTI_SPORT`,
 * `targetType = POWER|HEART_RATE` mit Bereich in Watt bzw. Schlägen stammen
 * aus der Spezifikation. Lehnt Garmin ein Workout ab, überspringt der
 * Abgleich nur dieses (siehe GarminWorkoutSync).
 */
class GarminBikeBuilder
{
    /** Garmin: ein Multisport-Workout hat höchstens 250 Schritte. */
    public const MAX_STEPS_MULTI = 250;

    public static function supports(TrainingSession $session): bool
    {
        if ($session->type !== 'cross_training' || ! is_array($session->steps) || $session->steps === []) {
            return false;
        }
        if (self::isBrick($session)) {
            return true;
        }

        return in_array($session->sport_type, ['Ride', 'VirtualRide'], true)
            && $session->hasBikeSteps()
            // Der FTP-Test von „Deine drei Motoren“ hängt an keinem Ziel.
            && ($session->workout_variant === 'ftp_test' || (bool) $session->event?->isTriathlon());
    }

    public static function isBrick(TrainingSession $session): bool
    {
        return $session->sport_type === 'Brick'
            && collect($session->steps)->contains(fn ($s) => ($s['part'] ?? null) === 'bike')
            && collect($session->steps)->contains(fn ($s) => ($s['part'] ?? null) === 'run');
    }

    /** @return array<string, mixed> */
    public function forSession(TrainingSession $session, GarminWorkoutBuilder $run): array
    {
        $steps = array_values(array_filter($session->steps ?? [], 'is_array'));
        $order = 0;
        $bike  = fn (array $step, int $n, bool $inRepeat) => $this->step($step, $n, $inRepeat);

        if (! self::isBrick($session)) {
            $out = $run->blocks($steps, $order, $bike);
            $this->limit($order, GarminWorkoutBuilder::MAX_STEPS);

            return $this->workout($session, 'CYCLING', 'Rad', false, [
                ['segmentOrder' => 1, 'sport' => 'CYCLING', 'steps' => $out],
            ]);
        }

        $part = fn (string $p) => array_values(array_filter($steps, fn ($s) => ($s['part'] ?? null) === $p));

        $segments = [
            ['segmentOrder' => 1, 'sport' => 'CYCLING', 'steps' => $run->blocks($part('bike'), $order, $bike)],
            ['segmentOrder' => 2, 'sport' => 'RUNNING', 'steps' => $run->blocks($part('run'), $order)],
        ];
        $this->limit($order, self::MAX_STEPS_MULTI);

        return $this->workout($session, 'MULTI_SPORT', 'Koppel', true, $segments);
    }

    /**
     * Die Koppel als zwei Workouts (erst Rad, dann Lauf), falls Garmin das
     * Multisport-Workout ablehnt. Der Athlet startet sie nacheinander; den
     * Rückweg erkennt Zone3 ohnehin an zwei Aktivitäten.
     *
     * @return list<array<string, mixed>>
     */
    public function splitBrick(TrainingSession $session, GarminWorkoutBuilder $run): array
    {
        $steps = array_values(array_filter($session->steps ?? [], 'is_array'));
        $part  = fn (string $p) => array_values(array_filter($steps, fn ($s) => ($s['part'] ?? null) === $p));
        $title = $session->titleWithDayPart() ?: 'Koppel';

        $order = 0;
        $bike  = $this->workout($session, 'CYCLING', 'Koppel', false, [[
            'segmentOrder' => 1, 'sport' => 'CYCLING',
            'steps' => $run->blocks($part('bike'), $order, fn (array $s, int $n, bool $r) => $this->step($s, $n, $r)),
        ]]);
        $bike['workoutName'] = mb_substr('1 Rad · ' . $title, 0, 50, 'UTF-8');

        return [$bike, $run->build('2 Lauf · ' . $title, $session->description, $part('run'))];
    }

    /** @param list<array<string, mixed>> $segments */
    private function workout(TrainingSession $session, string $sport, string $fallback, bool $transition, array $segments): array
    {
        return [
            'workoutName'                => mb_substr($session->titleWithDayPart() ?: $fallback, 0, 50, 'UTF-8'),
            'description'                => $session->description ? mb_substr($session->description, 0, 1024, 'UTF-8') : null,
            'sport'                      => $sport,
            'workoutProvider'            => GarminWorkoutBuilder::PROVIDER,
            'workoutSourceId'            => GarminWorkoutBuilder::PROVIDER,
            'isSessionTransitionEnabled' => $transition,
            'segments'                   => $segments,
        ];
    }

    /** @param array<string, mixed> $step */
    private function step(array $step, int $order, bool $inRepeat): array
    {
        $type      = $step['type'] ?? 'work';
        $intensity = match ($type) {
            'warmup'           => 'WARMUP',
            'cooldown'         => 'COOLDOWN',
            'rest', 'recovery' => 'RECOVERY',
            default            => $inRepeat ? 'INTERVAL' : 'ACTIVE',
        };

        $sec = (int) round(((float) ($step['duration_min'] ?? 0)) * 60);
        [$targetType, $low, $high] = $this->target($step);

        return [
            'type'              => 'WorkoutStep',
            'stepOrder'         => $order,
            'intensity'         => $intensity,
            'description'       => isset($step['label']) ? mb_substr((string) $step['label'], 0, 512, 'UTF-8') : null,
            'durationType'      => $sec > 0 ? 'TIME' : 'OPEN',
            'durationValue'     => $sec > 0 ? (float) $sec : null,
            'durationValueType' => null,
            'targetType'        => $targetType,
            'targetValue'       => null,
            'targetValueLow'    => $low,
            'targetValueHigh'   => $high,
            'targetValueType'   => null,
        ];
    }

    /**
     * Watt vor Puls vor offen. `watts` ist der angezeigte Text („150–180 W“
     * oder „200 W“); eine einzelne Zahl bekommt ±5 % wie eine einzelne Pace.
     *
     * @param  array<string, mixed>  $step
     * @return array{0: string, 1: ?float, 2: ?float}
     */
    private function target(array $step): array
    {
        if (preg_match_all('/\d+/', (string) ($step['watts'] ?? ''), $m) && $m[0] !== []) {
            $w  = array_map('intval', $m[0]);
            $lo = min($w);
            $hi = max($w);
            if ($lo === $hi) {
                $lo = (int) round($lo * 0.95);
                $hi = (int) round($hi * 1.05);
            }
            if ($lo >= 30 && $hi <= 2000) {
                return ['POWER', (float) $lo, (float) $hi];
            }
        }

        $lo = (int) ($step['hr_low'] ?? 0);
        $hi = (int) ($step['hr_high'] ?? 0);
        if ($lo >= 60 && $hi >= $lo && $hi <= 230) {
            return ['HEART_RATE', (float) $lo, (float) max($hi, $lo + 1)];
        }

        return ['OPEN', null, null];
    }

    private function limit(int $order, int $max): void
    {
        if ($order > $max) {
            throw new InvalidArgumentException("Workout hat {$order} Schritte, Garmin nimmt hoechstens {$max}.");
        }
    }
}
