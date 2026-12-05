<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Eine Antwort auf die Rückfrage nach einem Lauf gilt zwei Wochen, dann
 * beschreibt sie einen anderen Trainingsstand. Das galt nur für Antworten
 * seit dem 01.12.2026: die älteren kamen aus dem alten Notizfeld ins
 * Gedächtnis (Art „alt“) und liefen nie ab — im Plan, im Tagesvorschlag und
 * in der Nachricht nach einem Lauf stand so monatelang „Müde“ von einem Lauf
 * im August (Jan, 05.12.2026).
 *
 * Sie bekommen dieselbe Frist, gezählt ab dem Tag der Antwort. Was älter
 * ist, gilt damit ab sofort nicht mehr und wird vom nächtlichen Aufräumen
 * (`coach:prune-memories`) nach 30 Tagen gelöscht, wie jeder abgelaufene
 * Eintrag. Erkannt nur am festen Anfang, den der Code jeder dieser
 * Antworten gegeben hat; alles andere unter „alt“ bleibt, wie es ist.
 */
return new class extends Migration
{
    private const VALID_DAYS = 14;

    public function up(): void
    {
        if (! Schema::hasTable('coach_memories')) {
            return;
        }

        $count = 0;

        DB::table('coach_memories')
            ->where('kind', 'alt')
            ->whereNull('replaced_by')
            ->whereNull('valid_until')
            ->where('text', 'like', 'Rückmeldung zu "%')
            ->orderBy('id')
            ->get(['id', 'created_at'])
            ->each(function ($row) use (&$count) {
                $until = CarbonImmutable::parse($row->created_at)->startOfDay()->addDays(self::VALID_DAYS);

                DB::table('coach_memories')->where('id', $row->id)->update(['valid_until' => $until->toDateString()]);
                $count++;
            });

        if ($count > 0) {
            Log::info('Übernommene Lauf-Antworten laufen nach zwei Wochen aus', ['count' => $count]);
        }
    }

    public function down(): void
    {
        // Bewusst leer: welche Einträge vorher ohne Frist waren, steht nirgends mehr.
    }
};
