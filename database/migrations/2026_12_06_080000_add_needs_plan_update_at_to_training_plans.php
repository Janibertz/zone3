<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Seit wann ein Plan zur Neuberechnung vorgemerkt ist. Am 06.12.2026 stand
 * der gelbe Hinweis auf der Planseite, und niemand konnte mehr sagen, wann
 * und wodurch die Vormerkung entstanden war — der Deploy hatte das Log
 * geleert. /diagnose zeigt den Zeitpunkt jetzt mit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('training_plans', function (Blueprint $table) {
            $table->timestamp('needs_plan_update_at')->nullable()->after('needs_plan_update');
        });

        // Was heute schon vorgemerkt ist, hat keinen bekannten Zeitpunkt.
        // Leer lassen statt einen zu erfinden.
    }

    public function down(): void
    {
        Schema::table('training_plans', function (Blueprint $table) {
            $table->dropColumn('needs_plan_update_at');
        });
    }
};
