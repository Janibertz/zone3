<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Seit wann die gemessene Schwelle selbst eingetragen ist („Dein Plan steht“
 * → Ändern). `thresholdDisplay()` sagt dann „selbst eingetragen am …“ statt
 * „aus deinen Läufen“; die nächste Berechnung aus den Läufen leert das Feld.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('runner_profiles', function (Blueprint $table) {
            $table->date('threshold_entered_on')->nullable()->after('threshold_pace_calculated_at');
        });
    }

    public function down(): void
    {
        Schema::table('runner_profiles', function (Blueprint $table) {
            $table->dropColumn('threshold_entered_on');
        });
    }
};
