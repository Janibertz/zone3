<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wann das wöchentliche Aufräumen (coach:clean-memories) einen Eintrag
 * entfernt hat. Abgelöst oder abgelaufen sieht man einem Eintrag sonst nicht
 * an, wer es war (Coach, Athlet, Ablauf). Nur für die Zahl im Diagnose-Zugang.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('coach_memories', function (Blueprint $table) {
            $table->timestamp('cleaned_up_at')->nullable()->after('replaced_by');
        });
    }

    public function down(): void
    {
        Schema::table('coach_memories', function (Blueprint $table) {
            $table->dropColumn('cleaned_up_at');
        });
    }
};
