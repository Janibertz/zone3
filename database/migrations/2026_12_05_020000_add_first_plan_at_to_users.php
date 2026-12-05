<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * „Hatte dieses Konto schon einmal einen Plan?“ (05.12.2026).
 *
 * Der Kennenlernlauf am ersten Tag gehört nur in den allerersten Plan. Aus
 * den Daten lässt sich das nicht sicher lesen: ein gelöschtes Rennen nimmt
 * Plan und Einheiten mit, und das Konto sähe danach wieder neu aus. Darum
 * steht der Zeitpunkt des ersten gespeicherten Plans am Konto.
 *
 * Bestand: wer einen Plan hat oder Einheiten, die an einem Plan oder Rennen
 * hingen, gilt als „hatte einen Plan“ — mit dem frühesten Datum, das sich
 * dafür finden lässt.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('first_plan_at')->nullable();
        });

        $first = [];

        foreach (DB::table('training_plans')->selectRaw('user_id, MIN(created_at) AS first')->groupBy('user_id')->get() as $row) {
            $first[$row->user_id] = $row->first;
        }

        $sessions = DB::table('training_sessions')
            ->where(fn ($q) => $q->whereNotNull('training_plan_id')->orWhereNotNull('event_id'))
            ->selectRaw('user_id, MIN(created_at) AS first')
            ->groupBy('user_id')
            ->get();

        foreach ($sessions as $row) {
            if (! isset($first[$row->user_id]) || ($row->first !== null && $row->first < $first[$row->user_id])) {
                $first[$row->user_id] = $row->first ?? ($first[$row->user_id] ?? null);
            }
        }

        foreach ($first as $userId => $at) {
            DB::table('users')->where('id', $userId)->update(['first_plan_at' => $at ?? now()]);
        }
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('first_plan_at');
        });
    }
};
