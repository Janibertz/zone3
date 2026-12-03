<?php

use App\Models\TrainingSession;
use App\Services\Run\SessionStructure;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Bestzeiten aus Apple-Health-Trainings verwerfen (03.12.2026).
 *
 * Die App zählte die Distanz von iPhone und Watch zusammen; die
 * Streckenreihe war doppelt (und mehr) so lang, und daraus entstanden
 * Bestzeiten wie 5 km in 18:35 aus einem Lauf in 7:27/km. Der höchste
 * VDOT gewinnt, also standen Schwelle, Zonen und Plan-Paces auf dieser
 * Zahl (Saskia VDOT 54, Simon 134). Die Reihe selbst ist nicht gespeichert,
 * eine Bestzeit lässt sich also nicht neu rechnen — alle aus Apple gehen.
 *
 * Für die Betroffenen (Jan, 03.12.2026): gespeicherte Schwelle zurücksetzen,
 * damit sie neu gerechnet wird, und die geplanten Läufe ab heute mit dem
 * richtigen VDOT neu bauen (Katalog, ohne KI).
 */
return new class extends Migration
{
    public function up(): void
    {
        $rows = DB::table('best_efforts')
            ->join('activities', 'activities.id', '=', 'best_efforts.activity_id')
            ->where('activities.source', 'apple')
            ->select('best_efforts.id', 'best_efforts.user_id', 'best_efforts.activity_id')
            ->get();

        if ($rows->isEmpty()) {
            return;
        }

        $users      = $rows->pluck('user_id')->unique()->values()->all();
        $activities = $rows->pluck('activity_id')->unique()->values()->all();

        DB::table('best_efforts')->whereIn('id', $rows->pluck('id'))->delete();

        DB::table('runner_profiles')->whereIn('user_id', $users)->update([
            'threshold_speed'              => null,
            'threshold_pace_calculated_at' => null,
        ]);
        DB::table('runner_profiles')
            ->whereIn('user_id', $users)
            ->whereIn('pending_pr_activity_id', $activities)
            ->update(['pending_pr_activity_id' => null]);

        $rebuilt = $this->rebuildPlannedRuns($users);

        Log::warning('Apple-Bestzeiten verworfen (doppelte Streckenreihe)', [
            'users'        => $users,
            'best_efforts' => $rows->count(),
            'rebuilt'      => $rebuilt,
        ]);
    }

    /**
     * Wie `sessions:rebuild-steps`, dazu gepinnte Läufe aus dem Katalog,
     * wenn der neue Ablauf dieselben Abschnitte hat — dann ändert sich nur
     * die Pace. Eine eigene Struktur (Builder, geteiltes Workout) bleibt.
     */
    private function rebuildPlannedRuns(array $users): int
    {
        $structure = app(SessionStructure::class);
        $done      = 0;

        $sessions = TrainingSession::whereIn('user_id', $users)
            ->where('status', 'planned')
            ->whereDate('planned_date', '>=', now()->toDateString())
            ->whereNull('sport_type')
            ->with('user.runnerProfile')
            ->get();

        foreach ($sessions as $session) {
            if (! $structure->supports($session)) {
                continue;
            }

            $before = $session->steps;
            if ($session->pinned_at !== null && $session->workout_variant === null) {
                continue;
            }

            if (! $structure->apply($session)) {
                continue;
            }

            if ($session->pinned_at !== null && self::shape($before) !== self::shape($session->steps)) {
                continue;
            }

            $session->save();
            $done++;
        }

        return $done;
    }

    private static function shape(mixed $steps): string
    {
        return implode(',', array_map(
            fn ($s) => ($s['type'] ?? '?') . 'x' . ($s['repetitions'] ?? 1),
            is_array($steps) ? array_values($steps) : [],
        ));
    }

    public function down(): void
    {
        // Gelöschte Bestzeiten waren falsch; nichts zurückzuholen.
    }
};
