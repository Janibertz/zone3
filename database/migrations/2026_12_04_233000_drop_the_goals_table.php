<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Das alte Ziele-Modell (Goal) hatte keine Oberfläche mehr; ein Ziel ist seit
 * langem ein Event. In der Produktion stand am 04.12.2026 eine alte Zeile,
 * keine aktive (Jan: löschen). Bewusst ein eigener Schritt nach dem Code: der
 * Container, der während der Migration noch läuft, liest die Tabelle nicht
 * mehr.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('goals');
    }

    public function down(): void
    {
        if (Schema::hasTable('goals')) {
            return;
        }

        Schema::create('goals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('type');
            $table->decimal('target_value', 10, 2);
            $table->string('unit')->nullable();
            $table->integer('target_time_hours')->nullable();
            $table->integer('target_time_minutes')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->json('meta')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
        });
    }
};
