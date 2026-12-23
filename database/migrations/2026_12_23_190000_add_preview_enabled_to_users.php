<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vorschau je Konto (Jan, 23.12.2026: „erst nur an mich ausrollen, bis es
 * perfekt ist“). Sichtbare Umbauten stehen zuerst nur für Konten mit
 * `users.preview_enabled`; ein Admin schaltet sie je Athlet ein. Vorgabe aus —
 * für alle anderen ändert sich nichts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('preview_enabled')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('preview_enabled');
        });
    }
};
