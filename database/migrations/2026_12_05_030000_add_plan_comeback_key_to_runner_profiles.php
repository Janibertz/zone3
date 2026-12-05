<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Auf welche Krankheit der Plan zuletzt eingestellt wurde (`sick:2026-12-03`).
 *
 * `plan:auto-update` vergleicht das jeden Morgen mit der Krankheit, die
 * heute gilt, und rechnet neu, wenn beide auseinanderliegen: eine neue
 * Krankheitspause aus dem Chat, ein weiterer Kranktag in der Tagesform,
 * „Wiedereinstieg abschließen“. Leer heißt: der Plan läuft normal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('runner_profiles', function (Blueprint $table) {
            $table->string('plan_comeback_key', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('runner_profiles', function (Blueprint $table) {
            $table->dropColumn('plan_comeback_key');
        });
    }
};
