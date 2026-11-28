<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ob der App-Build auf diesem iPhone eine abgelaufene Live Activity selbst
 * wegräumt, wenn der Server eine neue startet (28.11.2026). Nur dann startet
 * der Server nach Apples 8-Stunden-Grenze neu — sonst stünden zwei Karten
 * auf dem Sperrbildschirm.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('live_activity_devices', function (Blueprint $table) {
            $table->boolean('replaces')->default(false)->after('started_on');
        });
    }

    public function down(): void
    {
        Schema::table('live_activity_devices', fn (Blueprint $t) => $t->dropColumn('replaces'));
    }
};
