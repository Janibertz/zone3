<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Freunde, Paket B (Jan, 09.12.2026): zusammen laufen. Ein Treffpunkt ist
 * ein Ort plus Zeit plus Einheit; wer zusagt, steht in `meetup_participants`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meetups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('host_id')->constrained('users')->cascadeOnDelete();
            // Die Einheit des Gastgebers. Eine Neuberechnung legt Einheiten neu
            // an, darum trägt der Treffpunkt Titel, Typ und Dauer selbst.
            $table->foreignId('training_session_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title', 120);
            $table->string('type', 32);
            $table->string('sport_type', 32)->nullable();
            $table->string('workout_variant', 48)->nullable();
            $table->unsignedSmallInteger('duration_min')->nullable();
            $table->dateTime('starts_at');
            $table->string('place_name', 80);
            // Ein gesetzter Punkt, keine Ortung. Fünf Stellen sind rund ein Meter.
            $table->decimal('lat', 8, 5)->nullable();
            $table->decimal('lng', 8, 5)->nullable();
            // Offener Lauf: über den Link sieht ihn jeder, zusagen kann jedes Konto.
            $table->boolean('is_open')->default(false);
            $table->string('open_token', 40)->nullable()->unique();
            $table->dateTime('cancelled_at')->nullable();
            $table->dateTime('reminded_at')->nullable();
            $table->dateTime('reported_at')->nullable();
            $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index('starts_at');
        });

        // Auch der Gastgeber hat eine Zeile (role = host, answer = yes).
        Schema::create('meetup_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('meetup_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 8)->default('guest');
            // invited (noch keine Antwort), yes, maybe, no
            $table->string('answer', 8)->default('invited');
            // false = über den Link des offenen Laufs dazugekommen
            $table->boolean('invited')->default(true);
            $table->dateTime('arrived_at')->nullable();
            // Die Einheit, die die Zusage im Plan des Gastes eingetragen hat,
            // und wie sie vorher aussah (für eine spätere Absage).
            $table->foreignId('joined_session_id')->nullable()->constrained('training_sessions')->nullOnDelete();
            $table->string('joined_as', 8)->nullable();
            $table->json('before')->nullable();
            $table->timestamps();
            $table->unique(['meetup_id', 'user_id']);
            $table->index(['user_id', 'answer']);
        });

        // Offener Lauf (Jan, 09.12.2026): mitlaufen geht ohne Konto, nur mit
        // einem Vornamen. Der Schlüssel liegt im Browser des Gastes, damit
        // er wieder absagen kann.
        Schema::create('meetup_guests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('meetup_id')->constrained()->cascadeOnDelete();
            $table->string('name', 30);
            $table->string('key', 40)->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meetup_guests');
        Schema::dropIfExists('meetup_participants');
        Schema::dropIfExists('meetups');
    }
};
