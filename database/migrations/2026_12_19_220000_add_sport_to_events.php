<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Triathlon und Hyrox, Paket T0 (Jans Go vom 19.12.2026): ein Ziel kennt
 * seine Sportart. Jedes bestehende Ziel ist ein Lauf (`run`), und solange
 * keine Oberfläche ein anderes anlegt, bleibt das so — kein laufender Plan
 * ändert sich dadurch.
 *
 * Die drei Teilstrecken gelten nur für einen Triathlon mit eigener Distanz
 * (Volkstriathlon oder `tri_custom`); die Normdistanzen stehen in
 * {@see \App\Services\Triathlon\TriathlonDistance}.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->string('sport', 16)->default('run')->after('goal_type');
            $table->unsignedInteger('swim_m')->nullable()->after('distance_km');
            $table->decimal('bike_km', 6, 1)->nullable()->after('swim_m');
            $table->decimal('run_km', 6, 2)->nullable()->after('bike_km');
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn(['sport', 'swim_m', 'bike_km', 'run_km']);
        });
    }
};
