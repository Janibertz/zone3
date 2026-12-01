<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stufe 4 des Coaches: Lernen (Jans Go 01.12.2026).
 *
 * - `session_moves`: jede Verschiebung einer geplanten Einheit (von, nach,
 *   wer). Ein Muster daraus kommt erst, wenn sechs Wochen Daten da sind.
 * - `coach_setting_proposals`: Einstellungsvorschläge aus einem Muster
 *   („Mittwoch aus dem Wochenraster nehmen?“), höchstens einer je Woche,
 *   gilt ab dem nächsten Montag.
 * - `runner_profiles.memory_reviewed_at`: wann der Coach das Gedächtnis
 *   zuletzt aufgeräumt hat.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('session_moves', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('training_session_id')->nullable();
            $table->string('type', 40)->nullable();
            $table->date('from_date');
            $table->date('to_date');
            $table->string('source', 20)->default('system');
            $table->timestamp('created_at')->nullable();

            $table->index(['user_id', 'created_at']);
        });

        Schema::create('coach_setting_proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 30);
            $table->json('payload');
            $table->string('question', 200);
            $table->string('reason', 300);
            $table->string('status', 20)->default('pending');
            $table->date('applies_from')->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });

        Schema::table('runner_profiles', function (Blueprint $table) {
            $table->timestamp('memory_reviewed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('session_moves');
        Schema::dropIfExists('coach_setting_proposals');
        Schema::table('runner_profiles', fn (Blueprint $t) => $t->dropColumn('memory_reviewed_at'));
    }
};
