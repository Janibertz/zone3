<?php

namespace App\Services\Account;

use App\Models\User;
use App\Services\Coros\CorosDisconnector;
use App\Services\Garmin\GarminDisconnector;
use App\Services\Intervals\IntervalsDisconnector;
use App\Services\Polar\PolarDisconnector;
use App\Services\Rouvy\RouvyDisconnector;
use App\Services\StravaService;
use App\Services\Suunto\SuuntoDisconnector;
use App\Services\Whoop\WhoopDisconnector;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Alle Anbindungen eines Kontos bei den Anbietern abmelden — der eine Weg,
 * bevor ein Konto gelöscht wird.
 *
 * Bis zum 04.12.2026 stand die Liste nur in `ProfileController::destroy()`.
 * Löschte ein Admin ein Konto, verschwanden die Tokens mit dem Konto, und
 * Zone3 blieb bei Garmin, COROS, WHOOP und den anderen als verbundene App
 * stehen, ohne dass es jemand noch abmelden konnte. Mehrere Verträge
 * verlangen das Abmelden (WHOOP 4.2.2, COROS binnen 24 Stunden).
 *
 * **Eine neue Anbindung bekommt hier ihre Zeile** (`DISCONNECTORS`), sonst
 * bleibt sie beim Löschen eines Kontos verbunden. `ConnectedServicesTest`
 * hält fest, dass jeder Disconnector der App hier steht.
 *
 * Ein Fehler bei einem Anbieter hält das Löschen nie auf: wer sein Konto
 * löschen will, muss es können (App Store 5.1.1(v)).
 */
class ConnectedServices
{
    /** Relation am Konto → der Dienst, der dort abmeldet. */
    public const DISCONNECTORS = [
        'garminConnection'    => GarminDisconnector::class,
        'corosConnection'     => CorosDisconnector::class,
        'polarConnection'     => PolarDisconnector::class,
        'whoopConnection'     => WhoopDisconnector::class,
        'suuntoConnection'    => SuuntoDisconnector::class,
        'intervalsConnection' => IntervalsDisconnector::class,
        'rouvyConnection'     => RouvyDisconnector::class,
    ];

    public function disconnectAll(User $user): void
    {
        foreach (self::DISCONNECTORS as $relation => $disconnector) {
            if (! $user->{$relation}) {
                continue;
            }

            try {
                app($disconnector)->disconnect($user);
            } catch (Throwable $e) {
                Log::warning('Konto löschen: Abmelden beim Anbieter fehlgeschlagen', [
                    'user_id'  => $user->id,
                    'provider' => $relation,
                    'error'    => $e->getMessage(),
                ]);
            }
        }

        // Strava hat keinen Disconnector: die Aktivitäten bleiben beim
        // Trennen stehen, abgemeldet wird nur der Zugang. Die Zeile selbst
        // geht mit dem Konto.
        if ($account = $user->stravaAccount) {
            app(StravaService::class)->revoke($account);
        }
    }
}
