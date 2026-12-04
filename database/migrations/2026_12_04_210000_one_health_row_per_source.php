<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Erholungswerte: eine Tageszeile je Quelle (Befund B12 der Plattform-Analyse).
 *
 * Bis hierher teilten sich alle Uhren eine Zeile je Tag, und `source` zeigte
 * nur den letzten Schreiber. Beim Uhrenwechsel standen Werte zweier Geräte
 * in einer Zeile, und beim Trennen (gelöscht wird nach `source`) blieben
 * fremde Werte stehen oder gingen mit.
 *
 * - Zeilen ohne Quelle stammen aus der Zeit vor COROS (06.11.2026), als nur
 *   Garmin schrieb: sie werden `garmin`.
 * - Eindeutig ist jetzt (user_id, date, source). Der neue Index kommt zuerst:
 *   MySQL braucht für den Fremdschlüssel auf user_id durchgehend einen Index.
 */
return new class extends Migration
{
    public function up(): void
    {
        $filled = DB::table('garmin_daily_metrics')->whereNull('source')->update(['source' => 'garmin']);

        Schema::table('garmin_daily_metrics', function (Blueprint $table) {
            $table->string('source', 10)->default('garmin')->nullable(false)->change();
            $table->unique(['user_id', 'date', 'source']);
        });

        Schema::table('garmin_daily_metrics', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'date']);
        });

        if ($filled > 0) {
            logger()->info('Erholungswerte: Zeilen ohne Quelle auf garmin gesetzt', ['rows' => $filled]);
        }
    }

    public function down(): void
    {
        // Zurück auf eine Zeile je Tag geht nur, solange kein Tag zwei
        // Quellen hat; sonst scheitert der alte Index, und das soll er.
        Schema::table('garmin_daily_metrics', function (Blueprint $table) {
            $table->unique(['user_id', 'date']);
        });

        Schema::table('garmin_daily_metrics', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'date', 'source']);
            $table->string('source', 10)->nullable()->default(null)->change();
        });
    }
};
