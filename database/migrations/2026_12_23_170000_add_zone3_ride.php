<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Zone3 Ride, Paket R1 „Fahren“ (Jan, 23.12.2026): der eigene Indoor-Trainer.
 *
 * - `users.ride_enabled`: geschlossene Beta, ein Admin schaltet je Athlet
 *   frei. Vorgabe aus — für alle anderen ändert sich nichts.
 * - `activities.ride_start`: Kennung einer in Zone3 gefahrenen Einheit =
 *   Startzeit (UTC-Sekunden), wie beim FIT-Upload.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('ride_enabled')->default(false);
        });

        Schema::table('activities', function (Blueprint $table) {
            $table->unsignedBigInteger('ride_start')->nullable();
            $table->unique(['user_id', 'ride_start']);
        });
    }

    public function down(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'ride_start']);
            $table->dropColumn('ride_start');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('ride_enabled');
        });
    }
};
