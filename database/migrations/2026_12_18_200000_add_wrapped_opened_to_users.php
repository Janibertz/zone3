<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nach „Später“ bleibt auf Heute eine kleine Kachel zum Rückblick stehen,
 * bis er geöffnet wurde (18.12.2026, Jan). Gemerkt wird das Jahr, dessen
 * Rückblick geöffnet ist.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedSmallInteger('wrapped_opened')->nullable()->after('moment_wrapped_seen');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('wrapped_opened');
        });
    }
};
