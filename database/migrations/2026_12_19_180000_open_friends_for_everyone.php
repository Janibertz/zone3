<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Freunde sind für alle offen (Jan, 19.12.2026). Bis dahin schaltete ein
 * Admin jedes Konto einzeln frei. Jetzt ist der Schalter für alle an und für
 * neue Konten die Vorgabe; im Admin bleibt er, um Freunde für ein einzelnes
 * Konto auszublenden.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->where('friends_enabled', false)->update(['friends_enabled' => true]);

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('friends_enabled')->default(true)->change();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('friends_enabled')->default(false)->change();
        });
    }
};
