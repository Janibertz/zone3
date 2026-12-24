<?php

namespace App\Services\Bike;

use App\Models\TrainingSession;
use App\Models\User;
use App\Models\Workout;
use App\Services\Run\WorkoutExecution;

/**
 * Ein eigenes Rad-Workout aus dem Builder als Einheit (Paket 2, Jan
 * 08.12.2026, Mockup „Workouts Paket 2: Rad“).
 *
 * Die Blöcke tragen % FTP, nie feste Watt (Jan: Prozente wachsen mit einer
 * neuen FTP mit, wie die Schwelle beim Laufen). Die Schritte haben dieselbe
 * Form wie die Radeinheiten aus dem Plan ({@see BikeWorkouts}): `power_low`
 * / `power_high` als Anteil der FTP, `watts` mit FTP. Damit greifen
 * `.zwo`, intervals.icu (Zwift) und ROUVY ohne eigenen Weg
 * ({@see TrainingSession::hasBikeSteps()}).
 *
 * Ein Block wählt eine Zone (`power_mode = zone`, `power_zone`) oder einen
 * eigenen Bereich (`custom`, `power_low` / `power_high` in Prozent). Ein-
 * und Ausfahren sind Rampen (low → high). Dauer nur in Zeit. Trittfrequenz
 * freiwillig, sie geht in die `.zwo`.
 */
class BikeWorkoutResolver
{
    /**
     * Leistungszonen nach Coggan, in % FTP. `zone` = Farbe und Höhe im
     * Höhenprofil (1–5 wie beim Laufen).
     */
    public const ZONES = [
        'z1'        => ['label' => 'Erholung',   'short' => 'Z1',         'low' => 45,  'high' => 55,  'zone' => 1],
        'z2'        => ['label' => 'Grundlage',  'short' => 'Z2',         'low' => 56,  'high' => 75,  'zone' => 2],
        'z3'        => ['label' => 'Tempo',      'short' => 'Z3',         'low' => 76,  'high' => 90,  'zone' => 3],
        'sweetspot' => ['label' => 'Sweet Spot', 'short' => 'Sweet Spot', 'low' => 88,  'high' => 93,  'zone' => 4],
        'z4'        => ['label' => 'Schwelle',   'short' => 'Z4',         'low' => 91,  'high' => 105, 'zone' => 4],
        'z5'        => ['label' => 'VO2max',     'short' => 'Z5',         'low' => 106, 'high' => 120, 'zone' => 5],
        'z6'        => ['label' => 'Anaerob',    'short' => 'Z6',         'low' => 121, 'high' => 150, 'zone' => 5],
    ];

    public const PCT_MIN = 30;
    public const PCT_MAX = 200;
    public const CADENCE_MIN = 40;
    public const CADENCE_MAX = 140;

    private const BLOCK_TYPES = ['warmup', 'active', 'repeat', 'cooldown', 'rest'];

    /**
     * Die Schritte der Einheit, mit Watt aus der FTP (ohne FTP nur Prozent).
     *
     * @return array{steps: list<array<string, mixed>>, duration_min: int, if: float|null, tss: int|null, zone: int|null}
     */
    public function resolve(Workout $workout, ?int $ftp): array
    {
        $steps = [];

        foreach (self::normalizeBlocks($workout->blocks ?? []) as $block) {
            if ($block['type'] === 'repeat') {
                $reps = (int) $block['repetitions'];
                foreach ($block['steps'] as $inner) {
                    $steps[] = $this->step($inner, $reps, $ftp);
                }

                continue;
            }

            $steps[] = $this->step($block, 1, $ftp);
        }

        $load = self::load($steps);

        return [
            'steps'        => $steps,
            'duration_min' => (int) round(array_sum(array_map(fn ($s) => $s['duration_min'] * ($s['repetitions'] ?? 1), $steps))),
            'if'           => $load['if'],
            'tss'          => $load['tss'],
            'zone'         => collect($steps)->where('type', 'work')->max('zone') ?: (collect($steps)->max('zone') ?: null),
        ];
    }

    /** Die Einheit mit dem Workout füllen — Rad, wie eine Radeinheit aus dem Plan. */
    public function fill(TrainingSession $session, Workout $workout, User $user): array
    {
        $resolved = $this->resolve($workout, $user->runnerProfile?->ftp);
        $zone     = (int) ($resolved['zone'] ?? 2);

        return [
            'type'         => 'cross_training',
            'sport_type'   => 'VirtualRide',
            'duration_min' => $resolved['duration_min'] ?: ($workout->estimated_duration_min ?: $session->duration_min),
            'distance_km'  => null,
            'pace_target'  => null,
            'zone'         => null,
            'steps'        => $resolved['steps'],
            'intensity'    => match (true) {
                $zone >= 4 => 'high',
                $zone === 3 => 'medium',
                default     => 'low',
            },
        ];
    }

    /**
     * Ein Abschnitt in der Form der Plan-Radeinheiten.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function step(array $raw, int $reps, ?int $ftp): array
    {
        [$low, $high] = self::range($raw);
        $type = match ($raw['type']) {
            'warmup'           => 'warmup',
            'cooldown'         => 'cooldown',
            'rest', 'recovery' => 'rest',
            default            => 'work',
        };

        $step = [
            'type'         => $type,
            'label'        => $raw['label'] ?: self::defaultLabel($type),
            'duration_min' => self::minutes((int) $raw['duration_sec']),
            'power_low'    => round($low / 100, 2),
            'power_high'   => round($high / 100, 2),
            'pace_target'  => null,
            'zone'         => self::zoneFor(($low + $high) / 2),
            'repetitions'  => $reps > 1 ? $reps : null,
            'watts'        => $ftp ? self::watts($low, $high, $ftp) : null,
        ];

        if (! empty($raw['cadence'])) {
            $step['cadence'] = (int) $raw['cadence'];
        }

        // ERG aus in Zone3 Ride: Sprints und Antritte fährt man frei.
        if (! empty($raw['free'])) {
            $step['free'] = true;
        }

        return $step;
    }

    /**
     * Prozentbereich eines Blocks: Zone oder eigener Bereich. Rampen behalten
     * ihre Richtung (Ausfahren 65 → 45).
     *
     * @param  array<string, mixed>  $raw
     * @return array{0: int, 1: int}
     */
    public static function range(array $raw): array
    {
        if (($raw['power_mode'] ?? 'zone') === 'zone' && isset(self::ZONES[$raw['power_zone'] ?? ''])) {
            $z = self::ZONES[$raw['power_zone']];

            return [$z['low'], $z['high']];
        }

        $low  = self::pct($raw['power_low'] ?? 65);
        $high = self::pct($raw['power_high'] ?? $low);

        return [$low, $high];
    }

    /** Zone 1–5 aus der Mitte des Bereichs — Farbe und Höhe im Profil. */
    public static function zoneFor(float $pct): int
    {
        return match (true) {
            $pct <= 55  => 1,
            $pct <= 75  => 2,
            $pct <= 87  => 3,
            $pct <= 105 => 4,
            default     => 5,
        };
    }

    /** „225–240 W“ (Bereich immer aufsteigend, wie bei den Plan-Radeinheiten). */
    public static function watts(int $low, int $high, int $ftp): string
    {
        $lo = (int) round($low / 100 * $ftp);
        $hi = (int) round($high / 100 * $ftp);

        return $lo === $hi ? "{$lo} W" : min($lo, $hi) . '–' . max($lo, $hi) . ' W';
    }

    /**
     * Intensität und Belastung wie bei geplanten Fahrten üblich: NP aus den
     * Abschnitten (vierte Potenz der Bereichsmitte), IF = NP / FTP,
     * TSS = Stunden × IF² × 100. Unabhängig von der FTP, weil alles in % steht.
     *
     * @param  list<array<string, mixed>>  $steps
     * @return array{if: float|null, tss: int|null}
     */
    public static function load(array $steps): array
    {
        $seconds = 0.0;
        $fourth  = 0.0;

        foreach (WorkoutExecution::unfold($steps) as $s) {
            if (! isset($s['power_low'])) {
                continue;
            }
            $t   = (float) ($s['duration_min'] ?? 0) * 60;
            $mid = ((float) $s['power_low'] + (float) ($s['power_high'] ?? $s['power_low'])) / 2;
            $seconds += $t;
            $fourth  += $t * $mid ** 4;
        }

        if ($seconds <= 0) {
            return ['if' => null, 'tss' => null];
        }

        $if = ($fourth / $seconds) ** 0.25;

        return ['if' => round($if, 2), 'tss' => (int) round($seconds / 3600 * $if ** 2 * 100)];
    }

    /**
     * Rad-Blöcke aufräumen, bevor ein Workout gespeichert wird: nur bekannte
     * Arten, Zeit statt Strecke, Prozent und Trittfrequenz im Spielraum.
     *
     * @param  array<int, mixed>  $blocks
     * @return list<array<string, mixed>>
     */
    public static function normalizeBlocks(array $blocks): array
    {
        $out = [];

        foreach ($blocks as $block) {
            if (! is_array($block) || ! in_array($block['type'] ?? null, self::BLOCK_TYPES, true)) {
                continue;
            }

            if ($block['type'] === 'repeat') {
                $steps = array_values(array_filter(array_map(
                    fn ($s) => is_array($s) ? self::item($s, ($s['type'] ?? null) === 'rest' ? 'rest' : 'work') : null,
                    is_array($block['steps'] ?? null) ? $block['steps'] : [],
                )));
                if (! $steps) {
                    continue;
                }
                $out[] = [
                    'type'        => 'repeat',
                    'label'       => self::label($block['label'] ?? 'Intervalle'),
                    'repetitions' => max(1, min(30, (int) ($block['repetitions'] ?? 1))),
                    'steps'       => $steps,
                ];

                continue;
            }

            $out[] = self::item($block, $block['type']);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private static function item(array $raw, string $type): array
    {
        $item = [
            'type'          => $type,
            'label'         => self::label($raw['label'] ?? ''),
            'duration_mode' => 'time',
            'duration_sec'  => max(5, min(18000, (int) ($raw['duration_sec'] ?? 600))),
            'distance_m'    => null,
        ];

        if (($raw['power_mode'] ?? 'zone') === 'zone' && isset(self::ZONES[$raw['power_zone'] ?? ''])) {
            $item['power_mode'] = 'zone';
            $item['power_zone'] = $raw['power_zone'];
        } else {
            $low  = self::pct($raw['power_low'] ?? 65);
            $item['power_mode'] = 'custom';
            $item['power_low']  = $low;
            $item['power_high'] = self::pct($raw['power_high'] ?? $low);
        }

        $cadence = (int) ($raw['cadence'] ?? 0);
        if ($cadence > 0) {
            $item['cadence'] = max(self::CADENCE_MIN, min(self::CADENCE_MAX, $cadence));
        }

        if (! empty($raw['free'])) {
            $item['free'] = true;
        }

        if (isset($raw['_id'])) {
            $item['_id'] = $raw['_id'];
        }

        return $item;
    }

    /**
     * Neue FTP im Profil: die Watt neben den Prozenten in geplanten
     * Radeinheiten ab heute nachziehen (Plan, Coach, Builder). Die Prozente
     * bleiben — Zwift und ROUVY rechnen ohnehin mit ihrer eigenen FTP.
     *
     * @return int  Zahl der geänderten Einheiten
     */
    public static function refreshWatts(User $user, ?int $ftp): int
    {
        $count = 0;

        TrainingSession::currentFor($user)
            ->where('status', 'planned')
            ->whereDate('planned_date', '>=', today())
            ->whereIn('sport_type', [...TrainingSession::BIKE_SPORTS, 'Brick'])
            ->get()
            ->filter(fn (TrainingSession $s) => $s->hasBikeSteps() || $s->sport_type === 'Brick')
            ->each(function (TrainingSession $s) use ($ftp, &$count) {
                $steps = array_map(function (array $step) use ($ftp) {
                    if (! isset($step['power_low'])) {
                        return $step; // Laufteil der Koppel
                    }
                    $step['watts'] = $ftp
                        ? self::watts((int) round($step['power_low'] * 100), (int) round(($step['power_high'] ?? $step['power_low']) * 100), $ftp)
                        : null;
                    if ($ftp) {
                        // Mit FTP gelten die Watt; der Puls war nur der Rückfall (Triathlon).
                        unset($step['hr_low'], $step['hr_high']);
                    }

                    return $step;
                }, $s->steps);

                if ($steps !== $s->steps) {
                    $s->fromWorkout = true; // nur die Watt, die Verbindung zum Workout bleibt
                    $s->steps = $steps;
                    if ($ftp && $s->description) {
                        $s->description = trim(str_replace(\App\Services\Triathlon\TriathlonWorkouts::HR_SENTENCE, '', $s->description));
                    }
                    $s->save();
                    $count++;
                }
            });

        return $count;
    }

    private static function pct(mixed $value): int
    {
        return max(self::PCT_MIN, min(self::PCT_MAX, (int) round((float) $value)));
    }

    private static function label(mixed $value): string
    {
        return mb_substr(trim((string) $value), 0, 60);
    }

    private static function defaultLabel(string $type): string
    {
        return match ($type) {
            'warmup'   => 'Einfahren',
            'cooldown' => 'Ausfahren',
            'rest'     => 'Pause',
            default    => 'Belastung',
        };
    }

    private static function minutes(int $seconds): int|float
    {
        $seconds = max(1, $seconds);

        return $seconds % 60 === 0 ? intdiv($seconds, 60) : round($seconds / 60, 4);
    }
}
