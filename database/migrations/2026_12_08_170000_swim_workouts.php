<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Eigene Schwimm-Workouts (Paket 4, Jan 08.12.2026): Bahnlänge am Workout,
 * Schwellentempo (CSS) je 100 m im Profil — freiwillig, ohne Eintrag zählen
 * die eigenen Schwimmeinheiten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workouts', function (Blueprint $table) {
            $table->unsignedSmallInteger('pool_length_m')->nullable()->after('type');
        });
        Schema::table('runner_profiles', function (Blueprint $table) {
            $table->unsignedSmallInteger('swim_css_sec')->nullable()->after('ftp');
        });
    }

    public function down(): void
    {
        Schema::table('workouts', fn (Blueprint $table) => $table->dropColumn('pool_length_m'));
        Schema::table('runner_profiles', fn (Blueprint $table) => $table->dropColumn('swim_css_sec'));
    }
};
