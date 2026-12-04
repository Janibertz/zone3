<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Eine Pause hat einen Anfang (Jan, 04.12.2026, Design-Prüfung).
 *
 * Bisher stand nur ihr Ende im Profil. Wer aus einer Pause zurückkam, sah
 * auf Heute vier leere Säulen und „0 von 10,8 km“, im Plan „Ruhetag“ —
 * ein Versäumnis statt einer Pause. Um die Pausentage zu zeigen, muss man
 * wissen, welche es waren.
 *
 * Bestand: der Anfang einer Krankheitspause steht schon im Profil, sonst an
 * der Coach-Antwort, die die Pause gesetzt hat. Lässt er sich nicht finden,
 * gilt für eine laufende Pause heute, für eine vergangene ihr letzter Tag —
 * lieber ein Pausentag zu wenig als erfundene.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('runner_profiles', function (Blueprint $table) {
            $table->date('training_paused_from')->nullable();
        });

        $today    = now()->toDateString();
        $profiles = DB::table('runner_profiles')
            ->whereNotNull('training_paused_until')
            ->get(['id', 'user_id', 'training_paused_until', 'illness_pause_from', 'illness_pause_until']);

        foreach ($profiles as $p) {
            $until = substr((string) $p->training_paused_until, 0, 10);
            $from  = null;

            if ($p->illness_pause_from && substr((string) $p->illness_pause_until, 0, 10) === $until) {
                $from = substr((string) $p->illness_pause_from, 0, 10);
            } elseif (Schema::hasTable('coach_messages')) {
                $set  = DB::table('coach_messages')
                    ->where('user_id', $p->user_id)
                    ->where('role', 'assistant')
                    ->where('actions', 'like', '%training_paused%')
                    ->whereDate('created_at', '<=', $until)
                    ->orderByDesc('created_at')
                    ->value('created_at');
                $from = $set ? substr((string) $set, 0, 10) : null;
            }

            $from ??= min($until, $today);

            DB::table('runner_profiles')->where('id', $p->id)->update([
                'training_paused_from' => min($from, $until),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('runner_profiles', function (Blueprint $table) {
            $table->dropColumn('training_paused_from');
        });
    }
};
