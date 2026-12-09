<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Kraftsätze lassen sich auf der Aktivitätsseite bearbeiten (Jan,
 * 09.12.2026). Gesetzt, sobald jemand das tut: danach überschreibt kein
 * Import der Uhr die Sätze mehr.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->timestamp('strength_sets_edited_at')->nullable()->after('strength_sets');
        });
    }

    public function down(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->dropColumn('strength_sets_edited_at');
        });
    }
};
