<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Das alte Notizfeld des Coaches (Jan, 19.12.2026). Seit Commit 0bd6f36 liest
 * und schreibt niemand mehr `runner_profiles.coach_notes`, und der Notausgang
 * `app_settings.coach_memory` ist weg. Bewusst ein eigener Schritt nach dem
 * Code: der Container, der während der Migration noch läuft, fasst die Spalte
 * nicht mehr an. Was dort stand, hat die Migration vom 01.12.2026 ins
 * Gedächtnis übernommen.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('runner_profiles', 'coach_notes')) {
            Schema::table('runner_profiles', fn (Blueprint $table) => $table->dropColumn('coach_notes'));
        }

        if (Schema::hasTable('app_settings')) {
            DB::table('app_settings')->where('key', 'coach_memory')->delete();
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('runner_profiles', 'coach_notes')) {
            Schema::table('runner_profiles', fn (Blueprint $table) => $table->text('coach_notes')->nullable());
        }
    }
};
