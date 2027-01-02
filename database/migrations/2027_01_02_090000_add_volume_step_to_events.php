<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wie schnell der Wochenumfang bis zum Rennen wachsen darf (Jan,
 * 02.01.2027, Board D „Dein Weg bis zum Rennen“): careful 5 %, normal 8 %,
 * bold 10 % je Belastungswoche. Null heißt normal; bestehende Pläne ändern
 * sich nicht. Gelesen nur mit Vorschau ({@see \App\Services\PeriodizationService::progressionPct()}).
 *
 * Jede Einheit merkt sich die Stufe, auf die sie gebaut wurde
 * (`training_sessions.volume_step`, null = normal), damit
 * {@see \App\Services\PlanDeltaService} eine Woche nach einem Stufenwechsel
 * neu schreibt statt sie mit 30 % Luft stehen zu lassen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->string('volume_step', 10)->nullable()->after('early_recovery_week');
        });
        Schema::table('training_sessions', function (Blueprint $table) {
            $table->string('volume_step', 10)->nullable()->after('comeback_key');
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn('volume_step');
        });
        Schema::table('training_sessions', function (Blueprint $table) {
            $table->dropColumn('volume_step');
        });
    }
};
