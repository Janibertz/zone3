<?php

namespace App\Services\Triathlon;

use App\Models\Event;

/**
 * Die Triathlon-Distanzen an einer Stelle (Paket T0, Konzept „Triathlon und
 * Hyrox“, Jans Antworten vom 19.12.2026).
 *
 * Je Distanz: die Teilstrecken, wie lange die Vorbereitung üblicherweise
 * dauert, wie viele Stunden die Woche in der Spitze trägt (von–bis) und wie
 * sich die Ausdauerzeit auf die drei Sportarten verteilt. Die Stunden sind
 * eine Obergrenze — die Verfügbarkeit des Athleten bleibt bindend, und der
 * Plan steigert von dem aus, was er heute trainiert
 * ({@see \App\Services\Multisport\WeeklyHours}).
 *
 * Der Volkstriathlon hat keine Norm; seine Teilstrecken trägt der Athlet
 * ein (`events.swim_m`, `bike_km`, `run_km`), ohne Eintrag gilt der
 * Vorschlag 500 m / 20 km / 5 km. Dasselbe gilt für `tri_custom`.
 */
final class TriathlonDistance
{
    public const DISTANCES = [
        'tri_volks' => [
            'label'      => 'Volkstriathlon',
            'swim_m'     => 500,
            'bike_km'    => 20.0,
            'run_km'     => 5.0,
            'free_legs'  => true,
            'prep_weeks' => 8,
            'peak_hours' => [3.0, 5.0],
            'shares'     => ['swim' => 0.20, 'bike' => 0.40, 'run' => 0.40],
        ],
        'tri_sprint' => [
            'label'      => 'Sprinttriathlon',
            'swim_m'     => 750,
            'bike_km'    => 20.0,
            'run_km'     => 5.0,
            'free_legs'  => false,
            'prep_weeks' => 10,
            'peak_hours' => [4.0, 7.0],
            'shares'     => ['swim' => 0.20, 'bike' => 0.45, 'run' => 0.35],
        ],
        'tri_olympic' => [
            'label'      => 'Olympische Distanz',
            'swim_m'     => 1500,
            'bike_km'    => 40.0,
            'run_km'     => 10.0,
            'free_legs'  => false,
            'prep_weeks' => 14,
            'peak_hours' => [6.0, 10.0],
            'shares'     => ['swim' => 0.20, 'bike' => 0.45, 'run' => 0.35],
        ],
        'tri_middle' => [
            'label'      => 'Mitteldistanz',
            'swim_m'     => 1900,
            'bike_km'    => 90.0,
            'run_km'     => 21.1,
            'free_legs'  => false,
            'prep_weeks' => 18,
            'peak_hours' => [8.0, 13.0],
            'shares'     => ['swim' => 0.15, 'bike' => 0.50, 'run' => 0.35],
        ],
        'tri_long' => [
            'label'      => 'Langdistanz',
            'swim_m'     => 3800,
            'bike_km'    => 180.0,
            'run_km'     => 42.2,
            'free_legs'  => false,
            'prep_weeks' => 26,
            'peak_hours' => [10.0, 18.0],
            'shares'     => ['swim' => 0.15, 'bike' => 0.55, 'run' => 0.30],
        ],
        'tri_custom' => [
            'label'      => 'Eigene Distanz',
            'swim_m'     => 500,
            'bike_km'    => 20.0,
            'run_km'     => 5.0,
            'free_legs'  => true,
            'prep_weeks' => 10,
            'peak_hours' => [4.0, 7.0],
            'shares'     => ['swim' => 0.20, 'bike' => 0.45, 'run' => 0.35],
        ],
    ];

    public static function isKey(?string $key): bool
    {
        return $key !== null && isset(self::DISTANCES[$key]);
    }

    /** @return array<string, mixed>|null */
    public static function get(?string $key): ?array
    {
        return self::isKey($key) ? self::DISTANCES[$key] : null;
    }

    public static function label(?string $key): ?string
    {
        return self::get($key)['label'] ?? null;
    }

    /**
     * Die Teilstrecken eines Triathlon-Ziels: bei einer freien Distanz die
     * eingetragenen, sonst die der Norm.
     *
     * @return array{swim_m: int, bike_km: float, run_km: float}|null
     */
    public static function legs(Event $event): ?array
    {
        $distance = self::get($event->race_distance);
        if (! $distance) {
            return null;
        }

        if ($distance['free_legs']) {
            return [
                'swim_m'  => (int) ($event->swim_m ?: $distance['swim_m']),
                'bike_km' => (float) ($event->bike_km ?: $distance['bike_km']),
                'run_km'  => (float) ($event->run_km ?: $distance['run_km']),
            ];
        }

        return [
            'swim_m'  => $distance['swim_m'],
            'bike_km' => $distance['bike_km'],
            'run_km'  => $distance['run_km'],
        ];
    }

    /** „750 m · 20 km · 5 km“ */
    public static function legsLabel(array $legs): string
    {
        $num = fn (float $v) => rtrim(rtrim(number_format($v, 1, ',', '.'), '0'), ',');

        return number_format($legs['swim_m'], 0, ',', '.') . ' m · '
            . $num($legs['bike_km']) . ' km · '
            . $num($legs['run_km']) . ' km';
    }
}
