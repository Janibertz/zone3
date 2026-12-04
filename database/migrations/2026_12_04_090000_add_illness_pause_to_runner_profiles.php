<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Die letzte Pause wegen Krankheit, auch nachdem sie vorbei ist (Jan,
 * 04.12.2026): danach schlägt die Tagesform-Prüfung einige Tage nichts
 * Härteres vor. `training_paused_until` taugt dafür nicht allein — das Ende
 * per Coach setzt es auf null, und den Anfang kennt es nicht.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('runner_profiles', function (Blueprint $table) {
            $table->date('illness_pause_from')->nullable();
            $table->date('illness_pause_until')->nullable();
        });

        // Laufende oder gerade beendete Krankheitspausen übernehmen. Der
        // Anfang steht nur an der Coach-Antwort, die die Pause gesetzt hat.
        $profiles = DB::table('runner_profiles')
            ->whereNotNull('training_paused_until')
            ->whereNotNull('training_pause_reason')
            ->get(['id', 'user_id', 'training_paused_until', 'training_pause_reason']);

        foreach ($profiles as $p) {
            if (! \App\Services\Wellbeing\HarderProposal::looksIll($p->training_pause_reason)) {
                continue;
            }
            $until = substr((string) $p->training_paused_until, 0, 10);
            $from  = null;
            if (Schema::hasTable('coach_messages')) {
                $from = DB::table('coach_messages')
                    ->where('user_id', $p->user_id)
                    ->where('role', 'assistant')
                    ->where('actions', 'like', '%training_paused%')
                    ->whereDate('created_at', '<=', $until)
                    ->orderByDesc('created_at')
                    ->value('created_at');
            }
            DB::table('runner_profiles')->where('id', $p->id)->update([
                'illness_pause_from'  => $from ? substr((string) $from, 0, 10) : $until,
                'illness_pause_until' => $until,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('runner_profiles', function (Blueprint $table) {
            $table->dropColumn(['illness_pause_from', 'illness_pause_until']);
        });
    }
};
