<?php

namespace App\Services\Swim;

use App\Models\TrainingSession;
use App\Models\User;
use App\Models\Workout;
use App\Services\Coach\PlanChange;

/**
 * Ein eigenes Schwimm-Workout aus dem Builder als Einheit (Paket 4, Jan
 * 08.12.2026, Mockup „Workouts Paket 4: Schwimmen“).
 *
 * Ein Block ist ein Abschnitt in Metern: `distance_m` je Wiederholung,
 * `repetitions`, `rest_sec` nach jeder Wiederholung, Lage (`stroke`), Art
 * (`drill`: ganz, Technik, Beine, Arme), Stufe (`intensity`) und freiwillig
 * Material. Strecken gehen in Schritten der Bahn (25 oder 50 m, am Workout).
 *
 * Das Tempo steht nie als feste Zahl im Workout, sondern als Stufe, und
 * folgt dem Schwellentempo je 100 m (CSS) — wie beim Laufen die Pace der
 * Schwelle folgt. Woher die CSS kommt, sagt {@see css()}.
 *
 * Die Einheit ist Schwimmen wie über den Coach (`cross_training` + `Swim`),
 * die Strecke steht nie in `distance_km` (die Spalte zählen Wochenkilometer
 * und Widget als Laufstrecke), sondern in den Schritten.
 */
class SwimWorkoutResolver
{
    public const POOLS = [25, 50];

    /** Lagen — Schlüssel = Garmin `strokeType`-Kurzform, siehe GarminSwimBuilder. */
    public const STROKES = [
        'free'   => 'Kraul',
        'breast' => 'Brust',
        'back'   => 'Rücken',
        'fly'    => 'Delfin',
        'im'     => 'Lagen',
        'choice' => 'Wahl',
    ];

    public const DRILLS = [
        'full'  => 'Ganz',
        'drill' => 'Technik',
        'kick'  => 'Beine',
        'pull'  => 'Arme',
    ];

    public const EQUIPMENT = [
        'pull_buoy' => 'Pull-Buoy',
        'paddles'   => 'Paddles',
        'fins'      => 'Flossen',
        'kickboard' => 'Brett',
    ];

    /**
     * Stufen: Abstand zur CSS in Sekunden je 100 m, Zone für Farbe und Höhe.
     * Schwelle = CSS, Schnell darunter.
     */
    public const INTENSITIES = [
        'easy'      => ['label' => 'Locker',   'offset' => 15, 'zone' => 2],
        'moderate'  => ['label' => 'Mittel',   'offset' => 8,  'zone' => 3],
        'threshold' => ['label' => 'Schwelle', 'offset' => 0,  'zone' => 4],
        'fast'      => ['label' => 'Schnell',  'offset' => -6, 'zone' => 5],
    ];

    /**
     * Technik und Beine haben kein Tempo, sie dauern länger: Zuschlag auf
     * „Locker“ für die Schätzung der Dauer.
     */
    public const SLOW_EXTRA = ['drill' => 10, 'kick' => 25];

    /** Mittleres Schwimmtempo ohne jede Angabe (wie beim Coach, 2:30 je 100 m). */
    public const DEFAULT_CSS = PlanChange::SWIM_PACE_DEFAULT - 8;

    /**
     * Die eigenen Schwimmeinheiten liegen im Schnitt etwas langsamer als die
     * Schwelle (Ein- und Ausschwimmen, Pausen im Wasser): CSS ≈ Median − 8 s.
     */
    private const MEDIAN_TO_CSS = 8;

    private const BLOCK_TYPES = ['warmup', 'active', 'cooldown'];

    /**
     * Schwellentempo je 100 m in Sekunden mit Herkunft: im Profil eingetragen,
     * sonst aus den eigenen Schwimmeinheiten (Median, wie beim Coach), sonst
     * keins — dann gibt es keine Tempi, nur die geschätzte Dauer.
     *
     * @return array{sec: int|null, source: string|null}
     */
    public static function css(?User $user): array
    {
        $own = $user?->runnerProfile?->swim_css_sec;
        if ($own) {
            return ['sec' => (int) $own, 'source' => 'profile'];
        }

        $median = $user ? PlanChange::swimPace($user) : null;
        if ($median) {
            return ['sec' => max(60, $median - self::MEDIAN_TO_CSS), 'source' => 'swims'];
        }

        return ['sec' => null, 'source' => null];
    }

    /** CSS aus einem Test: (Zeit 400 m − Zeit 200 m) / 2, in Sekunden je 100 m. */
    public static function cssFromTest(int $sec400, int $sec200): ?int
    {
        if ($sec400 <= $sec200 || $sec200 <= 0) {
            return null;
        }
        $css = (int) round(($sec400 - $sec200) / 2);

        return $css >= 50 && $css <= 300 ? $css : null;
    }

    /** Die Tempi je Stufe für diesen Athleten — für Builder und Liste. */
    public static function choices(?User $user): array
    {
        $css = self::css($user);

        return [
            'css'    => $css['sec'],
            'source' => $css['source'],
            'paces'  => collect(self::INTENSITIES)->map(fn ($i) => $css['sec'] ? self::clock($css['sec'] + $i['offset']) : null)->all(),
        ];
    }

    /**
     * Die Schritte der Einheit mit den Tempi dieses Athleten.
     *
     * @return array{steps: list<array<string, mixed>>, duration_min: int, distance_m: int, pace_100m: string|null, zone: int|null}
     */
    public function resolve(Workout $workout, ?User $user): array
    {
        $css   = self::css($user)['sec'];
        $pool  = self::pool($workout->pool_length_m);
        $steps = [];

        foreach (self::normalizeBlocks($workout->blocks ?? [], $pool) as $block) {
            $reps = (int) $block['repetitions'];
            $steps[] = $this->step($block, $reps, $css, $pool);
            if ($block['rest_sec'] > 0) {
                $steps[] = [
                    'type'         => 'rest',
                    'label'        => 'Pause',
                    'duration_min' => self::minutes($block['rest_sec']),
                    'zone'         => 1,
                    'repetitions'  => $reps > 1 ? $reps : null,
                    'swim'         => true,
                ];
            }
        }

        $meters = (int) array_sum(array_map(
            fn ($s) => (int) ($s['distance_m'] ?? 0) * ($s['repetitions'] ?? 1),
            $steps,
        ));
        $seconds = array_sum(array_map(
            fn ($s) => (float) $s['duration_min'] * 60 * ($s['repetitions'] ?? 1),
            $steps,
        ));
        $main = collect($steps)->where('type', 'work')->filter(fn ($s) => $s['pace_100m'] ?? null)->sortByDesc('zone')->first();

        return [
            'steps'        => $steps,
            'duration_min' => (int) round($seconds / 60),
            'distance_m'   => $meters,
            'pace_100m'    => $main['pace_100m'] ?? null,
            'zone'         => collect($steps)->where('type', 'work')->max('zone') ?: (collect($steps)->max('zone') ?: null),
        ];
    }

    /** Die Einheit mit dem Workout füllen — Schwimmen wie über den Coach. */
    public function fill(TrainingSession $session, Workout $workout, User $user): array
    {
        $resolved = $this->resolve($workout, $user);
        $zone     = (int) ($resolved['zone'] ?? 2);

        return [
            'type'         => 'cross_training',
            'sport_type'   => 'Swim',
            'duration_min' => $resolved['duration_min'] ?: ($workout->estimated_duration_min ?: $session->duration_min),
            'distance_km'  => null,
            'pace_target'  => null,
            'zone'         => null,
            'steps'        => $resolved['steps'],
            'exercises'    => null,
            'intensity'    => match (true) {
                $zone >= 4  => 'high',
                $zone === 3 => 'medium',
                default     => 'low',
            },
        ];
    }

    /**
     * Ein Abschnitt in der Form der übrigen Schritte. `distance_m` je
     * Wiederholung, `duration_min` geschätzt aus dem Tempo; `pace_100m` nur
     * für ganze Lage (Technik und Beine haben kein Tempo). `swim` sagt der
     * Anzeige, dass Meter und Tempo je 100 m gelten.
     *
     * @param  array<string, mixed>  $b
     * @return array<string, mixed>
     */
    private function step(array $b, int $reps, ?int $css, int $pool): array
    {
        $type = match ($b['type']) {
            'warmup'   => 'warmup',
            'cooldown' => 'cooldown',
            default    => 'work',
        };
        $intensity = self::INTENSITIES[$b['intensity']];
        $paced     = in_array($b['drill'], ['full', 'pull'], true);
        $estimate  = ($css ?? self::DEFAULT_CSS) + $intensity['offset'] + (self::SLOW_EXTRA[$b['drill']] ?? 0);

        return [
            'type'         => $type,
            'label'        => $b['label'] ?: self::describe($b),
            'detail'       => self::describe($b),
            'distance_m'   => $b['distance_m'],
            'duration_min' => self::minutes((int) round($b['distance_m'] / 100 * $estimate)),
            'pace_target'  => null,
            'pace_100m'    => $css && $paced ? self::clock($css + $intensity['offset']) : null,
            'intensity'    => $b['intensity'],
            'zone'         => $intensity['zone'],
            'repetitions'  => $reps > 1 ? $reps : null,
            'stroke'       => $b['stroke'],
            'drill'        => $b['drill'],
            'equipment'    => $b['equipment'],
            'pool_m'       => $pool,
            'swim'         => true,
        ];
    }

    /** „Kraul · Technik · Pull-Buoy“ — was die Uhr und die Liste nennen. */
    public static function describe(array $b): string
    {
        return implode(' · ', array_filter([
            self::STROKES[$b['stroke'] ?? 'free'] ?? 'Kraul',
            ($b['drill'] ?? 'full') !== 'full' ? self::DRILLS[$b['drill']] : null,
            self::INTENSITIES[$b['intensity'] ?? 'easy']['label'] ?? null,
            ...array_map(fn ($e) => self::EQUIPMENT[$e] ?? null, $b['equipment'] ?? []),
        ]));
    }

    /**
     * Blöcke aufräumen, bevor ein Workout gespeichert wird: nur bekannte
     * Werte, Strecke in Bahnlängen, Pause in 5-s-Schritten.
     *
     * @param  array<int, mixed>  $blocks
     * @return list<array<string, mixed>>
     */
    public static function normalizeBlocks(array $blocks, int $pool = 25): array
    {
        $pool = self::pool($pool);
        $out  = [];

        foreach (array_slice($blocks, 0, 30) as $raw) {
            if (! is_array($raw)) {
                continue;
            }
            $type = in_array($raw['type'] ?? null, self::BLOCK_TYPES, true) ? $raw['type'] : 'active';
            $meters = (int) round((float) ($raw['distance_m'] ?? 100) / $pool) * $pool;

            $block = [
                'type'        => $type,
                'label'       => mb_substr(trim((string) ($raw['label'] ?? '')), 0, 60),
                'repetitions' => max(1, min(40, (int) ($raw['repetitions'] ?? 1))),
                'distance_m'  => max($pool, min(5000, $meters)),
                'rest_sec'    => (int) (round(max(0, min(600, (int) ($raw['rest_sec'] ?? 0))) / 5) * 5),
                'stroke'      => isset(self::STROKES[$raw['stroke'] ?? '']) ? $raw['stroke'] : 'free',
                'drill'       => isset(self::DRILLS[$raw['drill'] ?? '']) ? $raw['drill'] : 'full',
                'intensity'   => isset(self::INTENSITIES[$raw['intensity'] ?? '']) ? $raw['intensity'] : 'easy',
                'equipment'   => array_values(array_unique(array_filter(
                    is_array($raw['equipment'] ?? null) ? $raw['equipment'] : [],
                    fn ($e) => is_string($e) && isset(self::EQUIPMENT[$e]),
                ))),
            ];
            if (isset($raw['_id'])) {
                $block['_id'] = $raw['_id'];
            }
            $out[] = $block;
        }

        return $out;
    }

    /** Meter und geschätzte Sekunden für die Liste. */
    public function estimate(array $blocks, int $pool, ?User $user): array
    {
        $w = new Workout(['blocks' => $blocks, 'type' => Workout::TYPE_SWIM, 'pool_length_m' => $pool]);
        $r = $this->resolve($w, $user);

        return [$r['distance_m'], $r['duration_min'] * 60];
    }

    /**
     * Neues Schwellentempo im Profil: geplante Schwimmeinheiten ab heute aus
     * einem Workout neu rechnen. Die Verbindung zum Workout bleibt.
     */
    public static function refreshPaces(User $user): int
    {
        $count = 0;
        $self  = app(self::class);

        TrainingSession::currentFor($user)
            ->where('status', 'planned')
            ->whereDate('planned_date', '>=', today())
            ->where('sport_type', 'Swim')
            ->whereNotNull('workout_id')
            ->with('workout')
            ->get()
            ->each(function (TrainingSession $s) use ($user, $self, &$count) {
                if (! $s->workout?->isSwim()) {
                    return;
                }
                $fill = $self->fill($s, $s->workout, $user);
                if ($fill['steps'] !== $s->steps || (int) $fill['duration_min'] !== (int) $s->duration_min) {
                    $s->fromWorkout = true;
                    $s->steps = $fill['steps'];
                    $s->duration_min = $fill['duration_min'];
                    $s->save();
                    $count++;
                }
            });

        return $count;
    }

    public static function pool(mixed $pool): int
    {
        return in_array((int) $pool, self::POOLS, true) ? (int) $pool : 25;
    }

    public static function clock(int $sec): string
    {
        $sec = max(0, $sec);

        return intdiv($sec, 60) . ':' . str_pad((string) ($sec % 60), 2, '0', STR_PAD_LEFT);
    }

    private static function minutes(int $seconds): int|float
    {
        $seconds = max(1, $seconds);

        return $seconds % 60 === 0 ? intdiv($seconds, 60) : round($seconds / 60, 4);
    }
}
