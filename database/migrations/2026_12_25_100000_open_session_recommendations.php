<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ein Vorschlag des Coaches darf auch eine neue Einheit sein (Jan,
 * 25.12.2026): Rad am Ruhetag, etwas zusätzlich zum Lauf. Dafür gibt es noch
 * keine Einheit, an der er hängen könnte — er hängt an seinem Datum.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('session_recommendations', function (Blueprint $table) {
            $table->unsignedBigInteger('training_session_id')->nullable()->change();
            $table->date('planned_date')->nullable()->after('training_session_id');
        });
    }

    public function down(): void
    {
        Schema::table('session_recommendations', function (Blueprint $table) {
            $table->dropColumn('planned_date');
        });
    }
};
