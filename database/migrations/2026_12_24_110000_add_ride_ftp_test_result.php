<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * FTP-Test in Zone3 Ride (Jan, 24.12.2026): das Ergebnis eines Tests steht
 * an der Fahrt. Übernommen wird es erst mit „Übernehmen“ — der Wert kommt
 * dann von hier, nie aus dem Browser.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->unsignedSmallInteger('ride_test_ftp')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('activities', function (Blueprint $table) {
            $table->dropColumn('ride_test_ftp');
        });
    }
};
