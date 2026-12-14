<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stufe 5: der Coach meldet sich von selbst (Jans Antworten vom 14.12.2026).
 *
 * `coach_checkins` merkt sich jeden Anlass einmal (Konto, Art, Bezug) — für
 * „nur einmal je Anlass“ und für die Grenzen (einer am Tag, drei in sieben
 * Tagen). Der Text steht in `coach_messages`, hier nur die Verknüpfung.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coach_checkins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('ref', 40);
            $table->string('status', 10)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->foreignId('coach_message_id')->nullable()->constrained('coach_messages')->nullOnDelete();
            $table->foreignId('recommendation_id')->nullable()->constrained('session_recommendations')->nullOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'kind', 'ref']);
            $table->index(['user_id', 'sent_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('notify_coach_checkins')->default(true)->after('notify_monthly_review');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('notify_coach_checkins');
        });
        Schema::dropIfExists('coach_checkins');
    }
};
