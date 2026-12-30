<?php

namespace App\Services\Release;

use App\Models\AppSetting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Das große Update (Jan, 29.12.2026: „Lass uns das neue Design am 31.12.2026
 * um 00:00 droppen“, am 30.12.2026 festgelegt auf den 31.12.2026 um
 * 23:59:59; 24.12.2026: mutiges Design und Punkte gehen zusammen für alle
 * live).
 *
 * Die eine Stelle für den Zeitpunkt. Gespeichert in `app_settings` unter
 * `big_update_live_at` (ISO, App-Zeitzone Berlin; leer = nie), höchstens
 * 30 s im Cache wie bei {@see \App\Services\Maintenance\Maintenance}.
 * Gesetzt wird er im Admin unter Einstellungen.
 *
 * Vor dem Zeitpunkt gilt die Vorschau je Konto ({@see User::seesPreview()}),
 * ab dem Zeitpunkt sehen es alle. Die alten Zweige bleiben im Code stehen,
 * bis Jan sie nach dem Update wegnimmt.
 *
 * **Nicht alles hinter der Vorschau gehört zum großen Update:**
 * Wochenvorschau, offene Coach-Vorschläge und Fahrpunkte fragen weiter
 * `seesPreview()` und bleiben nach dem Zeitpunkt nur für Konten mit Vorschau.
 */
class BigUpdate
{
    public const KEY = 'big_update_live_at';

    public const CACHE_KEY = 'big-update:live-at';

    /** Wann es für alle live geht, null = nie. */
    public function liveAt(): ?Carbon
    {
        $raw = Cache::remember(self::CACHE_KEY, 30, fn () => (string) AppSetting::get(self::KEY, ''));
        if (trim($raw) === '') {
            return null;
        }

        try {
            return Carbon::parse($raw)->setTimezone(config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }

    /** Zeitpunkt gesetzt und erreicht. */
    public function live(): bool
    {
        $at = $this->liveAt();

        return $at !== null && now()->gte($at);
    }

    /**
     * Das mutige Design: für alle ab dem Zeitpunkt, vorher für Konten mit
     * Vorschau. Im Frontend `auth.bold` / `useBold()`.
     */
    public function bold(?User $user): bool
    {
        return $this->live() || (bool) $user?->seesPreview();
    }

    /**
     * Punkte, Shop, Avatar, Raum und Platz: dieselbe Regel, derselbe
     * Zeitpunkt. Eigene Methode, damit sich der Punkte-Umbau hier einhängt
     * und nicht an `bold()`. Gefragt wird sie nur über
     * {@see \App\Services\Points\Points::enabledFor()}; Fahrpunkte bleiben
     * hinter der Vorschau (`Points::ridePointsFor()`).
     */
    public function points(?User $user): bool
    {
        return $this->live() || (bool) $user?->seesPreview();
    }

    /** Setzt den Zeitpunkt (Text in Berliner Zeit oder Carbon), null/leer = nie. */
    public function set(Carbon|string|null $at): void
    {
        if (is_string($at)) {
            $at = trim($at) === '' ? null : Carbon::parse($at, config('app.timezone'));
        }

        AppSetting::set(self::KEY, $at?->copy()->setTimezone(config('app.timezone'))->toIso8601String());
        $this->forget();
    }

    public function forget(): void
    {
        Cache::forget(self::CACHE_KEY);
    }
}
