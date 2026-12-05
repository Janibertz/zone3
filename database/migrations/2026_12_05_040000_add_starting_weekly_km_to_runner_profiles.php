<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * „Wie viel läufst du zurzeit pro Woche?“ aus dem Onboarding.
 *
 * Ein neues Konto ohne Läufe hatte keinen Wochenumfang, und das Gerüst
 * füllte die Woche nach Verfügbarkeit: vier Tage mit je einer Stunde hieß
 * vier Stunden Laufen in der ersten Woche, egal ob jemand 50 km gewohnt ist
 * oder noch nie gelaufen. Die Angabe gilt, bis echte Läufe da sind
 * ({@see \App\Services\WeeklyVolumeService::stated()}); `_on` ist der Tag
 * der Angabe.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('runner_profiles', function (Blueprint $table) {
            $table->unsignedSmallInteger('starting_weekly_km')->nullable();
            $table->date('starting_weekly_km_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('runner_profiles', function (Blueprint $table) {
            $table->dropColumn(['starting_weekly_km', 'starting_weekly_km_on']);
        });
    }
};
