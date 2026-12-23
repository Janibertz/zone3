<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Punkte, Paket P3 (Jan, 23.12.2026, nur in der Vorschau): ein Teil lässt sich
 * vom Einsteiger bis zum Profi verbessern. Je gekaufter Stufe eine Zeile, die
 * Summe von `price_paid` zählt zum Ausgegebenen.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('avatar_upgrades', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('item', 60);
            $table->unsignedTinyInteger('tier');
            $table->unsignedInteger('price_paid')->default(0);
            $table->timestamps();
            $table->unique(['user_id', 'item', 'tier']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('avatar_upgrades');
    }
};
