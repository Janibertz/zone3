<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Punkte, Paket P2 (Jan, 23.12.2026, nur in der Vorschau): Avatar-Studio und
 * Shop. Was ein Athlet besitzt, steht je Teil als Zeile (gekauft oder
 * verdient, Grundausstattung braucht keine Zeile); ausgegeben ist die Summe
 * von `price_paid`. Was er trägt, steht je Sportart und Fach in
 * `users.avatar_look`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('avatar_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('item', 60);
            $table->string('source', 8);
            $table->unsignedInteger('price_paid')->default(0);
            $table->timestamps();
            $table->unique(['user_id', 'item']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->json('avatar_look')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('avatar_items');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('avatar_look');
        });
    }
};
