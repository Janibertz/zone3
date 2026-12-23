<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Die Vorschau auf die nächste Trainingswoche (ab Donnerstag, Jan 23.12.2026).
 * Am Ziel, nicht am Plan: jede Neuberechnung legt einen neuen Plan an, die
 * Vorschau vom Donnerstag muss den Sonntag überleben, damit Zone3 sagen kann,
 * was sich geändert hat und warum ({@see \App\Services\Plan\WeekPreview}).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->json('week_preview')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('events', function (Blueprint $table) {
            $table->dropColumn('week_preview');
        });
    }
};
