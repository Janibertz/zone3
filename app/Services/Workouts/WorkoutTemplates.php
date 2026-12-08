<?php

namespace App\Services\Workouts;

use App\Models\RunnerProfile;
use App\Models\Workout;
use App\Services\Bike\BikeWorkoutResolver;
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
 * Laufen und Rad (Paket 2). Kraft und Schwimmen kommen mit ihren Paketen.
 */
class WorkoutTemplates
{
    public function __construct(private WorkoutPaceResolver $resolver) {}

    /** Leer beginnen: Ein- und Auslaufen stehen schon da. */
    public static function blank(): array
    {
        return [self::warmup(600), self::cooldown(600)];
    }

    /** Leer beginnen auf dem Rad: Ein- und Ausfahren als Rampe. */
    public static function blankBike(): array
    {
        return [self::bikeWarmup(600), self::bikeCooldown(300)];
    }

    /**
     * Rad-Vorlagen (Jan, 08.12.2026: „jA“ zur Auswahl im Mockup). Blöcke in
     * % FTP, Zone oder eigener Bereich ({@see BikeWorkoutResolver}).
     *
     * @return list<array{key: string, name: string, type: string, blocks: array}>
     */
    public static function cycling(): array
    {
        $type = Workout::TYPE_BIKE;
        $overUnder = [];
        foreach (range(1, 3) as $i) {
            $overUnder[] = self::bikeBlock('work', 'Unter', 120, ['power_mode' => 'custom', 'power_low' => 88, 'power_high' => 92]);
            $overUnder[] = self::bikeBlock('work', 'Über', 60, ['power_mode' => 'custom', 'power_low' => 105, 'power_high' => 108]);
        }
        $overUnder[] = self::bikeBlock('rest', 'Pause', 300, ['power_mode' => 'zone', 'power_zone' => 'z1']);

        return [
            [
                'key' => 'rad_grundlage', 'name' => 'Grundlage 60 min', 'type' => $type,
                'blocks' => [
                    self::bikeWarmup(600),
                    self::bikeBlock('active', 'Grundlage', 2700, ['power_mode' => 'zone', 'power_zone' => 'z2']),
                    self::bikeCooldown(300),
                ],
            ],
            [
                'key' => 'rad_sweetspot_3x12', 'name' => 'Sweet Spot 3 × 12', 'type' => $type,
                'blocks' => [
                    self::bikeWarmup(600),
                    self::bikeRepeat(3, [
                        self::bikeBlock('work', 'Sweet Spot', 720, ['power_mode' => 'zone', 'power_zone' => 'sweetspot']),
                        self::bikeBlock('rest', 'Pause', 240, ['power_mode' => 'zone', 'power_zone' => 'z1']),
                    ]),
                    self::bikeCooldown(480),
                ],
            ],
            [
                'key' => 'rad_schwelle_2x20', 'name' => 'Schwelle 2 × 20', 'type' => $type,
                'blocks' => [
                    self::bikeWarmup(900),
                    self::bikeRepeat(2, [
                        self::bikeBlock('work', 'Schwelle', 1200, ['power_mode' => 'custom', 'power_low' => 95, 'power_high' => 100]),
                        self::bikeBlock('rest', 'Pause', 300, ['power_mode' => 'zone', 'power_zone' => 'z1']),
                    ]),
                    self::bikeCooldown(600),
                ],
            ],
            [
                'key' => 'rad_vo2_5x4', 'name' => 'VO2max 5 × 4', 'type' => $type,
                'blocks' => [
                    self::bikeWarmup(900),
                    self::bikeRepeat(5, [
                        self::bikeBlock('work', 'VO2max', 240, ['power_mode' => 'custom', 'power_low' => 110, 'power_high' => 120]),
                        self::bikeBlock('rest', 'Pause', 240, ['power_mode' => 'zone', 'power_zone' => 'z1']),
                    ]),
                    self::bikeCooldown(600),
                ],
            ],
            [
                'key' => 'rad_over_under_3x9', 'name' => 'Over-Under 3 × 9', 'type' => $type,
                'blocks' => [
                    self::bikeWarmup(900),
                    self::bikeRepeat(3, $overUnder),
                    self::bikeCooldown(600),
                ],
            ],
            [
                'key' => 'rad_30_30', 'name' => '30/30 × 10', 'type' => $type,
                'blocks' => [
                    self::bikeWarmup(900),
                    self::bikeRepeat(10, [
                        self::bikeBlock('work', 'An', 30, ['power_mode' => 'custom', 'power_low' => 120, 'power_high' => 130]),
                        self::bikeBlock('rest', 'Aus', 30, ['power_mode' => 'custom', 'power_low' => 50, 'power_high' => 50]),
                    ]),
                    self::bikeCooldown(600),
                ],
            ],
        ];
    }

    /**
     * Rad-Vorlagen für die Seite, mit Ablauf (Profil), Dauer und IF bei
     * der FTP dieses Athleten.
     */
    public function cyclingFor(?RunnerProfile $profile): array
    {
        $resolver = app(BikeWorkoutResolver::class);

        return array_map(function (array $t) use ($profile, $resolver) {
            $resolved = $resolver->resolve(new Workout(['type' => $t['type'], 'blocks' => $t['blocks']]), $profile?->ftp);

            return $t + [
                'steps'        => $resolved['steps'],
                'duration_min' => $resolved['duration_min'],
                'if'           => $resolved['if'],
                'tss'          => $resolved['tss'],
            ];
        }, self::cycling());
    }

    private static function bikeWarmup(int $sec): array
    {
        return self::bikeBlock('warmup', 'Einfahren', $sec, ['power_mode' => 'custom', 'power_low' => 50, 'power_high' => 65]);
    }

    private static function bikeCooldown(int $sec): array
    {
        return self::bikeBlock('cooldown', 'Ausfahren', $sec, ['power_mode' => 'custom', 'power_low' => 65, 'power_high' => 45]);
    }

    private static function bikeBlock(string $type, string $label, int $sec, array $power): array
    {
        return ['type' => $type, 'label' => $label, 'duration_mode' => 'time', 'duration_sec' => $sec, 'distance_m' => null] + $power;
    }

    private static function bikeRepeat(int $n, array $steps): array
    {
        return ['type' => 'repeat', 'label' => 'Intervalle', 'repetitions' => $n, 'steps' => $steps];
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
