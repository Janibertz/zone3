<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Der Bestand bekommt den Status „verpasst“ (B10 der Plattform-Analyse,
 * Jan 04.12.2026): jede Einheit, deren Tag ohne Training verstrichen ist und
 * die bis heute `planned` blieb. Ruhetage nicht. Ab jetzt macht das
 * `sessions:mark-missed` jede Nacht.
 *
 * Über `DB::table`, damit `updated_at` der alten Zeilen stehen bleibt.
 */
return new class extends Migration
{
    public function up(): void
    {
        $count = DB::table('training_sessions')
            ->where('status', 'planned')
            ->where('type', '!=', 'rest')
            ->whereNull('activity_id')
            ->whereDate('planned_date', '<', now()->toDateString())
            ->update(['status' => 'missed']);

        Log::info('Bestand: verstrichene offene Einheiten auf verpasst gesetzt', ['sessions' => $count]);
    }

    public function down(): void
    {
        DB::table('training_sessions')->where('status', 'missed')->update(['status' => 'planned']);
    }
};
