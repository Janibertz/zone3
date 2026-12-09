<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Freunde, Paket A (Jan, 09.12.2026): verbinden, Timeline, Anfeuern,
 * Kommentare, Plan-Sichtbarkeit, Bestenliste. Je Konto im Admin freigeschaltet.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('friends_enabled')->default(false);
            $table->string('friend_code', 24)->nullable()->unique();
        });

        Schema::create('friend_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('share_sessions')->default(true);
            $table->boolean('show_numbers')->default(true);
            $table->boolean('in_leaderboard')->default(true);
            $table->string('plan_default', 8)->default('none');
            $table->dateTime('seen_at')->nullable();
            $table->timestamps();
        });

        // Zwei Zeilen je Freundschaft: `plan_level` sagt, was user_id dem friend_id zeigt.
        Schema::create('friendships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('friend_id')->constrained('users')->cascadeOnDelete();
            $table->string('plan_level', 8)->default('none');
            $table->timestamps();
            $table->unique(['user_id', 'friend_id']);
        });

        Schema::create('friend_blocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('blocked_id')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['user_id', 'blocked_id']);
        });

        Schema::table('training_sessions', function (Blueprint $table) {
            // null = wie in den Einstellungen, true/false = für diese Einheit.
            $table->boolean('friends_shared')->nullable();
            $table->string('friends_note', 280)->nullable();
        });

        Schema::create('session_reactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('training_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 12);
            $table->timestamps();
            $table->unique(['training_session_id', 'user_id']);
        });

        Schema::create('session_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('training_session_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('body', 280);
            $table->dateTime('reported_at')->nullable();
            $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['training_session_id', 'id']);
        });

        // Am Tag, nicht an der Einheit: eine Neuberechnung legt Einheiten neu an.
        Schema::create('cheers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('from_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('to_user_id')->constrained('users')->cascadeOnDelete();
            $table->date('for_date');
            $table->string('session_title')->nullable();
            $table->string('message', 140)->nullable();
            $table->dateTime('delivered_at')->nullable();
            $table->timestamps();
            $table->unique(['from_user_id', 'to_user_id', 'for_date']);
            $table->index(['to_user_id', 'for_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cheers');
        Schema::dropIfExists('session_comments');
        Schema::dropIfExists('session_reactions');
        Schema::table('training_sessions', fn (Blueprint $t) => $t->dropColumn(['friends_shared', 'friends_note']));
        Schema::dropIfExists('friend_blocks');
        Schema::dropIfExists('friendships');
        Schema::dropIfExists('friend_settings');
        Schema::table('users', function (Blueprint $t) {
            $t->dropUnique(['friend_code']);
            $t->dropColumn(['friends_enabled', 'friend_code']);
        });
    }
};
