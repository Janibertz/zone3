<?php

use App\Models\TrainingSession;
use App\Models\Workout;
use App\Services\WorkoutPaceResolver;
use Illuminate\Database\Migrations\Migration;

/**
 * Eigene Workouts mit „LAP" am Ein- oder Auslaufen kamen bis 08.12.2026 mit
 * 10 min statt offenem Abschnitt in den Plan und auf die Uhr. Geplante
 * Einheiten ab heute, deren Ablauf genau der alten Übersetzung des Workouts
 * entspricht, bekommen den richtigen. Hat der Athlet oder der Coach die
 * Einheit seither verändert, passt der Ablauf nicht mehr und sie bleibt.
 *
 * Zweiter Lauf: der erste verglich die Schritte als Text, MySQL speichert
 * JSON aber mit sortierten Schlüsseln — so passte keine Einheit.
 */
return new class extends Migration
{
    public function up(): void
    {
        $resolver = app(WorkoutPaceResolver::class);

        Workout::query()->with('user.runnerProfile')->get()
            ->filter(fn (Workout $w) => collect($w->blocks ?? [])->contains(fn ($b) => ! empty($b['lap_button'])))
            ->each(function (Workout $w) use ($resolver) {
                $profile = $w->user?->runnerProfile;
                $old     = $resolver->resolve($w, $profile, withLapButton: false);
                $new     = $resolver->resolve($w, $profile);

                TrainingSession::where('user_id', $w->user_id)
                    ->where('title', $w->name)
                    ->where('status', 'planned')
                    ->whereDate('planned_date', '>=', today())
                    ->get()
                    ->filter(fn (TrainingSession $s) => self::same($s->steps, $old['steps']))
                    ->each(function (TrainingSession $s) use ($new) {
                        $s->update([
                            'steps'        => $new['steps'],
                            'duration_min' => $new['duration_min'] ?: $s->duration_min,
                            'distance_km'  => $new['distance_km'],
                        ]);
                    });
            });
    }

    private static function same(mixed $a, mixed $b): bool
    {
        $norm = function ($v) use (&$norm) {
            if (! is_array($v)) {
                return is_float($v) && floor($v) == $v ? (int) $v : $v;
            }
            $v = array_map($norm, $v);
            if (! array_is_list($v)) {
                ksort($v);
            }

            return $v;
        };

        return $norm($a) === $norm($b);
    }

    public function down(): void {}
};
