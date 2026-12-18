<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Der Rückblick auf das Jahr erscheint Ende Dezember einmal auf Heute
 * (18.12.2026, Jan). Gemerkt wird das Jahr, dessen Rückblick gesehen ist.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedSmallInteger('moment_wrapped_seen')->nullable()->after('moment_race_seen');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('moment_wrapped_seen');
        });
    }
};
