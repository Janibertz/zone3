<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Suunto als Quelle und Ziel (03.12.2026).
 *
 * - `suunto_connections`: der Zugang (OAuth2, Access-Token 24 h, Refresh-Token).
 *   `suunto_username` ist der Suunto-Benutzername aus dem Token — der Webhook
 *   nennt nur ihn.
 * - `activities.suunto_start`: Kennung eines Suunto-Trainings = Startzeit (UTC,
 *   Unix-Sekunden) wie bei Polar und WHOOP; Suuntos `workoutKey` ist ein
 *   String und steht daneben.
 * - `suunto_scheduled_guides`: welche Einheit als welcher SuuntoPlus Guide auf
 *   der Uhr steht.
 * - `suunto_webhook_events`: jeder Aufruf von Suunto, vor jeder Filterung.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suunto_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('suunto_username', 128)->unique();
            $table->text('access_token');
            $table->text('refresh_token')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->string('scopes')->nullable();
            $table->timestamp('ai_consent_at')->nullable();
            $table->string('device_name')->nullable();
            $table->timestamp('activities_synced_at')->nullable();
            $table->timestamp('health_synced_at')->nullable();
            $table->timestamp('guides_synced_at')->nullable();
            $table->string('last_error')->nullable();
            $table->timestamp('last_error_at')->nullable();
            $table->timestamps();
        });

        Schema::table('activities', function (Blueprint $table) {
            $table->unsignedBigInteger('suunto_start')->nullable()->after('rouvy_activity_id');
            $table->string('suunto_workout_key', 64)->nullable()->after('suunto_start');
            $table->unique(['user_id', 'suunto_start']);
            $table->index('suunto_workout_key');
        });

        Schema::create('suunto_scheduled_guides', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('training_session_id')->nullable()->index();
            $table->string('guide_id', 32);
            $table->date('planned_date');
            $table->string('payload_hash', 64);
            $table->timestamps();
            $table->unique(['user_id', 'training_session_id']);
        });

        Schema::create('suunto_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('type', 40);
            $table->string('suunto_username', 128)->nullable();
            $table->string('entity_id', 64)->nullable();
            $table->string('outcome', 40);
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suunto_webhook_events');
        Schema::dropIfExists('suunto_scheduled_guides');

        Schema::table('activities', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'suunto_start']);
            $table->dropIndex(['suunto_workout_key']);
            $table->dropColumn(['suunto_start', 'suunto_workout_key']);
        });

        Schema::dropIfExists('suunto_connections');
    }
};
