<?php

use App\Models\RunnerProfile;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

/**
 * Tempi nachziehen, wo die eigenen Läufe jetzt die Uhr schlagen (04.12.2026).
 *
 * Ohne gemessene Schwelle galt die VO2max der Uhr allein; bei zwei Konten
 * mit Apple Health stand die Schwelle damit zwei Minuten pro Kilometer vor
 * dem, was ihre Läufe zeigen („Die Läufe müssen langsamer oder?"). Seit
 * heute gilt dort die gerechnete Schwelle ({@see \App\Services\VdotService}).
 * Zonen und neue Einheiten folgen von selbst — die schon geplanten Läufe
 * tragen ihre Tempi aber in den Abschnitten.
 *
 * Nach Regel, nicht nach Konto: jedes Profil, bei dem die neue Quelle `runs`
 * gilt, bekommt die geplanten Läufe ab heute neu aus dem Katalog (ohne KI).
 * Gepinnte Läufe mit Katalog-Baustein gehen mit, solange der Ablauf seine
 * Form behält; eine eigene Struktur bleibt.
 */
return new class extends Migration
{
    public function up(): void
    {
        $users = [];

        RunnerProfile::query()
            ->where(fn ($q) => $q->whereNull('threshold_speed')->orWhere('threshold_speed', '<=', 0))
            ->whereNotNull('user_id')
            ->orderBy('id')
            ->get()
            ->each(function (RunnerProfile $profile) use (&$users) {
                if (($profile->vdotInfo()['source'] ?? null) !== 'runs') {
                    return;
                }

                Artisan::call('sessions:rebuild-steps', ['--user' => $profile->user_id, '--pinned' => true]);
                $users[] = $profile->user_id;
            });

        if ($users !== []) {
            Log::warning('Tempi neu gebaut: eigene Läufe schlagen die Uhr', ['users' => $users]);
        }
    }

    public function down(): void
    {
        // Die alten Tempi stammten aus einem Wert, der nicht mehr gilt.
    }
};
