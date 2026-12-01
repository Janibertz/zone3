<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Was im geführten Krafttraining wirklich gemacht wurde (01.12.2026):
 * je Übung die Sätze mit Wiederholungen bzw. Sekunden. Eine Aktivität der
 * Uhr vom selben Tag hängt sich später an die Einheit, das Protokoll bleibt.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('training_sessions', function (Blueprint $table) {
            $table->json('strength_log')->nullable()->after('exercises');
        });
    }

    public function down(): void
    {
        Schema::table('training_sessions', function (Blueprint $table) {
            $table->dropColumn('strength_log');
        });
    }
};
