<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Der Tag, an dem der Athlet die eingeplante Einheit ohne Plan gelöscht oder
 * ausgelassen hat (Jan, 28.11.2026: „Leer, Vorschlag nur auf Wunsch“). An
 * diesem Tag schreibt Zone3 keinen neuen Tagesvorschlag, bis er ihn holt.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('runner_profiles', function (Blueprint $table) {
            $table->date('today_cleared_on')->nullable()->after('recommendation_date');
        });
    }

    public function down(): void
    {
        Schema::table('runner_profiles', function (Blueprint $table) {
            $table->dropColumn('today_cleared_on');
        });
    }
};
