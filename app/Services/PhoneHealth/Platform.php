<?php

namespace App\Services\PhoneHealth;

use App\Models\Activity;
use App\Models\User;
use App\Services\Health\HealthSources;

/**
 * Die Gesundheitsdaten des Telefons: Apple Health auf dem iPhone (08.11.2026)
 * und Health Connect auf Android (08.12.2026). Beide liest die App mit
 * demselben Plugin (@capgo/capacitor-health) und schickt Tageswerte und
 * Trainings in derselben Form; der Server kann keins von beiden abfragen.
 *
 * Getrennt bleiben sie trotzdem (Jan, 08.12.2026): eigene Einwilligung, eigene
 * Tageszeile in `garmin_daily_metrics`, eigene Aktivitätsquelle. Apple misst
 * die HRV als SDNN, Health Connect als RMSSD — in einer Grundlinie hätten die
 * beiden nichts zu suchen.
 *
 * Diese Klasse ist die eine Stelle, die die Spalten und Namen je Plattform
 * kennt. Controller und Importer bekommen sie hineingereicht.
 */
final class Platform
{
    public const APPLE = 'apple';

    public const HEALTH_CONNECT = 'health_connect';

    private function __construct(
        /** Schlüssel in Routen und Logs. */
        public readonly string $key,
        /** Wie es in der Oberfläche heißt. */
        public readonly string $label,
        /** Quelle der Erholungswerte (`HealthSources`, `garmin_daily_metrics.source`). */
        public readonly string $healthSource,
        /** Aktivitätsquelle (`Activity::SOURCE_*`). */
        public readonly string $activitySource,
        /** Einwilligung, ohne die der Server nichts annimmt. */
        public readonly string $consentColumn,
        /** Letzter Abgleich der Erholungswerte. */
        public readonly string $syncedColumn,
        /** Letzter Abgleich der Trainings. */
        public readonly string $activitiesSyncedColumn,
    ) {}

    public static function apple(): self
    {
        return new self(
            self::APPLE, 'Apple Health', HealthSources::APPLE, Activity::SOURCE_APPLE,
            'apple_health_consent_at', 'apple_health_synced_at', 'apple_activities_synced_at',
        );
    }

    public static function healthConnect(): self
    {
        return new self(
            self::HEALTH_CONNECT, 'Health Connect', HealthSources::HEALTH_CONNECT, Activity::SOURCE_HEALTH_CONNECT,
            'health_connect_consent_at', 'health_connect_synced_at', 'health_connect_activities_synced_at',
        );
    }

    public static function from(string $key): self
    {
        return match ($key) {
            self::APPLE          => self::apple(),
            self::HEALTH_CONNECT => self::healthConnect(),
        };
    }

    /** @return list<self> */
    public static function all(): array
    {
        return [self::apple(), self::healthConnect()];
    }

    public function consented(User $user): bool
    {
        return $user->{$this->consentColumn} !== null;
    }
}
