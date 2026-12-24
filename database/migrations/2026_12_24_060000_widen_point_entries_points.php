<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Punkte vom Admin (bis 100.000) passten nicht in die kleine Spalte
 * (unsignedSmallInteger, höchstens 65.535): MySQL lehnte die Zeile ab,
 * SQLite in den Tests nicht.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('point_entries', function (Blueprint $table) {
            $table->unsignedInteger('points')->change();
        });
    }

    public function down(): void
    {
        Schema::table('point_entries', function (Blueprint $table) {
            $table->unsignedSmallInteger('points')->change();
        });
    }
};
