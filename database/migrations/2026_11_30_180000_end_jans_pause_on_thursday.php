<?php

use App\Models\RunnerProfile;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Coach\SessionWriter;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/**
 * Einmalige Korrektur für Jan (Konto 1), mit seiner Zustimmung vom
 * 30.11.2026: „Pause bis Donnerstag wegen Antibiotikum“ wurde als Pause bis
 * Freitag, 04.12. gespeichert (der Coach rechnete den Wochentag falsch),
 * und beide Freitagseinheiten standen auf „ausgelassen“. Richtig ist: letzter
 * Pausentag Donnerstag, 03.12., Freitag wird trainiert.
 *
 * Greift nur, wenn alles noch genau so steht — sonst ändert es nichts.
 */
return new class extends Migration
{
    public function up(): void
    {
        $profile = RunnerProfile::where('user_id', 1)->first();
        if (! $profile || $profile->training_paused_until?->toDateString() !== '2026-12-04' || $profile->training_pause_reason !== 'Antibiotikum') {
            Log::info('Pausen-Korrektur Konto 1: nichts zu tun');

            return;
        }

        $profile->update(['training_paused_until' => '2026-12-03']);

        $restored = 0;
        TrainingSession::where('user_id', 1)
            ->whereIn('id', [4176, 4177])
            ->whereDate('planned_date', '2026-12-04')
            ->where('status', 'skipped')
            ->get()
            ->each(function (TrainingSession $s) use (&$restored) {
                $s->update(['status' => 'planned']);
                $restored++;
            });

        if ($user = User::find(1)) {
            app(SessionWriter::class)->invalidateCoachCaches($user);
        }

        Log::info('Pausen-Korrektur Konto 1: Pause bis 03.12., Freitag wiederhergestellt', ['einheiten' => $restored]);
    }

    public function down(): void
    {
    }
};
