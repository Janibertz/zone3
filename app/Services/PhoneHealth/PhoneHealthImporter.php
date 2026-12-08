<?php

namespace App\Services\PhoneHealth;

use App\Models\GarminDailyMetric;
use App\Services\Health\HealthSources;
use App\Models\User;

/**
 * Erholungswerte aus Apple Health (source = apple) und Health Connect
 * (source = health_connect) in `garmin_daily_metrics`.
 *
 * Der Server kann beides nicht abfragen. Die App liest beim Öffnen und beim
 * Zurückkehren und schickt Tageswerte (`POST /health/apple|connect/metrics`).
 * Gelesen werden genau die Arten, die Jan freigegeben hat: Schlafdauer, HRV,
 * Ruhepuls, VO2max, Blutsauerstoff, Atemfrequenz. Nie Zyklusdaten, keine
 * Schritte, kein Gewicht.
 *
 * Jede Uhr mit eigener Anbindung hat Vorrang (`HealthSources`). Kommen dort
 * Erholungswerte an, nimmt der Server nichts vom Telefon an und räumt dessen
 * Zeilen weg — zwei Quellen messen eine Nacht nie gleich, und Apple misst die
 * HRV als SDNN statt RMSSD.
 */
class PhoneHealthImporter
{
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
     * @param  list<array<string, mixed>>  $days  wie `PhoneHealthController::metrics()` sie prüft
     * @return array<string, int>|null geschriebene Tage je Spalte; null = nicht angenommen
     */
    public function store(Platform $platform, User $user, array $days): ?array
    {
        if (! $platform->consented($user)) {
            return null;
        }

        // Eine Quelle mit höherem Rang führt: nichts annehmen, und was von
        // diesem Telefon da ist, geht (nie zwei Quellen in einer Grundlinie).
        if (! HealthSources::reads($user, $platform->healthSource)) {
            $this->forget($platform, $user);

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

            // Die eigene Zeile der Plattform. Steht für den Tag noch die Zeile
            // einer Uhr, gilt beim Lesen die (GarminDailyMetric::leading()).
            GarminDailyMetric::rowFor($user->id, $day['date'], $platform->healthSource)->fill($values)->save();

            foreach (array_keys($values) as $column) {
                $written[$column] = ($written[$column] ?? 0) + 1;
            }
        }

        $user->forceFill([$platform->syncedColumn => now()])->save();

        return $written;
    }

    /** Beim Widerruf oder wenn eine Uhr übernimmt: nur was von dieser Plattform kam. */
    public function forget(Platform $platform, User $user): void
    {
        GarminDailyMetric::where('user_id', $user->id)->where('source', $platform->healthSource)->delete();
    }
}
