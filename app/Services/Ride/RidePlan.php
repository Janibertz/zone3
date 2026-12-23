<?php

namespace App\Services\Ride;

use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Bike\BikeWorkoutResolver;
use App\Services\Run\WorkoutExecution;

/**
 * Zone3 Ride: was die Fahrseite von einer Radeinheit braucht.
 *
 * Aus den Schritten der Einheit (in % FTP, dieselben wie für die `.zwo`)
 * wird die Zeitachse, die der Trainer im ERG-Modus abfährt: je Abschnitt
 * Sekunden und Zielleistung als Anteil der FTP. Ein- und Ausfahren sind
 * Rampen (von → bis), alles andere liegt in der Mitte seines Bereichs —
 * dieselbe Regel wie {@see \App\Services\Bike\ZwoWriter}, damit eine Einheit
 * in Zone3 Ride und in Zwift dasselbe verlangt.
 *
 * Aufgefaltet wird mit {@see WorkoutExecution::unfold()}, der einen Stelle
 * dafür.
 */
class RidePlan
{
    /** Kürzer als das wird eine Fahrt nicht gespeichert. */
    public const MIN_SECONDS = 60;

    /**
     * Warum die Einheit nicht gefahren werden kann, oder null.
     */
    public static function refusal(User $user, TrainingSession $session): ?string
    {
        return match (true) {
            ! $user->hasRide()                    => 'Zone3 Ride ist für dein Konto nicht freigeschaltet.',
            $session->user_id !== $user->id       => 'Diese Einheit gehört nicht zu deinem Konto.',
            ! $session->hasBikeSteps()            => 'Diese Einheit hat keinen Ablauf in Watt.',
            ! $session->isOpen()                  => 'Diese Einheit ist schon erledigt.',
            ! self::ftp($user)                    => 'Trag zuerst deine FTP ein, damit Zone3 die Watt ausrechnen kann.',
            default                               => null,
        };
    }

    public static function ftp(User $user): ?int
    {
        $ftp = (int) ($user->runnerProfile?->ftp ?? 0);

        return $ftp > 0 ? $ftp : null;
    }

    /**
     * Die Zeitachse der Einheit.
     *
     * @return list<array{i:int, kind:string, label:string, seconds:int, from:float, to:float, low:float, high:float, zone:int, cadence:?int, block:?int, blocks:?int}>
     */
    public static function segments(TrainingSession $session): array
    {
        $out   = [];
        $steps = WorkoutExecution::unfold(array_values($session->steps ?? []));
        $work  = count(array_filter($steps, fn ($s) => ($s['type'] ?? 'work') === 'work'));
        $n     = 0;

        foreach ($steps as $i => $step) {
            $kind = $step['type'] ?? 'work';
            $low  = (float) ($step['power_low'] ?? 0.6);
            $high = (float) ($step['power_high'] ?? $low);
            $ramp = in_array($kind, ['warmup', 'cooldown'], true);
            $mid  = ($low + $high) / 2;

            if ($kind === 'work') {
                $n++;
            }

            $out[] = [
                'i'       => $i,
                'kind'    => $kind,
                'label'   => (string) ($step['label'] ?? ''),
                'seconds' => max(1, (int) round(((float) ($step['duration_min'] ?? 1)) * 60)),
                // Was der Trainer hält: Rampe von → bis, sonst die Mitte.
                'from'    => round($ramp ? $low : $mid, 4),
                'to'      => round($ramp ? $high : $mid, 4),
                // Der Bereich, in dem die Leistung als getroffen gilt.
                'low'     => round(min($low, $high), 4),
                'high'    => round(max($low, $high), 4),
                'zone'    => (int) ($step['zone'] ?? 0) ?: BikeWorkoutResolver::zoneFor($mid * 100),
                'cadence' => ! empty($step['cadence']) ? (int) $step['cadence'] : null,
                'block'   => $kind === 'work' ? $n : null,
                'blocks'  => $kind === 'work' ? $work : null,
            ];
        }

        return $out;
    }
}
