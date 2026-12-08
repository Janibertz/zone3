<?php

namespace App\Services\Strength;

use App\Models\StrengthExercise;
use App\Models\TrainingSession;
use App\Models\User;
use App\Models\Workout;
use Illuminate\Support\Collection;

/**
 * Ein eigenes Kraft-Workout aus dem Builder als Einheit (Paket 3, Jan
 * 08.12.2026, Mockup „Workouts Paket 3: Kraft“).
 *
 * Ein Kraft-Workout ist eine Liste von Übungen aus dem Katalog. Seine Art
 * ist die der Einheit: Kraft, Rumpf oder Mobilität (`Workout.type`). Ein
 * Block ist eine Übung:
 *
 *   {key, sets, mode: reps|time, reps, seconds, per_side, weight_kg, rest}
 *
 * Durchsuchbar sind alle Übungen von RepDB, nicht nur die für Läufer aktiven
 * (Jan: „desto mehr man suchen kann desto besser“). Die Einheit bekommt die
 * Übungen in derselben Form wie die Plan-Kraft (`{key, name, sets, reps,
 * load, note}`), dazu `rest` je Übung — die nehmen das geführte Training
 * und die Garmin-Uhr statt der festen Pause je Art. Der Reihe nach, Satz
 * für Satz; einen Zirkel gibt es nicht (Jan: „erstmal Satz für Satz“).
 */
class StrengthWorkoutResolver
{
    public const KINDS = ['strength', 'core', 'mobility'];

    /** Pause, mit der eine Übung startet — dieselbe wie bisher fest je Art. */
    public const REST = ['strength' => 60, 'core' => 30, 'mobility' => 15];

    public const MAX_EXERCISES = 20;
    public const SETS_MAX = 10;
    public const REPS_MAX = 100;
    public const SECONDS_MIN = 5;
    public const SECONDS_MAX = 600;
    public const REST_MAX = 600;
    public const WEIGHT_MAX = 300;

    /** Geschätzte Zeit je Wiederholung und Wechsel zur nächsten Übung. */
    private const SEC_PER_REP = 3;
    private const SEC_CHANGE = 20;

    public function __construct(private readonly StrengthCatalog $catalog) {}

    /** Übungen, die ein Workout enthalten darf: alle aus RepDB, dazu die aktiven. */
    public function pickable(): Collection
    {
        return $this->catalog->all()
            ->filter(fn (StrengthExercise $e) => $e->repdb_id || $e->active)
            ->values();
    }

    /**
     * Blöcke prüfen und aufräumen. Unbekannte Übungen fallen weg, Zahlen
     * werden in ihre Grenzen gesetzt.
     *
     * @return list<array<string, mixed>>
     */
    public function normalizeBlocks(mixed $blocks, string $kind): array
    {
        $byKey = $this->pickable()->keyBy('key');
        $restDefault = self::REST[$kind] ?? 60;
        $out = [];

        foreach (is_array($blocks) ? $blocks : [] as $b) {
            if (! is_array($b) || count($out) >= self::MAX_EXERCISES) {
                continue;
            }
            $e = $byKey->get((string) ($b['key'] ?? ''));
            if (! $e) {
                continue;
            }

            $mode = ($b['mode'] ?? null) === 'time' ? 'time' : 'reps';
            $weight = isset($b['weight_kg']) && $b['weight_kg'] !== '' && $b['weight_kg'] !== null
                ? round(max(0, min(self::WEIGHT_MAX, (float) str_replace(',', '.', (string) $b['weight_kg']))), 1)
                : null;

            $out[] = [
                'key'       => $e->key,
                'sets'      => self::clamp($b['sets'] ?? 3, 1, self::SETS_MAX),
                'mode'      => $mode,
                'reps'      => $mode === 'reps' ? self::clamp($b['reps'] ?? 10, 1, self::REPS_MAX) : null,
                'seconds'   => $mode === 'time' ? self::clamp($b['seconds'] ?? 30, self::SECONDS_MIN, self::SECONDS_MAX) : null,
                'per_side'  => (bool) ($b['per_side'] ?? false),
                'weight_kg' => $weight > 0 ? $weight : null,
                'rest'      => self::clamp($b['rest'] ?? $restDefault, 0, self::REST_MAX),
            ];
        }

        return $out;
    }

    /**
     * Die Übungen für die Einheit, in der Form der Plan-Kraft.
     *
     * @return list<array<string, mixed>>
     */
    public function entries(Workout $workout): array
    {
        $byKey = $this->catalog->all()->keyBy('key');

        return array_values(array_filter(array_map(function (array $b) use ($byKey) {
            $e = $byKey->get($b['key']);
            if (! $e) {
                return null;
            }

            return [
                'key'  => $e->key,
                'name' => $e->name,
                'sets' => $b['sets'],
                'reps' => self::repsLabel($b),
                'load' => $b['weight_kg'] ? self::kg($b['weight_kg']).' kg' : null,
                'note' => null,
                'rest' => $b['rest'],
            ];
        }, $this->normalizeBlocks($workout->blocks ?? [], $workout->type))));
    }

    /**
     * Dauer, Zahl der Übungen und Sätze, und die Übungen zum Anzeigen
     * (Liste, Tauschen, Vorlagen).
     *
     * @return array{duration_min: int, exercises: int, sets: int, items: list<array<string, mixed>>, steps: null, if: null, tss: null, distance_km: null, pace_target: null}
     */
    public function resolve(Workout $workout): array
    {
        $blocks = $this->normalizeBlocks($workout->blocks ?? [], $workout->type);
        $byKey = $this->catalog->all()->keyBy('key');

        return [
            'duration_min' => self::durationMin($blocks),
            'exercises'    => count($blocks),
            'sets'         => array_sum(array_column($blocks, 'sets')),
            'items'        => array_values(array_map(fn (array $b) => [
                'key'       => $b['key'],
                'name'      => $byKey->get($b['key'])?->name ?? $b['key'],
                'image_url' => $byKey->get($b['key'])?->images()['start'],
                'label'     => $b['sets'].' × '.self::repsLabel($b),
            ], $blocks)),
            'steps'        => null,
            'if'           => null,
            'tss'          => null,
            'distance_km'  => null,
            'pace_target'  => null,
        ];
    }

    /** Die Einheit mit dem Workout füllen (ohne Speichern, ohne Pin — das macht `WorkoutSessions`). */
    public function fill(TrainingSession $session, Workout $workout, User $user): array
    {
        $blocks = $this->normalizeBlocks($workout->blocks ?? [], $workout->type);

        return [
            'type'         => $workout->type,
            'sport_type'   => null,
            'duration_min' => self::durationMin($blocks) ?: ($workout->estimated_duration_min ?: 30),
            'distance_km'  => null,
            'pace_target'  => null,
            'zone'         => null,
            'steps'        => null,
            'intensity'    => $workout->type === 'strength' ? 'medium' : 'low',
            'exercises'    => $this->entries($workout) ?: null,
        ];
    }

    /**
     * Geschätzte Dauer: je Satz die Arbeit (Wiederholungen × 3 s bzw. die
     * Sekunden, einseitig doppelt), die Pause nach jedem Satz außer dem
     * letzten des Workouts, und ein Wechsel je Übung.
     */
    public static function durationSec(array $blocks): int
    {
        $total = 0;
        $last = array_key_last($blocks);
        foreach ($blocks as $i => $b) {
            $work = $b['mode'] === 'time' ? (int) $b['seconds'] : (int) $b['reps'] * self::SEC_PER_REP;
            $work *= $b['per_side'] ? 2 : 1;
            $sets = (int) $b['sets'];
            $rests = $i === $last ? $sets - 1 : $sets;
            $total += $sets * $work + $rests * (int) $b['rest'] + self::SEC_CHANGE;
        }

        return $total;
    }

    public static function durationMin(array $blocks): int
    {
        $sec = self::durationSec($blocks);

        return $sec > 0 ? (int) ceil($sec / 60) : 0;
    }

    /** „10“, „8 je Seite“, „30 s“, „30 s je Seite“. */
    public static function repsLabel(array $b): string
    {
        $amount = $b['mode'] === 'time' ? $b['seconds'].' s' : (string) $b['reps'];

        return $amount.($b['per_side'] ? ' je Seite' : '');
    }

    /**
     * Vorgaben einer Übung als Block: Sätze und Wiederholungen aus dem
     * Katalog („10 je Seite“, „30 s“, „8–10“ → 10).
     */
    public static function defaultsFor(StrengthExercise $e, string $kind): array
    {
        $text = mb_strtolower((string) $e->default_reps, 'UTF-8');
        $perSide = (bool) preg_match('/je\s+(seite|bein|arm)/u', $text) || ($e->unilateral && $text === '');
        preg_match_all('/\d+/', $text, $m);
        $n = $m[0] !== [] ? max(array_map('intval', $m[0])) : 0;
        $time = (bool) preg_match('/\d\s*(s|sek|sekunden|min)\b/u', $text) || ($e->force_type === 'static' && ! preg_match('/wdh/u', $text));
        if ($time && preg_match('/\d\s*min/u', $text)) {
            $n *= 60;
        }

        return [
            'key'       => $e->key,
            'sets'      => self::clamp($e->default_sets ?: 3, 1, self::SETS_MAX),
            'mode'      => $time ? 'time' : 'reps',
            'reps'      => $time ? null : self::clamp($n ?: 10, 1, self::REPS_MAX),
            'seconds'   => $time ? self::clamp($n ?: 30, self::SECONDS_MIN, self::SECONDS_MAX) : null,
            'per_side'  => $perSide,
            'weight_kg' => null,
            'rest'      => self::REST[$kind] ?? 60,
        ];
    }

    /**
     * Der Katalog für „Übung hinzufügen“: alle Übungen, ohne Ausführung
     * (die lädt ein Tipp nach). `runner` = für Läufer ausgewählt.
     *
     * @return list<array<string, mixed>>
     */
    public function catalog(): array
    {
        return $this->pickable()->map(function (StrengthExercise $e) {
            $images = $e->images();
            $muscles = $e->muscles ?? [];

            return [
                'key'        => $e->key,
                'name'       => $e->name,
                'group'      => $e->group,
                'level'      => $e->level,
                'equipment'  => $e->equipment ?? [],
                'image_url'  => $images['start'],
                'image_end'  => $images['end'],
                'runner'     => (bool) $e->active,
                'unilateral' => (bool) $e->unilateral,
                'muscles'    => ['primary' => $muscles['primary'] ?? [], 'secondary' => $muscles['secondary'] ?? []],
                'defaults'   => array_diff_key(self::defaultsFor($e, 'strength'), ['key' => 1, 'rest' => 1, 'weight_kg' => 1]),
            ];
        })->sortBy([['runner', 'desc'], ['name', 'asc']])->values()->all();
    }

    private static function clamp(mixed $v, int $min, int $max): int
    {
        return max($min, min($max, (int) $v));
    }

    private static function kg(float $v): string
    {
        return rtrim(rtrim(number_format($v, 1, ',', ''), '0'), ',');
    }
}
