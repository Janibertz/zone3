<?php

use App\Models\AppSetting;
use App\Services\Release\BigUpdate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/**
 * Jan, 30.12.2026: „Also es soll am 31.12. um 23:59:59 live gehen.“ Das große
 * Update (mutiges Design, Punkte, Shop, mutige Startseite) bekommt seinen
 * Zeitpunkt, in Berliner Zeit.
 *
 * Nur in der Produktion: Tests und die Datenbank der Browser-Tests laufen
 * dieselben Migrationen. Stünde der Zeitpunkt auch dort, wäre ab dem
 * 01.01.2027 in jeder Testdatenbank alles live, und Tests fielen um, ohne
 * dass jemand Code angefasst hat.
 *
 * Hat Jan im Admin schon einen Zeitpunkt eingetragen, bleibt der stehen.
 */
return new class extends Migration
{
    private const LIVE_AT = '2026-12-31 23:59:59';

    public function up(): void
    {
        if (! app()->environment('production')) {
            return;
        }

        // Direkt aus der Tabelle, nicht über den Cache von BigUpdate.
        $standing = trim((string) AppSetting::get(BigUpdate::KEY, ''));
        if ($standing !== '') {
            Log::warning('Großes Update: Zeitpunkt stand schon, nicht überschrieben', ['live_at' => $standing]);

            return;
        }

        app(BigUpdate::class)->set(self::LIVE_AT);
        Log::info('Großes Update: Zeitpunkt gesetzt', ['live_at' => self::LIVE_AT]);
    }

    /** Der Weg zurück ist das leere Feld im Admin, kein Rollback. */
    public function down(): void {}
};
