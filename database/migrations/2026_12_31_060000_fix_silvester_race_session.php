<?php

use App\Models\TrainingSession;
use Illuminate\Database\Migrations\Migration;

/**
 * Einmalige Korrektur am 31.12.2026 (Jan: „4. ja“): das Rennen von heute
 * stand mit 60 min im Plan, weil das Modell ohne Zielzeit das Tagesfenster
 * als Dauer nahm. Jan läuft als Pacer in 5:30/km, also 5 km in rund 28 min.
 * Greift nur, wenn die Einheit genau so noch dasteht.
 */
return new class extends Migration
{
    public function up(): void
    {
        $session = TrainingSession::query()
            ->whereKey(6830)
            ->where('user_id', 1)
            ->where('type', 'race_prep')
            ->where('status', 'planned')
            ->whereDate('planned_date', '2026-12-31')
            ->first();

        if (! $session) {
            return;
        }

        $session->distance_km  = 5;
        $session->duration_min = 28;
        $session->pace_target  = '5:30';
        // Jans Pacer-Wunsch soll keine Neuberechnung mehr umwerfen.
        $session->pinned_at    = now();
        $session->save();
    }

    public function down(): void
    {
        // Datenkorrektur, kein Rückweg.
    }
};
