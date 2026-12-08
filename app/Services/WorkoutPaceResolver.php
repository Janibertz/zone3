<?php

namespace App\Services;

use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\Workout;
use App\Services\Run\PaceKeys;

/**
 * Aus einem geteilten Workout wird eine Einheit für DIESEN Athleten.
 *
 * Dass Workouts überhaupt teilbar sind, liegt an einer Entscheidung im
 * Builder: seine Blöcke tragen `pace_zone`, keine festen Paces. „4×1000 m
 * in Zone 5" ist für jeden Läufer richtig, „4×1000 m in 4:10" nur für
 * einen. Die Sekunden entstehen hier, aus dem VDOT des jeweiligen
 * Athleten — derselben Zahl, aus der Plan, Zonen und Prognose kommen.
 */
class WorkoutPaceResolver
{
    /**
     * Renntempo als Vorgabe eines Abschnitts (Jan, 08.12.2026: aus der
     * heutigen Form, nicht aus der Zielzeit). Schlüssel = Eintrag der
     * Tempotabelle ({@see TrainingPaceService::forEvent()}), Zone = Farbe
     * und Höhe im Profil.
     */
    public const RACES = [
        '5k'       => ['key' => 'race5k',   'label' => '5 km',         'zone' => 5],
        '10k'      => ['key' => 'race10k',  'label' => '10 km',        'zone' => 4],
        'half'     => ['key' => 'half',     'label' => 'Halbmarathon', 'zone' => 4],
        'marathon' => ['key' => 'marathon', 'label' => 'Marathon',     'zone' => 3],
    ];

    /** Spielraum für „Schwelle ±“ in Sekunden je km. */
    public const OFFSET_MIN = -90;
    public const OFFSET_MAX = 120;

    /** @var array<string, mixed>|null die Tempotabelle des letzten Profils */
    private ?array $table = null;
    private ?float $tableVdot = null;

    public function __construct(private readonly ?TrainingPaceService $paces = null) {}

    /**
     * Das Workout in konkrete Werte übersetzen.
     *
     * Ein Abschnitt traegt `distance_m`, wenn das Workout ihn nach Strecke
     * vorgibt — dann ist die Strecke die Ansage und `duration_min` nur die
     * daraus geschaetzte Dauer.
     *
     * @return array{steps: list<array<string, mixed>>, duration_min: int, distance_km: float|null, pace_target: string|null, zone: int|null}
     */
    public function resolve(Workout $workout, ?RunnerProfile $profile, bool $withLapButton = true): array
    {
        $steps    = [];
        $totalMin = 0.0;
        $totalKm  = 0.0;
        $this->tableFor($profile);

        foreach ($workout->blocks ?? [] as $block) {
            $type = $block['type'] ?? 'active';

            // Wiederholungs- und Progressionsblöcke tragen ihre Abschnitte
            // in `steps`; alles andere ist ein einzelner Abschnitt.
            if (! empty($block['steps']) && is_array($block['steps'])) {
                $reps = $type === 'repeat' ? max(1, (int) ($block['repetitions'] ?? 1)) : 1;

                foreach ($block['steps'] as $inner) {
                    $steps[] = $this->step($inner, $profile, $reps, $totalMin, $totalKm, $block);
                }

                continue;
            }

            if (! $withLapButton) {
                unset($block['lap_button']);
            }

            $steps[] = $this->step($block, $profile, 1, $totalMin, $totalKm, $block);
        }

        // Die Pace der Einheit ist die ihres härtesten Arbeitsabschnitts —
        // die Zahl, nach der der Athlet tatsächlich läuft.
        $work = collect($steps)->where('type', 'work')->sortByDesc('zone')->first();

        return [
            'steps'        => $steps,
            'duration_min' => (int) round($totalMin),
            'distance_km'  => $totalKm > 0 ? round($totalKm, 1) : null,
            'pace_target'  => $work['pace_target'] ?? null,
            'zone'         => $work['zone'] ?? null,
        ];
    }

    /**
     * Ein Abschnitt, mit den Paces dieses Athleten.
     *
     * @param  array<string, mixed>  $raw
     * @param  array<string, mixed>  $parent
     * @return array<string, mixed>
     */
    private function step(array $raw, ?RunnerProfile $profile, int $reps, float &$totalMin, float &$totalKm, array $parent): array
    {
        // Der Builder ist hier uneinheitlich: Wiederholungsschritte tragen
        // `pace_zone`, Progressionsschritte `zone`. Beides gilt.
        $tempo   = self::tempo($raw, (int) ($raw['pace_zone'] ?? $raw['zone'] ?? $parent['pace_zone'] ?? 2));
        $zone    = $tempo['zone'];
        $paceKey = $tempo['key'];
        $pace    = $this->table ? PaceKeys::resolve($paceKey, $this->table) : null;
        $paceSec = PaceKeys::mid($pace);
        $mode    = $raw['duration_mode'] ?? 'time';
        $meters  = (int) ($raw['distance_m'] ?? 0);

        // Nach Strecke oder nach Zeit — das entscheidet der Ersteller, und
        // die Entscheidung bleibt erhalten. Frueher wurden die Meter hier in
        // Minuten umgerechnet und danach verworfen; aus „500 m schnell"
        // wurde „2 min", und die Ansage war weg.
        $byDistance = $mode === 'distance' && $meters > 0;

        if ($byDistance) {
            // Die Minuten sind ab hier nur noch eine Schaetzung: sie tragen
            // Balkenbreite und Gesamtdauer. Ohne Pace laesst sich nichts
            // schaetzen — dann steht dort nichts statt einer erfundenen Zahl.
            $minutes = $paceSec ? max(1, (int) round(($meters / 1000) * $paceSec / 60)) : null;
        } else {
            // Sekundengenau: aus „30 s Zone 5" wurde frueher „1 min" — die
            // Uhr lief dann doppelt so lange, wie der Ersteller wollte.
            $minutes = self::minutes((int) ($raw['duration_sec'] ?? 600));
        }

        $stepType = $this->stepType($raw['type'] ?? $parent['type'] ?? 'active');
        $isRest   = $stepType === 'rest';

        // „LAP" am Ein- oder Auslaufen: der Abschnitt endet per Rundentaste.
        // Dieselbe Form wie SessionStructure::withOpenEnds() — ohne Dauer und
        // Strecke, gezählt wird nur, was feststeht (Jan, 08.12.2026: im
        // Workout eingestellt, auf Plan und Uhr standen 10 min).
        if (! empty($raw['lap_button']) && in_array($stepType, ['warmup', 'cooldown'], true)) {
            return [
                'type'         => $stepType,
                'label'        => $raw['label'] ?? $this->labelFor($stepType, 0),
                'duration_min' => 0,
                'distance_m'   => null,
                'pace_target'  => $pace,
                'pace_key'     => $pace ? $paceKey : null,
                'zone'         => $zone,
                'repetitions'  => null,
                'open'         => true,
            ];
        }

        $totalMin += ($minutes ?? 0) * $reps;

        // Steht die Strecke fest, ist sie die Quelle — nicht der Umweg ueber
        // die schon gerundeten Minuten.
        if ($byDistance) {
            $totalKm += ($meters / 1000) * $reps;
        } elseif ($paceSec && $minutes) {
            $totalKm += ($minutes * $reps * 60) / $paceSec;
        }

        return [
            'type'         => $stepType,
            'label'        => $raw['label'] ?? $this->labelFor($stepType, $meters),
            'distance_m'   => $byDistance ? $meters : null,
            'duration_min' => $minutes,
            // Pausen bekommen kein Tempo vorgeschrieben — traben heisst traben.
            'pace_target'  => $isRest ? null : $pace,
            // Woher das Tempo kommt: ändert sich die Schwelle, rechnet
            // PaceRefresh den Abschnitt neu (Jan, 08.12.2026: „auf Schwelle
            // anpassen“). Ohne Tempo kein Schlüssel.
            'pace_key'     => $isRest || ! $pace ? null : $paceKey,
            'zone'         => $isRest ? 1 : $zone,
            'repetitions'  => $reps > 1 ? $reps : null,
        ];
    }

    /**
     * Sekunden als Minuten: ganze Minuten als int, alles andere mit der
     * Sekunde als Bruch (30 s = 0.5). Die Schritte tragen nur `duration_min`,
     * und eine Rundung auf die Minute ist bei kurzen Intervallen falsch.
     */
    private static function minutes(int $seconds): int|float
    {
        $seconds = max(1, $seconds);

        return $seconds % 60 === 0 ? intdiv($seconds, 60) : round($seconds / 60, 4);
    }

    /** Die Blocktypen des Builders auf die vier der Einheit abbilden. */
    private function stepType(string $blockType): string
    {
        return match ($blockType) {
            'warmup'          => 'warmup',
            'cooldown'        => 'cooldown',
            'rest', 'recovery' => 'rest',
            default           => 'work',
        };
    }

    private function labelFor(string $type, int $meters): string
    {
        if ($meters > 0) {
            return $meters >= 1000
                ? rtrim(rtrim(number_format($meters / 1000, 1, ',', ''), '0'), ',') . ' km'
                : "{$meters} m";
        }

        return match ($type) {
            'warmup'   => 'Einlaufen',
            'cooldown' => 'Auslaufen',
            'rest'     => 'Pause',
            default    => 'Abschnitt',
        };
    }

    /**
     * Was ein Abschnitt als Tempo vorgibt, als Schlüssel der Tempotabelle
     * und Zone. Drei Arten (Jan, 08.12.2026):
     *
     *  - `zone`      Zone 1–5; „Zone 4“ heißt Schwelle, „Zone 5“ Intervall
     *                ({@see Vdot::ZONE_TARGET}), nicht die Bandmitte
     *  - `race`      Renntempo 5 km, 10 km, HM oder Marathon aus der Form
     *  - `threshold` die Schwelle plus/minus Sekunden; das Tempo wandert mit
     *                der Schwelle
     *
     * @param  array<string, mixed>  $raw
     * @return array{mode: string, key: string, zone: int}
     */
    public static function tempo(array $raw, int $zone = 2): array
    {
        $mode = $raw['pace_mode'] ?? 'zone';

        if ($mode === 'race' && isset(self::RACES[$raw['race'] ?? ''])) {
            $race = self::RACES[$raw['race']];

            return ['mode' => 'race', 'key' => $race['key'], 'zone' => $race['zone']];
        }

        if ($mode === 'threshold') {
            $offset = self::offset($raw['threshold_offset'] ?? 0);
            $key    = $offset === 0 ? 'threshold' : 'threshold' . ($offset > 0 ? '+' : '-') . abs($offset);

            return ['mode' => 'threshold', 'key' => $key, 'zone' => self::thresholdZone($offset)];
        }

        // „— keine —“ (Zone 0) lief schon immer im Tempo von Zone 1.
        $zone = max(0, min(5, $zone));

        return ['mode' => 'zone', 'key' => 'zone' . max(1, $zone), 'zone' => $zone];
    }

    /**
     * Die Tempo-Wahl der Blöcke aufräumen, bevor ein Workout gespeichert
     * wird: nur bekannte Arten, Abstand im Spielraum, `pace_zone` passend
     * zur Wahl (färbt Liste, Band und Profil). Das freie Feld `pace` gibt es
     * nicht mehr — es stand im Builder, der Resolver las es nie.
     *
     * @param  list<array<string, mixed>>  $blocks
     * @return list<array<string, mixed>>
     */
    public static function normalizeBlocks(array $blocks): array
    {
        $one = function (array $item): array {
            unset($item['pace']);

            $mode = $item['pace_mode'] ?? 'zone';
            if ($mode === 'race' && ! isset(self::RACES[$item['race'] ?? ''])) {
                $mode = 'zone';
            }
            if (! in_array($mode, ['zone', 'race', 'threshold'], true)) {
                $mode = 'zone';
            }

            if ($mode === 'zone') {
                unset($item['pace_mode'], $item['race'], $item['threshold_offset']);

                return $item;
            }

            $item['pace_mode'] = $mode;
            if ($mode === 'race') {
                unset($item['threshold_offset']);
            } else {
                unset($item['race']);
                $item['threshold_offset'] = self::offset($item['threshold_offset'] ?? 0);
            }
            $item['pace_zone'] = self::tempo($item)['zone'];

            return $item;
        };

        foreach ($blocks as $i => $block) {
            if (! is_array($block)) {
                continue;
            }
            if (($block['type'] ?? null) === 'repeat' && is_array($block['steps'] ?? null)) {
                $block['steps'] = array_map(fn ($st) => is_array($st) ? $one($st) : $st, $block['steps']);
                unset($block['pace']);
                $blocks[$i] = $block;
            } elseif (! isset($block['steps'])) {
                $blocks[$i] = $one($block);
            }
        }

        return array_values($blocks);
    }

    /** Sekunden je km gegenüber der Schwelle, im erlaubten Spielraum. */
    public static function offset(mixed $value): int
    {
        return max(self::OFFSET_MIN, min(self::OFFSET_MAX, (int) round((float) $value)));
    }

    /**
     * Die Zone eines Tempos „Schwelle ±“: deutlich schneller ist Intervall,
     * um die Schwelle herum Schwelle, deutlich langsamer Zone 3.
     * Dieselbe Regel steht in `thresholdZone()` im Builder.
     */
    public static function thresholdZone(int $offset): int
    {
        return match (true) {
            $offset <= -8 => 5,
            $offset <= 14 => 4,
            default       => 3,
        };
    }

    /**
     * Die Tempi, die der Builder zur Auswahl zeigt, in Sekunden je km:
     * Schwelle, Zonen 1–5 und die Renntempi. Leer ohne VDOT.
     *
     * @return array{threshold: ?int, zones: array<int, int>, races: array<string, int>}
     */
    public function choices(?RunnerProfile $profile): array
    {
        $this->tableFor($profile);
        $sec = fn (string $key) => $this->table ? (int) round((float) PaceKeys::mid(PaceKeys::resolve($key, $this->table))) : null;

        if (! $this->table) {
            return ['threshold' => null, 'zones' => [], 'races' => []];
        }

        $zones = [];
        foreach (range(1, 5) as $z) {
            $zones[$z] = $sec("zone{$z}");
        }

        $races = [];
        foreach (self::RACES as $id => $race) {
            $races[$id] = $sec($race['key']);
        }

        return ['threshold' => $sec('threshold'), 'zones' => $zones, 'races' => $races];
    }

    /** Die Tempotabelle des Athleten, aus seinem VDOT — dieselbe wie im Plan. */
    private function tableFor(?RunnerProfile $profile): void
    {
        $vdot = $profile?->vdot();

        if (! $vdot) {
            $this->table = null;
            $this->tableVdot = null;

            return;
        }

        if ($this->table !== null && $this->tableVdot === $vdot) {
            return;
        }

        $service = $this->paces ?? app(TrainingPaceService::class);
        $this->table     = $service->forEvent(new Event(), $vdot) ?: null;
        $this->tableVdot = $vdot;
    }
}
