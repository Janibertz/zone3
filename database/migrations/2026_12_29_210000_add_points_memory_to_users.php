<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Großes Update (Punkte für alle): die höchste je erreichte Stufe, damit sie
 * nie sinkt, und wann der erste Abgleich ab dem 01.12. gelaufen ist.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedSmallInteger('points_best_level')->default(0);
            $table->timestamp('points_synced_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['points_best_level', 'points_synced_at']);
        });
    }
};
