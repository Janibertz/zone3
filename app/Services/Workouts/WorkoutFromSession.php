<?php

namespace App\Services\Workouts;

use App\Models\TrainingSession;
use App\Models\User;
use App\Models\Workout;
use App\Services\Run\PaceKeys;
use App\Services\WorkoutPaceResolver;

/**
 * Eine Laufeinheit als eigenes Workout speichern (Jan, 16.12.2026: „Damit
 * die KI das nicht immer wieder bauen muss und wir uns aus vorhandenen
 * bedienen“). Die eine Stelle dafür — Knopf in den Details und Coach auf
 * Wunsch gehen beide hierüber.
 *
 * Aus den Abschnitten der Einheit werden Builder-Blöcke, und zwar so, dass
 * das Workout bei diesem Athleten heute dieselben Tempi ergibt und künftig
 * seiner Form folgt:
 *
 *  - Schwelle ± (`threshold`, `threshold+10`) bleibt Schwelle ±
 *  - Renntempo aus der Form (`form5k` …, `marathon`) bleibt Renntempo
 *  - eine Zone (`zone3`) bleibt die Zone, locker (`easy`) wird Zone 2,
 *    Intervalltempo (`interval`) Zone 5
 *  - alles andere (ein genanntes festes Tempo, Katalog-Rechnungen,
 *    Zielrenntempo) wird Schwelle ± Abstand zur heutigen Schwelle; ein
 *    lockeres davon Zone 2. Ein Workout kennt kein festes Tempo.
 *
 * Abschnitte mit derselben Wiederholungszahl hintereinander sind eine
 * Runde und werden ein Wiederholungsblock. Ein offenes Ein-/Auslaufen
 * bleibt offen (Lap-Taste). Nur Läufe; Rad, Kraft und Schwimmen haben
 * ihre Abläufe schon im Builder.
 *
 * Die Einheit selbst bleibt, wie sie ist, und wird nicht mit dem Workout
 * verbunden — sonst schriebe eine spätere Änderung am Workout sie um.
 */
class WorkoutFromSession
{
    public function __construct(private readonly WorkoutPaceResolver $resolver) {}

    /** Lässt sich die Einheit speichern? Sonst der Grund. */
    public static function refusal(TrainingSession $session): ?string
    {
        if (! $session->isRun() || $session->type === 'race_prep') {
            return 'Als Workout speichern geht nur für Läufe.';
        }
        $steps = $session->steps;
        if (! is_array($steps) || ! collect($steps)->contains('type', 'work')) {
            return 'Die Einheit hat keinen Ablauf mit Belastung.';
        }

        return null;
    }

    public function save(TrainingSession $session, User $user, ?string $name = null): Workout
    {
        $blocks = WorkoutPaceResolver::normalizeBlocks($this->blocks($session->steps ?? [], $user));
        $type   = in_array($session->type, Workout::TYPES, true) ? $session->type : 'easy_run';
        $name   = trim((string) $name) ?: trim((string) $session->title) ?: 'Eigenes Workout';

        $distM  = Workout::computeDistanceM($blocks);
        $durSec = Workout::computeDurationSec($blocks);

        return Workout::create([
            'user_id'                => $user->id,
            'name'                   => mb_substr($name, 0, 120),
            'type'                   => $type,
            'description'            => trim((string) $session->description) ?: null,
            'blocks'                 => $blocks,
            'tags'                   => [],
            'estimated_distance_km'  => $distM > 0 ? round($distM / 1000, 2) : null,
            'estimated_duration_min' => $durSec > 0 ? (int) ceil($durSec / 60) : null,
        ]);
    }

    /**
     * Die Abschnitte als Builder-Blöcke.
     *
     * @param  list<array<string, mixed>>  $steps
     * @return list<array<string, mixed>>
     */
    public function blocks(array $steps, User $user): array
    {
        $threshold = $this->resolver->choices($user->runnerProfile)['threshold'] ?? null;
        $blocks = [];
        $round  = null;   // offener Wiederholungsblock

        foreach (array_values($steps) as $step) {
            if (! is_array($step)) continue;
            $reps  = (int) ($step['repetitions'] ?? 0);
            $block = $this->block($step, $threshold);

            if ($reps > 1) {
                if ($round && $round['repetitions'] === $reps) {
                    $round['steps'][] = $block;
                    continue;
                }
                if ($round) $blocks[] = $round;
                $round = ['type' => 'repeat', 'label' => 'Wiederholungen', 'repetitions' => $reps, 'steps' => [$block]];
                continue;
            }

            if ($round) {
                $blocks[] = $round;
                $round = null;
            }
            $blocks[] = $block;
        }
        if ($round) $blocks[] = $round;

        return $blocks;
    }

    /** Ein Abschnitt als Builder-Block. */
    private function block(array $step, ?int $threshold): array
    {
        $kind   = (string) ($step['type'] ?? 'work');
        $meters = (int) ($step['distance_m'] ?? 0);
        $open   = ! empty($step['open']) && in_array($kind, ['warmup', 'cooldown'], true);

        $block = [
            'type'          => match ($kind) { 'warmup' => 'warmup', 'cooldown' => 'cooldown', 'rest' => 'rest', default => 'active' },
            'duration_mode' => $meters > 0 ? 'distance' : 'time',
            'duration_sec'  => $meters > 0 ? null : max(1, (int) round((float) ($step['duration_min'] ?? 0) * 60)),
            'distance_m'    => $meters > 0 ? $meters : null,
            'lap_button'    => $open,
        ] + $this->tempo($step, $threshold);

        if ($open) {
            $block['duration_sec'] = 600;
        }
        $label = trim((string) ($step['label'] ?? ''));
        if ($label !== '' && ! in_array($label, ['Abschnitt'], true)) {
            $block['label'] = mb_substr($label, 0, 60);
        }

        return $block;
    }

    /** Das Tempo eines Abschnitts als Builder-Wahl. */
    private function tempo(array $step, ?int $threshold): array
    {
        $kind = (string) ($step['type'] ?? 'work');
        $zone = max(1, min(5, (int) ($step['zone'] ?? ($kind === 'rest' ? 1 : 2))));
        $key  = (string) ($step['pace_key'] ?? '');

        if ($kind === 'rest') {
            return ['pace_mode' => 'zone', 'pace_zone' => 1];
        }
        if (preg_match('/^zone([1-5])$/', $key, $m)) {
            return ['pace_mode' => 'zone', 'pace_zone' => (int) $m[1]];
        }
        if (preg_match('/^threshold(?:([+-])(\d+))?$/', $key, $m)) {
            $offset = isset($m[2]) ? (int) $m[2] * ($m[1] === '-' ? -1 : 1) : 0;

            return ['pace_mode' => 'threshold', 'threshold_offset' => WorkoutPaceResolver::offset($offset)];
        }
        foreach (WorkoutPaceResolver::RACES as $race => $def) {
            if ($key === $def['key']) {
                return ['pace_mode' => 'race', 'race' => $race];
            }
        }
        if ($key === 'easy') {
            return ['pace_mode' => 'zone', 'pace_zone' => 2];
        }
        if ($key === 'interval') {
            return ['pace_mode' => 'zone', 'pace_zone' => 5];
        }

        // Ein- und Auslaufen und lockere Abschnitte bleiben in ihrer Zone.
        if ($kind !== 'work' || $zone <= 2) {
            return ['pace_mode' => 'zone', 'pace_zone' => $kind === 'work' ? $zone : min($zone, 2)];
        }

        $sec = PaceKeys::mid($step['pace_target'] ?? null);
        if ($threshold && $sec) {
            return ['pace_mode' => 'threshold', 'threshold_offset' => WorkoutPaceResolver::offset((int) round($sec - $threshold))];
        }

        return ['pace_mode' => 'zone', 'pace_zone' => $zone];
    }
}
