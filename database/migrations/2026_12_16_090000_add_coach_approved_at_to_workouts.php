<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Geteilte Workouts anderer darf der Coach nur einplanen, wenn ein Admin sie
 * dafür freigegeben hat (Jan, 16.12.2026). Die eigenen eines Athleten darf
 * er immer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workouts', function (Blueprint $table) {
            $table->timestamp('coach_approved_at')->nullable()->after('published_at');
        });
    }

    public function down(): void
    {
        Schema::table('workouts', function (Blueprint $table) {
            $table->dropColumn('coach_approved_at');
        });
    }
};
