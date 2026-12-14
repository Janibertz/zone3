<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Einheiten teilen (Jan, 14.12.2026): an Freunde, in eine Crew, per Link
 * und auf Social Media. Regeln in {@see \App\Services\Friends\SessionShares}.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('session_shares', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Die geteilte Einheit, oder ein Workout aus dem Builder.
            $table->foreignId('training_session_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('workout_id')->nullable()->constrained()->nullOnDelete();
            // plan = geplante Einheit, done = erledigt (Ergebnis), workout = Builder-Workout.
            $table->string('kind', 12)->default('plan');
            $table->string('token', 16)->unique();
            // Was geteilt wurde, eingefroren: wer übernimmt, bekommt diesen Ablauf.
            $table->json('snapshot');
            $table->boolean('show_paces')->default(false);
            $table->boolean('challenge')->default(false);
            // „Mitlaufen anbieten“: Empfänger sehen „Ich komme“, dazu Uhrzeit und Treffpunkt (freiwillig).
            $table->boolean('join_offered')->default(false);
            $table->string('meet_time', 5)->nullable();
            $table->string('meet_place', 80)->nullable();
            // Der Link ist offen (öffentliche Seite). Aus = Link tot.
            $table->boolean('public')->default(false);
            $table->timestamps();
            $table->index(['user_id', 'training_session_id', 'kind']);
        });

        Schema::create('session_share_targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('session_share_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('crew_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('note', 280)->nullable();
            $table->timestamps();
            $table->index(['user_id', 'created_at']);
        });

        Schema::create('session_share_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('session_share_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->dateTime('joining_at')->nullable();
            $table->foreignId('taken_session_id')->nullable()->constrained('training_sessions')->nullOnDelete();
            $table->timestamps();
            $table->unique(['session_share_id', 'user_id']);
        });

        Schema::table('crew_messages', function (Blueprint $table) {
            $table->foreignId('session_share_id')->nullable()->after('training_session_id')->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('crew_messages', function (Blueprint $table) {
            $table->dropConstrainedForeignId('session_share_id');
        });
        Schema::dropIfExists('session_share_answers');
        Schema::dropIfExists('session_share_targets');
        Schema::dropIfExists('session_shares');
    }
};
