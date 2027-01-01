<?php

namespace App\Services\Account;

use App\Http\Controllers\AppleWatchController;
use App\Models\User;

/**
 * Was eine Seite über die Verbindungen eines Athleten wissen muss: Stand,
 * Freigaben, Rückmeldung nach dem Verbinden (`*_status` aus der Sitzung),
 * woher Aktivitäten kommen, Telegram und Kalender-Abo.
 *
 * Eine Stelle für zwei Seiten (Navigation, Teil 2, 01.01.2027): das Profil
 * (Abschnitt Verbindungen, alter Stand) und die Geräteseiten unter
 * „Ich → Geräte & Apps“ (mit Vorschau). Nur lesen; verbinden und trennen
 * laufen weiter über die Controller der Anbieter.
 */
class ConnectionProps
{
    /**
     * Rückmeldung der Anbieter nach dem Verbinden oder Trennen, je Schlüssel
     * in der Sitzung der Anbieter, zu dem sie gehört. Strava meldet sich über
     * `success`/`error` und ist darum nicht dabei.
     */
    public const STATUS_KEYS = [
        'garmin_status'    => 'garmin',
        'coros_status'     => 'coros',
        'polar_status'     => 'polar',
        'whoop_status'     => 'whoop',
        'suunto_status'    => 'suunto',
        'intervals_status' => 'intervals',
        'rouvy_status'     => 'rouvy',
    ];

    /** Die Anbieter, die eine Rückmeldung in der Sitzung haben (erster gewinnt). */
    public static function flashedProvider(): ?string
    {
        foreach (self::STATUS_KEYS as $key => $provider) {
            if (session()->has($key)) {
                return $provider;
            }
        }

        return null;
    }

    public static function for(User $user): array
    {
        return [
            'stravaConnected'  => (bool) $user->stravaAccount,
            // Offizielle Garmin-Verbindung. `available` ist false, solange
            // GARMIN_CLIENT_ID/SECRET fehlen.
            'garminOfficial'   => [
                'available'  => app(\App\Services\Garmin\GarminClient::class)->configured(),
                'connection' => $user->garminConnection?->summary(),
                'status'     => session('garmin_status'),
                'workoutSync'=> (bool) ($user->garmin_workout_sync ?? true),
            ],
            // COROS ueber MCP. Ausgeblendet, solange COROS_ENABLED nicht gesetzt ist.
            'coros'            => [
                'available'  => app(\App\Services\Coros\CorosClient::class)->enabled(),
                'connection' => $user->corosConnection?->summary(),
                'status'     => session('coros_status'),
            ],
            // Polar AccessLink: Trainings, Schlaf, Nightly Recharge, VO2max.
            'polar'            => [
                'available'  => app(\App\Services\Polar\PolarClient::class)->configured(),
                'connection' => $user->polarConnection?->summary(),
                'status'     => session('polar_status'),
            ],
            // WHOOP: Trainings, Schlaf, Recovery (HRV, Ruhepuls, SpO2).
            'whoop'            => [
                'available'  => app(\App\Services\Whoop\WhoopClient::class)->configured(),
                'connection' => $user->whoopConnection?->summary(),
                'status'     => session('whoop_status'),
            ],
            // Suunto: Trainings, Schlaf, HRV, Ressourcen; Läufe als Guides auf die Uhr.
            'suunto'           => [
                'available'  => app(\App\Services\Suunto\SuuntoClient::class)->availableFor($user),
                'connection' => $user->suuntoConnection?->summary(),
                'status'     => session('suunto_status'),
            ],
            // intervals.icu: nur die Brücke zu Zwift.
            'intervals'        => [
                'available'  => app(\App\Services\Intervals\IntervalsClient::class)->configured(),
                'connection' => $user->intervalsConnection?->summary(),
                'status'     => session('intervals_status'),
            ],
            // ROUVY: Radeinheiten in die Bibliothek, Fahrten zurück.
            'rouvy'            => [
                'available'  => app(\App\Services\Rouvy\RouvyClient::class)->configured(),
                'connection' => $user->rouvyConnection?->summary(),
                'status'     => session('rouvy_status'),
            ],
            // Apple Health aus der iOS-App: Einwilligung und wer Vorrang hat.
            'appleHealth'      => [
                'consent_at'    => $user->apple_health_consent_at?->toIso8601String(),
                'watch_metrics' => $user->receivesWatchHealthMetrics(),
                'synced_at'     => $user->apple_health_synced_at?->toIso8601String(),
            ],
            // Health Connect aus der Android-App: dieselbe Form.
            'healthConnect'    => [
                'consent_at'    => $user->health_connect_consent_at?->toIso8601String(),
                'watch_metrics' => $user->receivesWatchHealthMetrics(),
                'synced_at'     => $user->health_connect_synced_at?->toIso8601String(),
            ],
            // Apple Watch per WorkoutKit aus der iOS-App (null mit Garmin).
            'appleWatch'       => AppleWatchController::state($user),
            // Woher Aktivitäten kommen. Wählbar nur, wenn beide liefern können.
            'activitySource'   => [
                'current' => $user->activitySource(),
                'usable'  => $user->usableActivitySources(),
            ],
            'stravaAccount'    => $user->stravaAccount ? [
                'username'       => $user->stravaAccount->username,
                'last_synced_at' => $user->stravaAccount->last_synced_at,
            ] : null,
            'telegram' => [
                'available' => app(\App\Services\TelegramClient::class)->configured(),
                'linked'    => $user->hasTelegram(),
                'linked_at' => $user->telegram_linked_at?->toIso8601String(),
            ],
            // Kalender-Abo: webcal:// öffnet auf dem iPhone direkt den Abo-Dialog.
            'calendarFeed' => $user->calendar_token ? [
                'url'    => $url = route('calendar-feed.show', $user->calendar_token),
                'webcal' => preg_replace('#^https?://#', 'webcal://', $url),
            ] : null,
        ];
    }
}
