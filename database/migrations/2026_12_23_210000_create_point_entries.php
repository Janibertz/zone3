<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Punkte, Paket P1 (Jan, 23.12.2026, zuerst nur in der Vorschau). Ein Buch
 * statt einer Zahl am Konto: jede Gutschrift ist eine Zeile mit einem
 * Schlüssel, der je Konto nur einmal vorkommt (`session:812`, `week:2026-12-21`).
 * So lässt sich jede Regel nachrechnen, ohne doppelt zu zählen, und eine
 * Gutschrift fällt weg, wenn ihr Grund wegfällt (Lauf gelöscht).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('point_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('key', 80);
            $table->string('kind', 24);
            $table->unsignedSmallInteger('points');
            $table->date('occurred_on');
            $table->foreignId('training_session_id')->nullable()->constrained()->nullOnDelete();
            $table->json('meta')->nullable();
            $table->dateTime('seen_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'key']);
            $table->index(['user_id', 'occurred_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('point_entries');
    }
};
