<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Die KI-Verpflegungstipps sind seit 29.10.2026 weg; seit Verpflegung V1
 * (20.12.2026) rechnet App\Services\Nutrition\Fueling ohne Modell und nichts
 * liest oder schreibt die Spalte mehr. Eigener Schritt nach dem Code, damit
 * der Container, der während der Migration noch läuft, sie nicht mehr anfasst.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('training_sessions', 'nutrition_tips')) {
            Schema::table('training_sessions', function (Blueprint $table) {
                $table->dropColumn('nutrition_tips');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasColumn('training_sessions', 'nutrition_tips')) {
            Schema::table('training_sessions', function (Blueprint $table) {
                $table->json('nutrition_tips')->nullable();
            });
        }
    }
};
