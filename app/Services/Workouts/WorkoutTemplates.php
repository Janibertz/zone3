<?php

namespace App\Services\Workouts;

use App\Models\RunnerProfile;
use App\Models\Workout;
use App\Services\WorkoutPaceResolver;

/**
 * Vorlagen für den Wizard „Neues Workout“ (Mockup „Workouts überarbeiten“,
 * Jan 08.12.2026): Schritt 2 „Womit starten?“ bietet „Leer beginnen“ und
 * eine Handvoll Bausteine aus dem Katalog zum Anpassen.
 *
 * Eine Vorlage ist eine Kopie in Builder-Blöcken: was der Athlet ändert,
 * ändert nur sein Workout. Die Tempi tragen Zone, Schwelle ± oder Renntempo,
 * also rechnen sie sich aus seiner Form wie jedes andere Workout.
 *
 * Bisher nur Laufen. Rad, Kraft und Schwimmen kommen mit ihren Paketen.
 */
class WorkoutTemplates
{
    public function __construct(private WorkoutPaceResolver $resolver) {}

    /** Leer beginnen: Ein- und Auslaufen stehen schon da. */
    public static function blank(): array
    {
        return [self::warmup(600), self::cooldown(600)];
    }

    /** @return list<array{key: string, name: string, type: string, blocks: array}> */
    public static function running(): array
    {
        return [
            [
                'key' => 'schwelle_3x10', 'name' => 'Schwelle 3 × 10 min', 'type' => 'tempo_run',
                'blocks' => [
                    self::warmup(900),
                    self::repeat(3, [
                        self::work('Schwelle', 600, ['pace_mode' => 'threshold', 'threshold_offset' => 0]),
                        self::pause(180),
                    ]),
                    self::cooldown(600),
                ],
            ],
            [
                'key' => 'vo2_4x4', 'name' => 'VO2max 4 × 4 min', 'type' => 'interval',
                'blocks' => [
                    self::warmup(900),
                    self::repeat(4, [
                        self::work('Intervall', 240, ['pace_mode' => 'zone', 'pace_zone' => 5]),
                        self::pause(180),
                    ]),
                    self::cooldown(600),
                ],
            ],
            [
                'key' => 'pyramide', 'name' => 'Pyramide 1-2-3-2-1', 'type' => 'interval',
                'blocks' => [
                    self::warmup(900),
                    self::active(60), self::rest(60),
                    self::active(120), self::rest(90),
                    self::active(180), self::rest(120),
                    self::active(120), self::rest(90),
                    self::active(60),
                    self::cooldown(600),
                ],
            ],
            [
                'key' => 'fahrtspiel_8x1', 'name' => 'Fahrtspiel 8 × 1 min', 'type' => 'interval',
                'blocks' => [
                    self::warmup(900),
                    self::repeat(8, [
                        self::work('Schnell', 60, ['pace_mode' => 'zone', 'pace_zone' => 4]),
                        ['type' => 'rest', 'label' => 'Locker', 'duration_mode' => 'time', 'duration_sec' => 60, 'distance_m' => null, 'pace_mode' => 'zone', 'pace_zone' => 2],
                    ]),
                    self::cooldown(600),
                ],
            ],
            [
                'key' => 'lang_renntempo', 'name' => 'Langer Lauf mit Renntempo', 'type' => 'long_run',
                'blocks' => [
                    ['type' => 'active', 'label' => 'Locker', 'duration_mode' => 'time', 'duration_sec' => 3600, 'distance_m' => null, 'pace_mode' => 'zone', 'pace_zone' => 2],
                    ['type' => 'active', 'label' => 'Renntempo', 'duration_mode' => 'time', 'duration_sec' => 1500, 'distance_m' => null, 'pace_mode' => 'race', 'race' => 'half', 'pace_zone' => 4],
                    self::cooldown(600),
                ],
            ],
        ];
    }

    /**
     * Die Vorlagen für die Seite, mit dem Ablauf in den Tempi dieses
     * Athleten (fürs Höhenprofil) und der Dauer.
     */
    public function forProfile(?RunnerProfile $profile): array
    {
        return array_map(function (array $t) use ($profile) {
            $resolved = $this->resolver->resolve(new Workout(['type' => $t['type'], 'blocks' => $t['blocks']]), $profile);

            return $t + [
                'steps'        => $resolved['steps'],
                'duration_min' => $resolved['duration_min'],
            ];
        }, self::running());
    }

    private static function warmup(int $sec): array
    {
        return ['type' => 'warmup', 'label' => 'Aufwärmen', 'duration_mode' => 'time', 'duration_sec' => $sec, 'distance_m' => null, 'pace_mode' => 'zone', 'pace_zone' => 2, 'lap_button' => false];
    }

    private static function cooldown(int $sec): array
    {
        return ['type' => 'cooldown', 'label' => 'Auslaufen', 'duration_mode' => 'time', 'duration_sec' => $sec, 'distance_m' => null, 'pace_mode' => 'zone', 'pace_zone' => 1, 'lap_button' => false];
    }

    private static function active(int $sec): array
    {
        return ['type' => 'active', 'label' => 'Schnell', 'duration_mode' => 'time', 'duration_sec' => $sec, 'distance_m' => null, 'pace_mode' => 'zone', 'pace_zone' => 5];
    }

    private static function rest(int $sec): array
    {
        return ['type' => 'rest', 'label' => 'Pause', 'duration_mode' => 'time', 'duration_sec' => $sec, 'distance_m' => null, 'pace_zone' => 0];
    }

    private static function pause(int $sec): array
    {
        return ['type' => 'rest', 'label' => 'Pause', 'duration_mode' => 'time', 'duration_sec' => $sec, 'distance_m' => null, 'pace_zone' => 1];
    }

    private static function work(string $label, int $sec, array $tempo): array
    {
        return ['type' => 'work', 'label' => $label, 'duration_mode' => 'time', 'duration_sec' => $sec, 'distance_m' => null] + $tempo + ['pace_zone' => 4];
    }

    private static function repeat(int $n, array $steps): array
    {
        return ['type' => 'repeat', 'label' => 'Intervalle', 'repetitions' => $n, 'steps' => $steps];
    }
}
