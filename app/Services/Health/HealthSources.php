<?php

namespace App\Services\Health;

use App\Models\GarminConnection;
use App\Models\User;

/**
 * Woher die Erholungswerte eines Athleten kommen — die eine Stelle für die
 * Rangfolge (Jan, 02.12.2026): Garmin → COROS → Suunto → WHOOP → Polar,
 * Apple Health und Health Connect (08.12.2026) weichen allen.
 *
 * Bis 04.12.2026 stand die Rangfolge in jedem Importer als Kette von
 * „nicht, wenn …“, dazu in `User` und in der Dashboard-Route (Befund B12
 * der Plattform-Analyse). Eine neue Uhr hieß: fünf Ketten verlängern, und
 * eine vergessene Stelle fiel erst auf, wenn zwei Uhren denselben Tag
 * schrieben.
 *
 * Es schreibt immer nur die führende Quelle. Jede Quelle hat ihre eigene
 * Tageszeile in `garmin_daily_metrics` (`source`), gelesen wird über
 * `GarminDailyMetric::leading()`: je Tag die Zeile der ranghöchsten Quelle.
 *
 * Eine neue Anbindung mit Erholungswerten bekommt hier einen Eintrag in
 * ORDER, LABELS und delivers() — sonst nirgends.
 */
final class HealthSources
{
    public const GARMIN = 'garmin';
    public const COROS  = 'coros';
    public const SUUNTO = 'suunto';
    public const WHOOP  = 'whoop';
    public const POLAR  = 'polar';
    public const APPLE  = 'apple';
    public const HEALTH_CONNECT = 'health_connect';

    /** Die Rangfolge, die führende Quelle zuerst. */
    public const ORDER = [self::GARMIN, self::COROS, self::SUUNTO, self::WHOOP, self::POLAR, self::APPLE, self::HEALTH_CONNECT];

    /** Die Gesundheitsdaten des Telefons: keine Uhr mit eigener Anbindung. */
    public const PHONE = [self::APPLE, self::HEALTH_CONNECT];

    public const LABELS = [
        self::GARMIN => 'Garmin',
        self::COROS  => 'COROS',
        self::SUUNTO => 'Suunto',
        self::WHOOP  => 'WHOOP',
        self::POLAR  => 'Polar',
        self::APPLE  => 'Apple Health',
        self::HEALTH_CONNECT => 'Health Connect',
    ];

    /** Die Quelle, deren Werte für diesen Athleten gelten; null = keine. */
    public static function leading(User $user): ?string
    {
        foreach (self::ORDER as $source) {
            if (self::delivers($user, $source)) {
                return $source;
            }
        }

        return null;
    }

    /** Darf diese Quelle für den Athleten schreiben? Nur die führende. */
    public static function reads(User $user, string $source): bool
    {
        return self::leading($user) === $source;
    }

    /** Eine Uhr mit eigener Anbindung, also alles außer Apple Health und Health Connect. */
    public static function watch(User $user): ?string
    {
        $source = self::leading($user);

        return in_array($source, self::PHONE, true) ? null : $source;
    }

    public static function label(?string $source): ?string
    {
        return $source === null ? null : (self::LABELS[$source] ?? $source);
    }

    /** Ist die Quelle verbunden und zum Lesen von Erholungswerten freigegeben? */
    public static function delivers(User $user, string $source): bool
    {
        return match ($source) {
            self::GARMIN => (bool) $user->garminConnection?->allows(GarminConnection::HEALTH),
            self::COROS  => (bool) $user->corosConnection?->readsData(),
            self::SUUNTO => (bool) $user->suuntoConnection?->readsData(),
            self::WHOOP  => (bool) $user->whoopConnection?->readsData(),
            self::POLAR  => (bool) $user->polarConnection?->readsData(),
            self::APPLE  => $user->apple_health_consent_at !== null,
            self::HEALTH_CONNECT => $user->health_connect_consent_at !== null,
            default      => false,
        };
    }

    /**
     * Der Rang einer Quelle als SQL-Ausdruck (0 = führend), für
     * `GarminDailyMetric::leading()`. Die Werte stammen aus ORDER, nie aus
     * einer Eingabe.
     */
    public static function rankSql(string $column): string
    {
        $cases = '';
        foreach (self::ORDER as $rank => $source) {
            $cases .= " WHEN '{$source}' THEN {$rank}";
        }

        return "CASE {$column}{$cases} ELSE " . count(self::ORDER) . ' END';
    }
}
