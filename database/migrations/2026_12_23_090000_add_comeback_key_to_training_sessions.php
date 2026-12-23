<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Auf welchen Wiedereinstieg eine Einheit geschrieben wurde
 * ({@see \App\Services\PlanContext::comebackMark()}). Ist er vorbei, schreibt
 * die nächste Neuberechnung die Einheit neu, auch wenn Art und Umfang noch
 * passen — sonst blieb „Nur symptomfrei starten“ wochenlang stehen
 * (Jan, 23.12.2026).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('training_sessions', function (Blueprint $table) {
            $table->string('comeback_key', 40)->nullable()->after('workout_variant');
        });
    }

    public function down(): void
    {
        Schema::table('training_sessions', function (Blueprint $table) {
            $table->dropColumn('comeback_key');
        });
    }
};
