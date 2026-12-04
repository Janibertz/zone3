<?php

namespace App\Services\Apple;

use App\Models\GarminDailyMetric;
use App\Services\Health\HealthSources;
use App\Models\User;

/**
 * Erholungswerte aus Apple Health in `garmin_daily_metrics` (source = apple).
 *
 * HealthKit gibt es nur auf dem iPhone; der Server kann nichts abfragen.
 * Die iOS-App liest beim Öffnen und beim Zurückkehren in die App und
 * schickt Tageswerte (`POST /health/apple/metrics`). Gelesen werden genau
 * die Arten, die Jan freigegeben hat: Schlafdauer, HRV, Ruhepuls, VO2max,
 * Blutsauerstoff, Atemfrequenz. Nie Zyklusdaten.
 *
 * Garmin und COROS haben Vorrang. Kommen dort Erholungswerte an, nimmt der
 * Server nichts von Apple an und räumt alte Apple-Zeilen weg — sonst stünde
 * eine Apple-HRV (SDNN) in derselben Grundlinie wie eine Garmin-HRV (RMSSD).
 */
class AppleHealthImporter
{
    public const SOURCE = 'apple';

    /** Spalte je Feld der App. */
    private const COLUMNS = [
        'sleep_min'   => 'sleep_hours',
        'hrv_ms'      => 'hrv',
        'resting_hr'  => 'resting_hr',
        'vo2max'      => 'vo2max',
        'spo2'        => 'spo2',
        'respiration' => 'respiration_rate',
    ];

    /**
     * @param  list<array<string, mixed>>  $days  wie `AppleHealthController::metrics()` sie prüft
     * @return array<string, int>|null geschriebene Tage je Spalte; null = nicht angenommen
     */
    public function store(User $user, array $days): ?array
    {
        if (! $user->apple_health_consent_at) {
            return null;
        }

        // Eine Uhr mit eigener Anbindung führt: nichts annehmen, und was von
        // Apple da ist, geht (SDNN gegen RMSSD, nie in einer Grundlinie).
        if (! HealthSources::reads($user, self::SOURCE)) {
            $this->forget($user);

            return null;
        }

        $written = [];
        foreach ($days as $day) {
            $values = [];
            foreach (self::COLUMNS as $field => $column) {
                if (! isset($day[$field])) {
                    continue;
                }
                $values[$column] = match ($field) {
                    'sleep_min'  => round($day[$field] / 60, 2),
                    'resting_hr' => (int) round($day[$field]),
                    default      => round((float) $day[$field], 1),
                };
            }

            if ($values === []) {
                continue;
            }

            // Apples eigene Zeile. Steht für den Tag noch die Zeile einer
            // Uhr, gilt beim Lesen die (GarminDailyMetric::leading()).
            GarminDailyMetric::rowFor($user->id, $day['date'], self::SOURCE)->fill($values)->save();

            foreach (array_keys($values) as $column) {
                $written[$column] = ($written[$column] ?? 0) + 1;
            }
        }

        $user->forceFill(['apple_health_synced_at' => now()])->save();

        return $written;
    }

    /** Beim Widerruf oder wenn eine Uhr übernimmt: nur was von Apple kam. */
    public function forget(User $user): void
    {
        GarminDailyMetric::where('user_id', $user->id)->where('source', self::SOURCE)->delete();
    }
}
