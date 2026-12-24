<?php

namespace App\Services\Workouts;

use App\Models\RunnerProfile;
use App\Models\Workout;
use App\Services\Bike\BikeWorkoutResolver;
use App\Services\Strength\StrengthCatalog;
use App\Services\Strength\StrengthWorkoutResolver;
use App\Services\Swim\SwimWorkoutResolver;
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
 * Laufen, Rad (Paket 2), Kraft (Paket 3) und Schwimmen (Paket 4).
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
     * Rad-Vorlagen: der Rad-Katalog (Jan, 24.12.2026, Liste „Zone3
     * Rad-Bausteine“ abgenommen; die ersten sechs vom 08.12.2026). Eigene
     * Namen und Abläufe, nichts aus einer fremden Bibliothek. Blöcke in % FTP,
     * Zone oder eigener Bereich ({@see BikeWorkoutResolver}); `group` ordnet
     * sie im Wizard. `free` an einem Block = ERG aus in Zone3 Ride (Sprints,
     * Antritte).
     *
     * @return list<array{key: string, group: string, name: string, type: string, blocks: array}>
     */
    public static function cycling(): array
    {
        $type = Workout::TYPE_BIKE;

        $z    = fn (string $kind, string $label, int $sec, string $zone) => self::bikeBlock($kind, $label, $sec, ['power_mode' => 'zone', 'power_zone' => $zone]);
        $pct  = fn (string $kind, string $label, int $sec, int $low, int $high, array $more = []) => self::bikeBlock($kind, $label, $sec, ['power_mode' => 'custom', 'power_low' => $low, 'power_high' => $high] + $more);
        $rest = fn (int $sec, int $low = 50, int $high = 55) => $pct('rest', 'Pause', $sec, $low, $high);
        // ERG aus in Zone3 Ride: Sprints und Antritte fährt man frei.
        $free = ['free' => true];

        $t = fn (string $key, string $group, string $name, array $blocks) => ['key' => $key, 'group' => $group, 'name' => $name, 'type' => $type, 'blocks' => $blocks];
        $sets = function (int $sets, int $reps, array $on, array $off, int $between) use ($rest) {
            $out = [];
            for ($i = 1; $i <= $sets; $i++) {
                $out[] = self::bikeRepeat($reps, [$on, $off]);
                if ($i < $sets) {
                    $out[] = $rest($between);
                }
            }

            return $out;
        };
        $alternate = function (int $times, array $a, array $b, array $after) {
            $out = [];
            for ($i = 0; $i < $times; $i++) {
                $out[] = $a;
                $out[] = $b;
            }
            $out[] = $after;

            return $out;
        };

        $pyramid = [];
        foreach ([1, 2, 3, 4, 3, 2, 1] as $min) {
            $pyramid[] = $pct('active', "{$min} min hart", $min * 60, 112, 118);
            $pyramid[] = $rest($min * 60);
        }

        $bursts = [];
        foreach (range(1, 4) as $i) {
            $bursts[] = $pct('work', 'Tempo', 165, 80, 84);
            $bursts[] = $pct('work', 'Stoß', 15, 120, 130);
        }
        $bursts[] = $rest(240);

        return [
            // Locker und Grundlage
            $t('rad_erholung', 'Locker und Grundlage', 'Beine lockern', [self::bikeWarmup(300), $pct('active', 'Ganz ruhig', 2100, 50, 55), self::bikeCooldown(300)]),
            $t('rad_grundlage', 'Locker und Grundlage', 'Grundlage 60', [self::bikeWarmup(600), $pct('active', 'Grundlage', 2700, 65, 72), self::bikeCooldown(300)]),
            $t('rad_grundlage_90', 'Locker und Grundlage', 'Grundlage 90', [self::bikeWarmup(600), $pct('active', 'Grundlage', 4500, 65, 72), self::bikeCooldown(300)]),
            $t('rad_grundlage_wellen', 'Locker und Grundlage', 'Grundlage in Wellen', [self::bikeWarmup(600), self::bikeRepeat(6, [$pct('work', 'Ruhig', 360, 62, 66), $pct('work', 'Zügiger', 240, 72, 76)]), self::bikeCooldown(300)]),
            $t('rad_grundlage_kadenz', 'Locker und Grundlage', 'Grundlage mit Trittwechsel', [self::bikeWarmup(600), self::bikeRepeat(5, [$pct('work', 'Schnell treten', 240, 65, 70, ['cadence' => 100]), $pct('work', 'Langsam treten', 240, 65, 70, ['cadence' => 70])]), self::bikeCooldown(300)]),
            $t('rad_antritte', 'Locker und Grundlage', 'Locker mit Antritten', [self::bikeWarmup(600), self::bikeRepeat(8, [$pct('work', 'Antritt', 10, 150, 170, $free), $pct('rest', 'Locker', 290, 62, 68)]), self::bikeCooldown(300)]),

            // Tempo
            $t('rad_tempo_3x15', 'Tempo', 'Tempo 3 × 15', [self::bikeWarmup(600), self::bikeRepeat(3, [$pct('work', 'Tempo', 900, 80, 85), $rest(240)]), self::bikeCooldown(300)]),
            $t('rad_tempo_dauer', 'Tempo', 'Tempo am Stück', [self::bikeWarmup(600), $pct('active', 'Tempo', 2400, 78, 83), self::bikeCooldown(300)]),
            $t('rad_tempo_stoesse', 'Tempo', 'Tempo mit Stößen', [self::bikeWarmup(600), self::bikeRepeat(3, $bursts), self::bikeCooldown(300)]),

            // Sweet Spot
            $t('rad_sweetspot_kurz', 'Sweet Spot', 'Sweet Spot kurz', [self::bikeWarmup(600), self::bikeRepeat(4, [$z('work', 'Sweet Spot', 360, 'sweetspot'), $rest(180)]), self::bikeCooldown(300)]),
            $t('rad_sweetspot_3x12', 'Sweet Spot', 'Sweet Spot 3 × 12', [self::bikeWarmup(600), self::bikeRepeat(3, [$z('work', 'Sweet Spot', 720, 'sweetspot'), $z('rest', 'Pause', 240, 'z1')]), self::bikeCooldown(480)]),
            $t('rad_sweetspot_2x20', 'Sweet Spot', 'Sweet Spot 2 × 20', [self::bikeWarmup(600), self::bikeRepeat(2, [$pct('work', 'Sweet Spot', 1200, 88, 92), $rest(300)]), self::bikeCooldown(300)]),
            $t('rad_sweetspot_4x15', 'Sweet Spot', 'Sweet Spot lang', [self::bikeWarmup(600), self::bikeRepeat(4, [$pct('work', 'Sweet Spot', 900, 88, 92), $rest(240)]), self::bikeCooldown(300)]),
            $t('rad_sweetspot_wechsel', 'Sweet Spot', 'Sweet Spot im Wechsel', [self::bikeWarmup(600), self::bikeRepeat(4, [$pct('work', 'Sweet Spot', 300, 90, 94), $pct('work', 'Tempo', 300, 78, 82)]), self::bikeCooldown(300)]),

            // Schwelle
            $t('rad_schwelle_4x8', 'Schwelle', 'Schwelle 4 × 8', [self::bikeWarmup(900), self::bikeRepeat(4, [$pct('work', 'Schwelle', 480, 98, 102), $rest(240)]), self::bikeCooldown(600)]),
            $t('rad_schwelle_3x12', 'Schwelle', 'Schwelle 3 × 12', [self::bikeWarmup(900), self::bikeRepeat(3, [$pct('work', 'Schwelle', 720, 95, 100), $rest(300)]), self::bikeCooldown(600)]),
            $t('rad_schwelle_2x20', 'Schwelle', 'Schwelle 2 × 20', [self::bikeWarmup(900), self::bikeRepeat(2, [$pct('work', 'Schwelle', 1200, 95, 100), $z('rest', 'Pause', 300, 'z1')]), self::bikeCooldown(600)]),
            $t('rad_schwelle_sub', 'Schwelle', 'Knapp drunter 6 × 8', [self::bikeWarmup(900), self::bikeRepeat(6, [$pct('work', 'Knapp drunter', 480, 90, 94), $rest(120)]), self::bikeCooldown(600)]),
            $t('rad_schwelle_treppe', 'Schwelle', 'Schwellen-Treppe', [self::bikeWarmup(900), self::bikeRepeat(3, [$pct('work', '90 %', 240, 89, 91), $pct('work', '95 %', 240, 94, 96), $pct('work', '100 %', 240, 99, 101), $rest(300)]), self::bikeCooldown(600)]),

            // Over-Under
            $t('rad_over_under_3x9', 'Over-Under', 'Over-Under 3 × 9', [self::bikeWarmup(900), self::bikeRepeat(3, $alternate(3, $pct('work', 'Unter', 120, 88, 92), $pct('work', 'Über', 60, 105, 108), $z('rest', 'Pause', 300, 'z1'))), self::bikeCooldown(600)]),
            $t('rad_over_under_4x8', 'Over-Under', 'Over-Under 4 × 8', [self::bikeWarmup(900), self::bikeRepeat(4, $alternate(4, $pct('work', 'Unter', 60, 90, 94), $pct('work', 'Über', 60, 106, 110), $rest(240))), self::bikeCooldown(600)]),
            $t('rad_over_under_lang', 'Over-Under', 'Over-Under lang', [self::bikeWarmup(900), self::bikeRepeat(2, $alternate(4, $pct('work', 'Unter', 180, 88, 92), $pct('work', 'Über', 120, 103, 106), $rest(360))), self::bikeCooldown(600)]),

            // VO2max
            $t('rad_vo2_6x2', 'VO2max', 'VO2max 6 × 2', [self::bikeWarmup(900), self::bikeRepeat(6, [$pct('work', 'VO2max', 120, 115, 120), $rest(120)]), self::bikeCooldown(600)]),
            $t('rad_vo2_5x3', 'VO2max', 'VO2max 5 × 3', [self::bikeWarmup(900), self::bikeRepeat(5, [$pct('work', 'VO2max', 180, 112, 118), $rest(180)]), self::bikeCooldown(600)]),
            $t('rad_vo2_5x4', 'VO2max', 'VO2max 5 × 4', [self::bikeWarmup(900), self::bikeRepeat(5, [$pct('work', 'VO2max', 240, 110, 120), $z('rest', 'Pause', 240, 'z1')]), self::bikeCooldown(600)]),
            $t('rad_vo2_4x5', 'VO2max', 'VO2max 4 × 5', [self::bikeWarmup(900), self::bikeRepeat(4, [$pct('work', 'VO2max', 300, 108, 112), $rest(300)]), self::bikeCooldown(600)]),
            $t('rad_vo2_pyramide', 'VO2max', 'VO2max-Pyramide', [self::bikeWarmup(900), ...$pyramid, self::bikeCooldown(600)]),

            // Kurz und hart
            $t('rad_30_30', 'Kurz und hart', '30/30 × 10', [self::bikeWarmup(900), self::bikeRepeat(10, [$pct('work', 'An', 30, 120, 130), $pct('rest', 'Aus', 30, 50, 50)]), self::bikeCooldown(600)]),
            $t('rad_30_30_3saetze', 'Kurz und hart', '30/30 in drei Sätzen', [self::bikeWarmup(900), ...$sets(3, 8, $pct('work', 'An', 30, 120, 130), $pct('rest', 'Aus', 30, 50, 50), 300), self::bikeCooldown(600)]),
            $t('rad_40_20', 'Kurz und hart', '40/20', [self::bikeWarmup(900), ...$sets(3, 8, $pct('work', 'An', 40, 118, 125), $pct('rest', 'Aus', 20, 45, 50), 300), self::bikeCooldown(600)]),
            $t('rad_30_15', 'Kurz und hart', '30/15', [self::bikeWarmup(900), ...$sets(3, 10, $pct('work', 'An', 30, 120, 128), $pct('rest', 'Aus', 15, 45, 50), 300), self::bikeCooldown(600)]),
            $t('rad_20_10', 'Kurz und hart', '20/10', [self::bikeWarmup(900), ...$sets(2, 8, $pct('work', 'An', 20, 150, 170), $pct('rest', 'Aus', 10, 40, 50), 480), self::bikeCooldown(600)]),
            $t('rad_minuten', 'Kurz und hart', 'Minutenstöße', [self::bikeWarmup(900), self::bikeRepeat(10, [$pct('work', 'Hart', 60, 125, 135), $rest(120)]), self::bikeCooldown(600)]),

            // Sprints
            $t('rad_sprints_15', 'Sprints', 'Sprints 10 × 15 s', [self::bikeWarmup(900), self::bikeRepeat(10, [$pct('work', 'Sprint', 15, 170, 200, $free), $pct('rest', 'Locker', 165, 50, 60)]), self::bikeCooldown(600)]),
            $t('rad_sprints_30', 'Sprints', 'Sprints 6 × 30 s', [self::bikeWarmup(900), self::bikeRepeat(6, [$pct('work', 'Sprint', 30, 150, 180, $free), $rest(270)]), self::bikeCooldown(600)]),

            // Gemischt
            $t('rad_renn_mix', 'Gemischt', 'Renn-Mix', [
                self::bikeWarmup(900),
                $pct('active', 'Sweet Spot', 600, 88, 92), $rest(240),
                self::bikeRepeat(5, [$pct('work', 'Hart', 60, 120, 130), $rest(60)]),
                $rest(180), $pct('active', 'Schwelle', 600, 95, 100), $rest(240),
                self::bikeRepeat(5, [$pct('work', 'Sprint', 15, 170, 190, $free), $rest(105)]),
                self::bikeCooldown(600),
            ]),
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

    /** Leer beginnen im Becken: 200 m ein, 100 m aus. */
    public static function blankSwim(): array
    {
        return [self::swim('warmup', 200, 'easy', label: 'Einschwimmen'), self::swim('cooldown', 100, 'easy', label: 'Ausschwimmen')];
    }

    /**
     * Schwimm-Vorlagen (Jan, 08.12.2026: „passt“). Strecken in 25-m-Bahnen,
     * Tempo als Stufe ({@see SwimWorkoutResolver}).
     *
     * @return list<array{key: string, name: string, type: string, pool_length_m: int, description?: string, blocks: array}>
     */
    public static function swimming(): array
    {
        $t = Workout::TYPE_SWIM;
        $in  = fn (int $m) => self::swim('warmup', $m, 'easy', label: 'Einschwimmen');
        $out = fn (int $m, string $stroke = 'free') => self::swim('cooldown', $m, 'easy', stroke: $stroke, label: 'Ausschwimmen');

        return [
            ['key' => 'swim_grundlage', 'name' => 'Grundlage 1.500', 'type' => $t, 'pool_length_m' => 25, 'blocks' => [
                $in(300),
                self::swim('active', 300, 'easy', reps: 3, rest: 30),
                $out(300),
            ]],
            ['key' => 'swim_technik', 'name' => 'Technik 1.200', 'type' => $t, 'pool_length_m' => 25, 'blocks' => [
                $in(200),
                self::swim('active', 50, 'easy', reps: 8, rest: 20, drill: 'drill'),
                self::swim('active', 100, 'moderate', reps: 4, rest: 20, drill: 'pull', equipment: ['pull_buoy']),
                $out(200),
            ]],
            ['key' => 'swim_schwelle', 'name' => 'Schwelle 10 × 100', 'type' => $t, 'pool_length_m' => 25, 'blocks' => [
                $in(400),
                self::swim('active', 50, 'easy', reps: 4, rest: 20, drill: 'drill'),
                self::swim('active', 100, 'threshold', reps: 10, rest: 15),
                self::swim('active', 50, 'easy', reps: 4, rest: 20, drill: 'kick', equipment: ['kickboard']),
                $out(200, 'back'),
            ]],
            ['key' => 'swim_pyramide', 'name' => 'Pyramide 1.800', 'type' => $t, 'pool_length_m' => 25, 'blocks' => [
                $in(400),
                self::swim('active', 50, 'easy', reps: 4, rest: 20, drill: 'drill'),
                self::swim('active', 100, 'threshold', rest: 20),
                self::swim('active', 200, 'moderate', rest: 20),
                self::swim('active', 300, 'moderate', rest: 30),
                self::swim('active', 200, 'moderate', rest: 20),
                self::swim('active', 100, 'threshold', rest: 20),
                $out(300),
            ]],
            ['key' => 'swim_sprints', 'name' => 'Sprints 12 × 25', 'type' => $t, 'pool_length_m' => 25, 'blocks' => [
                $in(400),
                self::swim('active', 50, 'easy', reps: 4, rest: 20, drill: 'drill'),
                self::swim('active', 25, 'fast', reps: 12, rest: 30),
                self::swim('active', 200, 'moderate', rest: 30),
                $out(200),
            ]],
            ['key' => 'swim_test', 'name' => 'Tempotest 400 + 200', 'type' => $t, 'pool_length_m' => 25,
                'description' => 'Beide Strecken so schnell, wie du sie gleichmäßig halten kannst. Die Zeiten trägst du im Profil ein, daraus rechnet Zone3 dein Schwellentempo.',
                'blocks' => [
                    $in(400),
                    self::swim('active', 50, 'moderate', reps: 4, rest: 20),
                    self::swim('active', 400, 'fast', rest: 300, label: 'Test 400 m'),
                    self::swim('active', 200, 'fast', rest: 60, label: 'Test 200 m'),
                    $out(200),
                ]],
        ];
    }

    /** Schwimm-Vorlagen mit Ablauf, Metern und Dauer für diesen Athleten. */
    public function swimmingFor(?\App\Models\User $user): array
    {
        $resolver = app(SwimWorkoutResolver::class);

        return array_map(function (array $t) use ($user, $resolver) {
            $resolved = $resolver->resolve(new Workout(['type' => $t['type'], 'blocks' => $t['blocks'], 'pool_length_m' => $t['pool_length_m']]), $user);

            return $t + [
                'steps'        => $resolved['steps'],
                'duration_min' => $resolved['duration_min'],
                'distance_m'   => $resolved['distance_m'],
            ];
        }, self::swimming());
    }

    private static function swim(string $type, int $m, string $intensity, int $reps = 1, int $rest = 0, string $stroke = 'free',
        string $drill = 'full', array $equipment = [], string $label = ''): array
    {
        return [
            'type' => $type, 'label' => $label, 'repetitions' => $reps, 'distance_m' => $m, 'rest_sec' => $rest,
            'stroke' => $stroke, 'drill' => $drill, 'intensity' => $intensity, 'equipment' => $equipment,
        ];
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

    /**
     * Kraft-Vorlagen (Jan, 08.12.2026: „Ja passt so“). Je Übung der Schlüssel
     * aus dem Katalog, optional `fallback` (wenn das Equipment fehlt) und was
     * von den Vorgaben der Übung abweicht. Pause gilt für jede Übung.
     *
     * @return list<array{key: string, name: string, type: string, rest: int, items: list<array<string, mixed>>}>
     */
    public static function strength(): array
    {
        return [
            [
                'key' => 'kraft_ganzkoerper', 'name' => 'Läuferkraft Ganzkörper', 'type' => 'strength', 'rest' => 60,
                'items' => [
                    ['key' => 'goblet_squat', 'fallback' => 'squat', 'reps' => 10],
                    ['key' => 'reverse_lunge', 'reps' => 8],
                    ['key' => 'single_leg_glute_bridge', 'reps' => 10],
                    ['key' => 'single_leg_calf_raise', 'reps' => 12],
                    ['key' => 'push_up', 'reps' => 10],
                ],
            ],
            [
                'key' => 'kraft_huefte', 'name' => 'Hüfte und Po', 'type' => 'strength', 'rest' => 45,
                'items' => [
                    ['key' => 'single_leg_deadlift', 'reps' => 8],
                    ['key' => 'clamshell', 'reps' => 15],
                    ['key' => 'side_lying_hip_abduction', 'reps' => 12],
                    ['key' => 'step_up', 'reps' => 10],
                    ['key' => 'single_leg_hip_thrust', 'reps' => 10],
                ],
            ],
            [
                'key' => 'kraft_waden', 'name' => 'Waden und Füße', 'type' => 'strength', 'rest' => 30,
                'items' => [
                    ['key' => 'single_leg_calf_raise', 'reps' => 15],
                    ['key' => 'calf_raise_hold', 'seconds' => 30],
                    ['key' => 'tandem_stance', 'seconds' => 30],
                    ['key' => 'supported_single_leg_stand', 'seconds' => 30],
                ],
            ],
            [
                'key' => 'kraft_sprung', 'name' => 'Sprungkraft', 'type' => 'strength', 'rest' => 90,
                'items' => [
                    ['key' => 'jump_squat', 'reps' => 8],
                    ['key' => 'plyo_lunge', 'reps' => 6],
                    ['key' => 'box_jump', 'reps' => 6],
                    ['key' => 'high_knees', 'seconds' => 20],
                ],
            ],
            [
                'key' => 'rumpf_15', 'name' => 'Rumpf 15 min', 'type' => 'core', 'rest' => 30,
                'items' => [
                    ['key' => 'plank', 'seconds' => 45],
                    ['key' => 'side_plank', 'seconds' => 30],
                    ['key' => 'dead_bug', 'reps' => 10],
                    ['key' => 'bird_dog', 'reps' => 10],
                ],
            ],
            [
                'key' => 'mobilitaet_nach_lauf', 'name' => 'Mobilität nach dem Lauf', 'type' => 'mobility', 'rest' => 15,
                'items' => [
                    ['key' => 'hip_flexor_stretch', 'seconds' => 45],
                    ['key' => 'pigeon_stretch', 'seconds' => 45],
                    ['key' => 'calf_stretch', 'seconds' => 45],
                    ['key' => 'worlds_greatest_stretch', 'reps' => 6],
                    ['key' => 'cat_cow', 'reps' => 10],
                ],
            ],
        ];
    }

    /**
     * Die Kraft-Vorlagen in Builder-Blöcken, passend zum Equipment im Profil
     * (fehlt es, gilt `fallback`), mit Dauer, Übungen und Sätzen für die Karte.
     */
    public function strengthFor(?RunnerProfile $profile): array
    {
        $catalog = app(StrengthCatalog::class);
        $resolver = app(StrengthWorkoutResolver::class);
        $byKey = $resolver->pickable()->keyBy('key');
        $have = $catalog->available($profile?->strength_equipment ?? [], 'advanced')->pluck('key')->flip();

        return array_values(array_filter(array_map(function (array $t) use ($byKey, $have, $resolver) {
            $blocks = [];
            foreach ($t['items'] as $item) {
                $key = isset($item['fallback']) && ! $have->has($item['key']) ? $item['fallback'] : $item['key'];
                $e = $byKey->get($key);
                if (! $e) {
                    continue;
                }
                $b = StrengthWorkoutResolver::defaultsFor($e, $t['type']);
                if (isset($item['reps'])) {
                    $b = ['mode' => 'reps', 'reps' => $item['reps'], 'seconds' => null] + $b;
                }
                if (isset($item['seconds'])) {
                    $b = ['mode' => 'time', 'seconds' => $item['seconds'], 'reps' => null] + $b;
                }
                $blocks[] = ['rest' => $t['rest']] + $b;
            }
            $blocks = $resolver->normalizeBlocks($blocks, $t['type']);
            if ($blocks === []) {
                return null;
            }
            $resolved = $resolver->resolve(new Workout(['type' => $t['type'], 'blocks' => $blocks]));

            return ['key' => $t['key'], 'name' => $t['name'], 'type' => $t['type'], 'blocks' => $blocks] + [
                'duration_min' => $resolved['duration_min'],
                'exercises'    => $resolved['exercises'],
                'sets'         => $resolved['sets'],
                'items'        => $resolved['items'],
            ];
        }, self::strength())));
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
