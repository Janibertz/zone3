<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Eine Einheit merkt sich, aus welchem eigenen Workout sie stammt
 * (Jan, 08.12.2026). Ändert der Athlet das Workout, fragt der Builder, ob die
 * eingeplanten Einheiten mitziehen sollen. Wird das Workout gelöscht, bleibt
 * die Einheit, nur die Verbindung fällt weg.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('training_sessions', function (Blueprint $table) {
            $table->foreignId('workout_id')->nullable()->after('workout_variant')
                ->constrained('workouts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('training_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('workout_id');
        });
    }
};
