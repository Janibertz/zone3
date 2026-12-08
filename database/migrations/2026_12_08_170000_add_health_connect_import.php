<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Health Connect aus der Android-App (08.12.2026), gebaut wie Apple Health.
 *
 * - `users.health_connect_consent_at`: die eigene Einwilligung, dass die
 *   Werte an Zone3 gehen und in die Prompts dürfen. Ohne nimmt der Server
 *   nichts an. Dazu je ein Zeitstempel für den letzten Abgleich.
 * - `activities.health_connect_start`: Kennung eines Trainings aus Health
 *   Connect = Startzeit (UTC, Unix-Sekunden) wie bei Apple Health.
 * - `garmin_daily_metrics.source` wird 16 Zeichen breit: `health_connect`
 *   passt nicht in 10. Dieselbe Breite wie `activities.source`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('health_connect_consent_at')->nullable();
            $table->timestamp('health_connect_synced_at')->nullable();
            $table->timestamp('health_connect_activities_synced_at')->nullable();
        });

        Schema::table('activities', function (Blueprint $table) {
            $table->unsignedBigInteger('health_connect_start')->nullable()->after('suunto_workout_key');
            $table->unique(['user_id', 'health_connect_start']);
        });

        Schema::table('garmin_daily_metrics', function (Blueprint $table) {
            $table->string('source', 16)->default('garmin')->nullable(false)->change();
        });
    }

    public function down(): void
    {
        // Zeilen aus Health Connect passen nicht mehr in 10 Zeichen.
        \Illuminate\Support\Facades\DB::table('garmin_daily_metrics')->where('source', 'health_connect')->delete();

        Schema::table('garmin_daily_metrics', function (Blueprint $table) {
            $table->string('source', 10)->default('garmin')->nullable(false)->change();
        });

        Schema::table('activities', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'health_connect_start']);
            $table->dropColumn('health_connect_start');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['health_connect_consent_at', 'health_connect_synced_at', 'health_connect_activities_synced_at']);
        });
    }
};
