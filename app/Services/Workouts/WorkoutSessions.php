<?php

namespace App\Services\Workouts;

use App\Models\TrainingSession;
use App\Services\Bike\BikeWorkoutResolver;
use App\Services\Strength\StrengthWorkoutResolver;
use App\Services\Swim\SwimWorkoutResolver;
use App\Models\User;
use App\Models\Workout;
use App\Services\WorkoutPaceResolver;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Aus einem Workout wird eine Einheit — die eine Stelle dafür (Jan,
 * 08.12.2026). Vorher schrieben drei Wege (Einplanen im Builder, „Einheit
 * tauschen“ auf Heute, „Eigenes Workout“ auf der Planseite) je ihre eigene
 * Fassung und vergaßen je etwas anderes (Intensität, Baustein, Verbindung).
 *
 * Die Einheit merkt sich das Workout (`training_sessions.workout_id`).
 * Ändert der Athlet das Workout, zieht {@see refill()} die eingeplanten
 * Einheiten nach, die er auswählt.
 */
class WorkoutSessions
{
    public function __construct(private readonly WorkoutPaceResolver $resolver) {}

    /**
     * Die Einheit mit dem Workout füllen. Tag, Plan und Reihenfolge bleiben.
     * Speichert nicht.
     */
    public function fill(TrainingSession $session, Workout $workout, User $user): TrainingSession
    {
        $session->fromWorkout = true;

        if ($workout->isBike()) {
            return $session->fill(app(BikeWorkoutResolver::class)->fill($session, $workout, $user) + [
                'title'           => $workout->name,
                'description'     => $workout->description ?? '',
                'workout_variant' => null,
                'workout_id'      => $workout->id,
                'exercises'       => null,
                'nutrition_tips'  => null,
                'pinned_at'       => now(),
            ]);
        }

        if ($workout->isSwim()) {
            return $session->fill(app(SwimWorkoutResolver::class)->fill($session, $workout, $user) + [
                'title'           => $workout->name,
                'description'     => $workout->description ?? '',
                'workout_variant' => null,
                'workout_id'      => $workout->id,
                'nutrition_tips'  => null,
                'pinned_at'       => now(),
            ]);
        }

        if ($workout->isStrength()) {
            return $session->fill(app(StrengthWorkoutResolver::class)->fill($session, $workout, $user) + [
                'title'           => $workout->name,
                'description'     => $workout->description ?? '',
                'workout_variant' => null,
                'workout_id'      => $workout->id,
                'nutrition_tips'  => null,
                'pinned_at'       => now(),
            ]);
        }

        $resolved = $this->resolver->resolve($workout, $user->runnerProfile);

        $session->fill([
            'type'         => $workout->type,
            'sport_type'   => null,
            'title'        => $workout->name,
            'description'  => $workout->description ?? '',
            'duration_min' => $resolved['duration_min'] ?: ($workout->estimated_duration_min ?: $session->duration_min),
            'distance_km'  => $resolved['distance_km'] ?? $workout->estimated_distance_km,
            'pace_target'  => $resolved['pace_target'],
            'zone'         => $resolved['zone'],
            'steps'        => $resolved['steps'],
            'intensity'    => match (true) {
                in_array($workout->type, ['interval', 'tempo_run'], true) => 'high',
                ($resolved['zone'] ?? 2) >= 3                             => 'medium',
                default                                                   => 'low',
            },
            // Der Katalog-Baustein gehörte zur alten Einheit; stehen gelassen,
            // zählte er in der Rotation als gelaufen.
            'workout_variant' => null,
            'workout_id'      => $workout->id,
            'exercises'       => null,
            'nutrition_tips'  => null,
            // Der Athlet hat sich das ausgesucht — eine Neuberechnung darf es
            // nicht wegnehmen.
            'pinned_at'       => now(),
        ]);

        return $session;
    }

    /**
     * Das Workout an einem Tag einplanen: zusätzlich (ohne Plan, hinter
     * allem, was dort steht) oder statt einer offenen Einheit des Athleten.
     */
    public function schedule(User $user, Workout $workout, string $date, ?TrainingSession $instead = null): TrainingSession
    {
        return DB::transaction(function () use ($user, $workout, $date, $instead) {
            if ($instead) {
                $session = $this->fill($instead, $workout, $user);
                $session->save();
            } else {
                $session = $this->fill(new TrainingSession([
                    'user_id'          => $user->id,
                    'training_plan_id' => null,
                    'event_id'         => null,
                    'planned_date'     => $date,
                    'status'           => 'planned',
                    'sort_order'       => (int) TrainingSession::where('user_id', $user->id)
                        ->whereDate('planned_date', $date)->max('sort_order') + 1,
                ]), $workout, $user);
                $session->save();
            }

            $this->used($workout);

            return $session;
        });
    }

    /**
     * Eingeplante Einheiten des Athleten aus diesem Workout, ab heute und noch
     * offen — die, die eine Änderung am Workout mitnehmen kann.
     *
     * @return Collection<int, TrainingSession>
     */
    public function scheduled(Workout $workout, User $user): Collection
    {
        return TrainingSession::where('user_id', $user->id)
            ->where('workout_id', $workout->id)
            ->where('status', 'planned')
            ->whereDate('planned_date', '>=', today())
            ->orderBy('planned_date')
            ->orderBy('sort_order')
            ->get();
    }

    /**
     * Die ausgewählten Einheiten mit dem geänderten Workout neu füllen.
     *
     * @param  list<int>  $ids
     * @return int  Zahl der geänderten Einheiten
     */
    public function refill(Workout $workout, User $user, array $ids): int
    {
        $sessions = $this->scheduled($workout, $user)->whereIn('id', array_map('intval', $ids));

        DB::transaction(function () use ($sessions, $workout, $user) {
            foreach ($sessions as $session) {
                $this->fill($session, $workout, $user)->save();
            }
        });

        return $sessions->count();
    }

    /** Für die Bibliothek: wie oft und wann zuletzt. */
    public function used(Workout $workout): void
    {
        $workout->increment('times_used');
        $workout->forceFill(['last_used_at' => now()])->save();
    }

    /** Für den Builder: „Do 10.12. · Statt Lockerer Lauf“. */
    public static function present(TrainingSession $s): array
    {
        return [
            'id'    => $s->id,
            'date'  => $s->planned_date->toDateString(),
            'label' => $s->planned_date->locale('de')->isoFormat('dd DD.MM.'),
            'in_plan' => $s->training_plan_id !== null,
        ];
    }
}
