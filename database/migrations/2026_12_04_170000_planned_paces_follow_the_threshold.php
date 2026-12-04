<?php

use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Run\PaceRefresh;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Geplante Läufe folgen einer neuen Schwelle (Jan, 04.12.2026).
 *
 * `paces_vdot` ist der VDOT, auf dem die geplanten Einheiten eines Athleten
 * zuletzt standen — daran misst {@see PaceRefresh}, ob sich die Schwelle um
 * 1,5 % bewegt hat.
 *
 * Der Bestand wird einmal nachgerüstet: die geplanten Läufe ab heute
 * bekommen an ihren Abschnitten den Namen ihres Tempos, und wer noch
 * Einheiten aus einem älteren Stand im Plan hat, bekommt sie auf den
 * heutigen gezogen. Ohne Modell; der Ablauf bleibt, Wunsch-Tempi und
 * Builder-Workouts auch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('runner_profiles', function (Blueprint $table) {
            $table->double('paces_vdot')->nullable()->after('threshold_speed');
        });

        $refresh = app(PaceRefresh::class);

        $userIds = TrainingSession::where('status', 'planned')
            ->whereDate('planned_date', '>=', now()->toDateString())
            ->whereNull('sport_type')
            ->whereNotNull('steps')
            ->distinct()
            ->pluck('user_id');

        foreach (User::whereIn('id', $userIds)->get() as $user) {
            try {
                $keyed  = $refresh->backfill($user);
                $result = $refresh->forUser($user, force: true);

                if ($keyed > 0 || $result['sessions'] > 0) {
                    Log::info('Tempi geplanter Läufe nachgerüstet', [
                        'user_id'      => $user->id,
                        'mit_vermerk'  => $keyed,
                        'nachgezogen'  => $result['sessions'],
                    ]);
                }
            } catch (\Throwable $e) {
                // Ein Athlet, bei dem es hakt, hält den Deploy nicht auf —
                // seine Einheiten bleiben, wie sie sind.
                Log::warning('Tempi nachrüsten fehlgeschlagen', ['user_id' => $user->id, 'error' => $e->getMessage()]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('runner_profiles', function (Blueprint $table) {
            $table->dropColumn('paces_vdot');
        });
    }
};
