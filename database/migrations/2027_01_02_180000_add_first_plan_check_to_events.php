<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * „Dein Plan steht“ mit drei Karten (Jan, 02.01.2027, enduco Schritt 6, nur
 * in der Vorschau): was der Athlet bestätigt oder geändert hat
 * (`events.first_plan_check`, je Karte `{state, at, …}`) und der Startumfang,
 * den er gewählt hat (`events.start_week_km`, Kilometer der ersten vollen
 * Planwoche, {@see \App\Services\PlanContextBuilder::volumeFor()}).
 *
 * Jede Einheit merkt sich, auf welchen Startumfang sie gebaut wurde
 * (`training_sessions.start_km`), damit {@see \App\Services\PlanDeltaService}
 * die betroffenen Wochen nach einer Änderung neu schreibt.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->json('first_plan_check')->nullable();
            $table->decimal('start_week_km', 5, 1)->nullable();
        });

        Schema::table('training_sessions', function (Blueprint $table) {
            $table->string('start_km', 10)->nullable()->after('week_feel');
        });
    }

    public function down(): void
    {
        Schema::table('training_sessions', function (Blueprint $table) {
            $table->dropColumn('start_km');
        });
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn(['first_plan_check', 'start_week_km']);
        });
    }
};
