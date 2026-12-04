<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Der tägliche KI-Spruch steht seit dem 28.10.2026 nicht mehr auf Heute, die
 * Route dazu ist seit Paket 3 weg, und seit Paket 5 schreibt niemand mehr in
 * die beiden Spalten. Bewusst ein eigener Schritt nach dem Code: der
 * Container, der während der Migration noch läuft, fasst sie nicht mehr an.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['daily_message', 'daily_message_date'] as $column) {
            if (Schema::hasColumn('runner_profiles', $column)) {
                Schema::table('runner_profiles', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }

    public function down(): void
    {
        Schema::table('runner_profiles', function (Blueprint $table) {
            if (! Schema::hasColumn('runner_profiles', 'daily_message')) {
                $table->text('daily_message')->nullable();
            }
            if (! Schema::hasColumn('runner_profiles', 'daily_message_date')) {
                $table->date('daily_message_date')->nullable();
            }
        });
    }
};
