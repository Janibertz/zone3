<?php

namespace App\Services\Multisport;

use App\Services\PeriodizationService;
use App\Services\Triathlon\TriathlonDistance;
use App\Services\WeeklyVolumeService;

/**
 * Das Wochenbudget eines Mehrsport-Plans in Stunden (Paket T0).
 *
 * Ein Laufplan rechnet in Laufkilometern; beim Triathlon gehen die
 * Kilometer dreier Sportarten nicht zusammen, die Zeit schon. Darum:
 * Stunden je Woche, und die Verteilung auf Schwimmen, Rad und Laufen nach
 * dem Anteil der Distanz ({@see TriathlonDistance::DISTANCES}).
 *
 * Die Regeln entsprechen denen des Laufumfangs, damit beide Pläne sich
 * gleich anfühlen:
 * - Start bei dem, was heute trainiert wird (mindestens 60 % der unteren
 *   Spitzenstunden der Distanz, wie `LEVEL_START_SHARE` beim Laufen),
 * - höchstens +8 % je Belastungswoche (`MAX_PROGRESSION_PCT`),
 * - gedeckelt von der Verfügbarkeit des Athleten und der oberen
 *   Spitzenstunden der Distanz,
 * - Phase: Grundlage 80 %, Aufbau 90 %, Spitze 100 % der Obergrenze,
 *   Taper 70 %, Rennwoche 45 %; eine Entlastungswoche halbiert wie beim
 *   Laufen (`PeriodizationService::RECOVERY_FACTOR`).
 *
 * Reine Rechnung ohne Datenbank; das Gerüst (Paket T1) ruft sie auf.
 */
final class WeeklyHours
{
    public const PHASE_SHARE = [
        'base'      => 0.80,
        'build'     => 0.90,
        'peak'      => 1.00,
        'taper'     => 0.70,
        'race_week' => 0.45,
    ];

    public const START_SHARE = 0.6;

    /**
     * @param  string      $distance        Schlüssel aus TriathlonDistance.
     * @param  string      $phase           base|build|peak|taper|race_week
     * @param  float       $currentHours    Ausdauerstunden je Woche zuletzt (alle Sportarten).
     * @param  float|null  $availableHours  Was das Wochenraster hergibt, null = unbekannt.
     * @param  int         $loadWeeks       Belastungswochen seit dem Planstart (0 = erste Woche).
     */
    public static function target(
        string $distance,
        string $phase,
        float $currentHours,
        ?float $availableHours,
        int $loadWeeks,
        bool $recovery = false,
    ): ?float {
        $d = TriathlonDistance::get($distance);
        if (! $d) {
            return null;
        }

        [$min, $max] = $d['peak_hours'];

        $ceiling = $availableHours !== null ? min($availableHours, $max) : $max;
        $ceiling *= self::PHASE_SHARE[$phase] ?? 1.0;

        $start = max($currentHours, $min * self::START_SHARE);
        $grown = $start * (1 + WeeklyVolumeService::MAX_PROGRESSION_PCT / 100) ** max(0, $loadWeeks);

        // Taper und Rennwoche senken immer, auch unter den heutigen Stand.
        $hours = in_array($phase, ['taper', 'race_week'], true)
            ? $ceiling
            : min($grown, $ceiling);

        if ($recovery) {
            $hours *= PeriodizationService::RECOVERY_FACTOR;
        }

        return round($hours * 4) / 4;
    }

    /**
     * Die Stunden einer Woche auf die drei Sportarten verteilt, in Minuten.
     *
     * @return array{swim: int, bike: int, run: int}|null
     */
    public static function split(string $distance, float $hours): ?array
    {
        $d = TriathlonDistance::get($distance);
        if (! $d) {
            return null;
        }

        $minutes = $hours * 60;

        return [
            'swim' => (int) round($minutes * $d['shares']['swim']),
            'bike' => (int) round($minutes * $d['shares']['bike']),
            'run'  => (int) round($minutes * $d['shares']['run']),
        ];
    }
}
