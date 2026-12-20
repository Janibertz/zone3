<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Triathlon, Paket T1 als geschlossene Beta (Jan, 20.12.2026): ein Admin
 * schaltet Triathlon je Athlet frei. Vorgabe aus — für alle anderen ändert
 * sich nichts.
 *
 * Dazu, was das Gerüst eines Triathlonplans über die Woche wissen muss und
 * das Wochenraster nicht hergibt: an welchen Tagen ein Becken offen ist, an
 * welchen Tagen das Rad draußen gefahren werden kann, ob zwei Einheiten an
 * einem Tag erlaubt sind (Vorgabe aus, Jan), die Bahnlänge und womit unter
 * der Woche drinnen gefahren wird.
 *
 * Eine Koppel (Rad, direkt danach Laufen) ist eine Einheit; die Laufaktivität
 * danach hängt sich über `brick_run_activity_id` an.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('triathlon_enabled')->default(false)->after('friends_enabled');
        });

        Schema::table('runner_profiles', function (Blueprint $table) {
            $table->json('tri_pool_days')->nullable();
            $table->json('tri_bike_outdoor_days')->nullable();
            $table->boolean('tri_doubles')->default(false);
            $table->unsignedSmallInteger('tri_pool_length')->default(25);
            $table->string('tri_indoor_tool', 20)->nullable();
            $table->date('tri_ftp_reminded_on')->nullable();
        });

        Schema::table('training_sessions', function (Blueprint $table) {
            $table->foreignId('brick_run_activity_id')->nullable()->constrained('activities')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('training_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('brick_run_activity_id');
        });
        Schema::table('runner_profiles', function (Blueprint $table) {
            $table->dropColumn(['tri_pool_days', 'tri_bike_outdoor_days', 'tri_doubles', 'tri_pool_length', 'tri_indoor_tool', 'tri_ftp_reminded_on']);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('triathlon_enabled');
        });
    }
};
