<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Freunde, Paket C (Jan, 11.12.2026): die Crew. Eine feste Gruppe aus
 * Freunden mit einem gemeinsamen Wochenziel in Plantreue.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('crews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('founder_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 40);
            // Der Name ist ein Inhalt von Nutzern: er lässt sich melden (Admin → Postfach).
            $table->dateTime('reported_at')->nullable();
            $table->foreignId('reported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('crew_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('crew_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // invited = der Gründer hat eingeladen, requested = möchte beitreten, active = dabei.
            $table->string('status', 16);
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('joined_at')->nullable();
            $table->timestamps();
            $table->unique(['crew_id', 'user_id']);
            $table->index(['user_id', 'status']);
        });

        Schema::create('crew_weeks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('crew_id')->constrained()->cascadeOnDelete();
            $table->date('week_start');
            // Was Zone3 vorgeschlagen hat, und was gilt (der Gründer darf ändern).
            $table->unsignedTinyInteger('suggested_pct');
            $table->unsignedTinyInteger('target_pct');
            // Erst am Wochenende gefüllt: der Stand, mit dem die Woche schloss.
            $table->unsignedSmallInteger('done')->nullable();
            $table->unsignedSmallInteger('total')->nullable();
            $table->unsignedTinyInteger('pct')->nullable();
            $table->boolean('reached')->nullable();
            $table->json('complete_ids')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->timestamps();
            $table->unique(['crew_id', 'week_start']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('crew_weeks');
        Schema::dropIfExists('crew_members');
        Schema::dropIfExists('crews');
    }
};
