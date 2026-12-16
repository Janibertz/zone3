<?php

namespace App\Services\Coach;

use App\Models\RunnerProfile;
use App\Models\TrainingSession;
use App\Models\Workout;
use App\Services\AI\SessionContentService;
use App\Services\Run\PaceKeys;
use App\Services\Run\SessionStructure;
use App\Services\WorkoutPaceResolver;

/**
 * Ein eigener Ablauf aus dem Coach-Chat (Jan, 15.12.2026, nach Sörens
 * „3 × 8 min Schwelle, 2 min Pause“): der Coach schickt Blöcke, PHP prüft
 * und baut die Abschnitte — über denselben {@see WorkoutPaceResolver} wie
 * der Workout-Builder. Vorher konnte der Coach nur einen Baustein wählen,
 * und wie viele Blöcke herauskamen, rechnete der Katalog aus der Dauer.
 *
 * Die Blöcke sind die des Builders in einfacherer Form: Dauer in Minuten
 * statt Sekunden, Tempo als Wort. Ein Tempo, das der Athlet nennt
 * („4:12–4:17“), bleibt fest (Jan: „fest“) — ohne `pace_key`, folgt also
 * keiner neuen Schwelle. Ohne genanntes Tempo zieht es mit (Zone, Schwelle ±).
 *
 * Grenzen (Jan: „sind okay“): höchstens {@see MAX_BLOCKS} Blöcke,
 * {@see MAX_WORK_MIN} min Belastung, {@see MAX_TOTAL_MIN} min Einheit,
 * Pause mindestens {@see MIN_REST_SEC} s.
 */
class CoachBlocks
{
    public const MAX_BLOCKS    = 20;
    public const MAX_REPS      = 40;
    public const MAX_WORK_MIN  = 90;
    public const MAX_TOTAL_MIN = 240;
    public const MIN_REST_SEC  = 15;
    public const MIN_WORK_SEC  = 10;

    /** Tempo als Wort → Builder-Tempo. */
    public const TEMPOS = [
        'easy'      => ['pace_mode' => 'zone', 'pace_zone' => 2, 'label' => 'Locker'],
        'steady'    => ['pace_mode' => 'zone', 'pace_zone' => 3, 'label' => 'Zügig'],
        'threshold' => ['pace_mode' => 'threshold', 'label' => 'Schwelle'],
        'interval'  => ['pace_mode' => 'zone', 'pace_zone' => 5, 'label' => 'Intervall'],
        '5k'        => ['pace_mode' => 'race', 'race' => '5k', 'label' => '5-km-Tempo'],
        '10k'       => ['pace_mode' => 'race', 'race' => '10k', 'label' => '10-km-Tempo'],
        'half'      => ['pace_mode' => 'race', 'race' => 'half', 'label' => 'HM-Tempo'],
        'marathon'  => ['pace_mode' => 'race', 'race' => 'marathon', 'label' => 'Marathontempo'],
    ];

    public function __construct(private readonly WorkoutPaceResolver $resolver) {}

    /** Das Feld `blocks` im Werkzeug-Schema von plan_change. */
    public static function param(): array
    {
        $segment = [
            'type'             => ['type' => 'string', 'enum' => ['warmup', 'work', 'rest', 'cooldown'], 'description' => 'warmup = Einlaufen, work = Belastung, rest = Trabpause, cooldown = Auslaufen'],
            'duration_min'     => ['type' => 'number', 'description' => 'Dauer in Minuten, auch 0.5 für 30 s'],
            'distance_m'       => ['type' => 'integer', 'description' => 'Strecke in Metern statt Dauer (400 = 400 m)'],
            'tempo'            => ['type' => 'string', 'enum' => array_keys(self::TEMPOS), 'description' => 'Nur work: Tempo aus der Form des Athleten. Ohne Angabe Schwelle.'],
            'threshold_offset' => ['type' => 'integer', 'description' => 'Nur tempo threshold: Sekunden je km zur Schwelle, -10 = 10 s schneller'],
            'pace'             => ['type' => 'string', 'description' => 'Nur wenn der Athlet ein Tempo nennt, z. B. "4:12-4:17" oder "4:15". Bleibt fest.'],
            'open'             => ['type' => 'boolean', 'description' => 'Nur warmup/cooldown: endet per Lap-/Rundentaste, ohne Dauer'],
        ];

        return [
            'type'        => 'array',
            'maxItems'    => self::MAX_BLOCKS,
            'description' => 'Eigener Ablauf eines Laufs statt workout, wenn der Athlet eine Struktur nennt („3×8 min Schwelle, 2 min Pause“, „8×400 m, 200 m Traben“, „alle Pausen 1 min“). Der GANZE Ablauf in Reihenfolge: warmup, dann work/rest oder repeat, dann cooldown. repeat = Wiederholungsblock mit repetitions und steps (work, rest). Für eine kleine Änderung erst get_session lesen und den ganzen Ablauf geändert zurückschicken. Nur sport run, nie zusammen mit workout.',
            'items'       => ['type' => 'object', 'properties' => $segment + [
                'type'        => ['type' => 'string', 'enum' => ['warmup', 'work', 'rest', 'repeat', 'cooldown']],
                'repetitions' => ['type' => 'integer', 'description' => 'Nur repeat: wie oft'],
                'steps'       => ['type' => 'array', 'description' => 'Nur repeat: die Abschnitte einer Runde (work, rest)', 'items' => ['type' => 'object', 'properties' => $segment]],
            ], 'required' => ['type']],
        ];
    }

    /**
     * Die Blöcke prüfen und in Abschnitte übersetzen.
     *
     * @return array{steps: list<array>, duration_min: int, distance_km: ?float, pace_target: ?string, zone: ?int, type: string, title: string}|string
     *   Fehlertext, wenn der Ablauf nicht geht
     */
    public function build(mixed $blocks, ?RunnerProfile $profile): array|string
    {
        if (! is_array($blocks) || $blocks === [] || ! array_is_list($blocks)) {
            return 'blocks ist leer oder keine Liste.';
        }

        $builder = [];
        $fixed   = [];   // Index des Abschnitts in den Schritten → feste Pace
        $count   = 0;
        $index   = 0;

        foreach (array_values($blocks) as $n => $block) {
            if (! is_array($block)) {
                return "Block " . ($n + 1) . ' ist kein Objekt.';
            }
            $type = (string) ($block['type'] ?? '');
            // Das Modell schreibt eine Wiederholung auch als work mit
            // repetitions und steps (16.12.2026, Evals 43–46) — gemeint ist
            // dasselbe. Leere steps an einem einfachen Block zählen nicht.
            if ($type !== 'repeat' && is_array($block['steps'] ?? null) && $block['steps'] !== []) {
                $type = 'repeat';
            }

            if ($type === 'repeat') {
                $reps  = (int) ($block['repetitions'] ?? 0);
                $inner = $block['steps'] ?? null;
                if ($reps < 1 || $reps > self::MAX_REPS) {
                    return 'repeat braucht repetitions zwischen 1 und ' . self::MAX_REPS . '.';
                }
                if (! is_array($inner) || $inner === [] || ! array_is_list($inner)) {
                    return 'repeat braucht steps (work, rest).';
                }
                $steps = [];
                foreach ($inner as $seg) {
                    $count++;
                    $seg = is_array($seg) ? $seg : [];
                    if (! in_array($seg['type'] ?? null, ['work', 'rest'], true)) {
                        return 'In repeat stehen nur work und rest.';
                    }
                    $built = $this->segment($seg);
                    if (is_string($built)) return $built;
                    $steps[] = $built['block'];
                    if ($built['pace']) $fixed[$index] = $built['pace'];
                    $index++;
                }
                $builder[] = ['type' => 'repeat', 'label' => 'Wiederholungen', 'repetitions' => $reps, 'steps' => $steps];
                continue;
            }

            if (! in_array($type, ['warmup', 'work', 'rest', 'cooldown'], true)) {
                return "Unbekannter Blocktyp „{$type}“ (warmup, work, rest, repeat, cooldown).";
            }
            $count++;
            $built = $this->segment($block);
            if (is_string($built)) return $built;
            $builder[] = $built['block'];
            if ($built['pace']) $fixed[$index] = $built['pace'];
            $index++;
        }

        if ($count > self::MAX_BLOCKS) {
            return 'Höchstens ' . self::MAX_BLOCKS . ' Blöcke — längere Abläufe gehen über den Workout-Builder.';
        }

        $workout = new Workout();
        $workout->blocks = WorkoutPaceResolver::normalizeBlocks($builder);
        $resolved = $this->resolver->resolve($workout, $profile);
        $steps = $resolved['steps'];

        $threshold = $this->resolver->choices($profile)['threshold'] ?? null;
        foreach ($fixed as $i => $pace) {
            $steps[$i] = self::fix($steps[$i], $pace, $threshold);
        }

        if (! collect($steps)->contains('type', 'work')) {
            return 'Der Ablauf braucht mindestens einen Belastungsblock (work).';
        }

        $catalog = app(\App\Services\Run\RunWorkouts::class);
        $total   = $catalog->totalMinutes($steps);
        $work    = $catalog->totalMinutes(array_filter($steps, fn ($s) => ($s['type'] ?? null) === 'work'));
        if ($work > self::MAX_WORK_MIN) {
            return 'Belastung ' . (int) round($work) . ' min — höchstens ' . self::MAX_WORK_MIN . ' min.';
        }
        if ($total > self::MAX_TOTAL_MIN) {
            return 'Einheit ' . (int) round($total) . ' min — höchstens ' . self::MAX_TOTAL_MIN . ' min.';
        }

        $main = collect($steps)->where('type', 'work')->sortByDesc('zone')->first();

        return [
            'steps'        => $steps,
            'duration_min' => (int) round($total),
            'distance_km'  => SessionContentService::stepsTotalKm($steps),
            'pace_target'  => $main['pace_target'] ?? null,
            'zone'         => $main['zone'] ?? null,
            'type'         => self::typeFor($steps),
            'title'        => self::summary($steps),
        ];
    }

    /**
     * Einen Abschnitt prüfen und als Builder-Block schreiben.
     *
     * @return array{block: array, pace: ?string}|string
     */
    private function segment(array $seg): array|string
    {
        $type    = (string) $seg['type'];
        $label   = ['warmup' => 'Einlaufen', 'cooldown' => 'Auslaufen', 'rest' => 'Traben'][$type] ?? null;
        $meters  = (int) ($seg['distance_m'] ?? 0);
        $seconds = (int) round((float) ($seg['duration_min'] ?? 0) * 60);
        $open    = ! empty($seg['open']) && in_array($type, ['warmup', 'cooldown'], true);

        if ($meters > 0 && $seconds > 0) {
            return 'Ein Abschnitt hat entweder duration_min oder distance_m, nicht beides.';
        }
        if (! $open && $meters <= 0 && $seconds <= 0) {
            if (in_array($type, ['warmup', 'cooldown'], true)) {
                $seconds = 600;
            } else {
                return "Ein {$type}-Abschnitt braucht duration_min oder distance_m.";
            }
        }
        if ($meters > 42195) {
            return 'Ein Abschnitt ist höchstens 42,2 km lang.';
        }
        if ($type === 'rest' && $meters <= 0 && $seconds < self::MIN_REST_SEC) {
            return 'Eine Pause dauert mindestens ' . self::MIN_REST_SEC . ' s.';
        }
        if ($type === 'work' && $meters <= 0 && $seconds < self::MIN_WORK_SEC) {
            return 'Ein Belastungsblock dauert mindestens ' . self::MIN_WORK_SEC . ' s.';
        }
        if ($type === 'work' && $meters > 0 && $meters < 50) {
            return 'Ein Belastungsblock ist mindestens 50 m lang.';
        }

        $pace = null;
        if ($type === 'work' && isset($seg['pace']) && trim((string) $seg['pace']) !== '') {
            $pace = SessionStructure::normalizePace((string) $seg['pace']);
            if (! $pace) {
                return "Tempo „{$seg['pace']}“ lässt sich nicht lesen (z. B. 4:15 oder 4:12-4:17).";
            }
        }

        $tempo = match ($type) {
            'work'     => self::TEMPOS[$seg['tempo'] ?? 'threshold'] ?? null,
            'rest'     => ['pace_mode' => 'zone', 'pace_zone' => 1, 'label' => 'Traben'],
            'cooldown' => ['pace_mode' => 'zone', 'pace_zone' => 1, 'label' => 'Auslaufen'],
            default    => ['pace_mode' => 'zone', 'pace_zone' => 2, 'label' => 'Einlaufen'],
        };
        if ($tempo === null) {
            return 'Unbekanntes tempo (' . implode(', ', array_keys(self::TEMPOS)) . ').';
        }

        $block = [
            'type'          => match ($type) { 'work' => 'active', default => $type },
            'label'         => $label ?? ($meters > 0 ? null : $tempo['label']),
            'duration_mode' => $meters > 0 ? 'distance' : 'time',
            'duration_sec'  => $meters > 0 ? null : max(1, $seconds),
            'distance_m'    => $meters > 0 ? $meters : null,
            'pace_mode'     => $tempo['pace_mode'],
            'pace_zone'     => $tempo['pace_zone'] ?? 4,
            'lap_button'    => $open,
        ];
        if (($tempo['race'] ?? null) !== null) {
            $block['race'] = $tempo['race'];
        }
        if ($tempo['pace_mode'] === 'threshold') {
            $block['threshold_offset'] = (int) ($seg['threshold_offset'] ?? 0);
        }
        if ($block['label'] === null) {
            unset($block['label']);
        }

        return ['block' => $block, 'pace' => $pace];
    }

    /**
     * Ein Abschnitt mit dem Tempo, das der Athlet genannt hat: fest, ohne
     * Schlüssel. Nach Strecke folgt die geschätzte Dauer dem Tempo.
     */
    private static function fix(array $step, string $pace, ?int $threshold): array
    {
        $step['pace_target'] = $pace;
        unset($step['pace_key']);

        $sec = PaceKeys::mid($pace);
        if (! empty($step['distance_m']) && $sec) {
            $step['duration_min'] = round($step['distance_m'] / 1000 * $sec / 60, 2);
        }
        if ($threshold && $sec) {
            $offset = (int) round($sec - $threshold);
            $step['zone'] = $offset > 45 ? 2 : WorkoutPaceResolver::thresholdZone($offset);
        }

        return $step;
    }

    /** Der Lauftyp aus dem härtesten Belastungsblock. */
    public static function typeFor(array $steps): string
    {
        $zone = (int) collect($steps)->where('type', 'work')->max('zone');

        return match (true) {
            $zone >= 5 => 'interval',
            $zone >= 3 => 'tempo_run',
            default    => 'easy_run',
        };
    }

    /**
     * Der Titel aus dem Ablauf: „3 × 8 min Schwelle“, „8 × 400 m“,
     * „20 min Schwelle“. Bei zwei verschiedenen Hauptteilen beide mit „+“.
     */
    public static function summary(array $steps): string
    {
        $parts = [];
        foreach ($steps as $s) {
            if (($s['type'] ?? null) !== 'work' || ! empty($s['open'])) continue;
            $reps   = (int) ($s['repetitions'] ?? 1);
            $label  = (string) ($s['label'] ?? '');
            // Katalog-Abschnitte tragen die Länge schon im Namen („12 min Schwelle“).
            $body   = preg_match('/^\d/u', $label)
                ? $label
                : self::amount($s) . (empty($s['distance_m']) && $label !== '' && $label !== 'Abschnitt' ? " {$label}" : '');
            $text   = trim(($reps > 1 ? "{$reps} × " : '') . $body);
            if (! in_array($text, $parts, true)) $parts[] = $text;
        }

        if ($parts === []) {
            return 'Eigener Ablauf';
        }

        return count($parts) > 2 ? 'Eigener Ablauf' : implode(' + ', $parts);
    }

    private static function amount(array $s): string
    {
        if (! empty($s['distance_m'])) {
            $m = (int) $s['distance_m'];

            return $m >= 1000 && $m % 100 === 0 ? str_replace('.', ',', (string) ($m / 1000)) . ' km' : "{$m} m";
        }
        $sec = (int) round((float) ($s['duration_min'] ?? 0) * 60);

        return $sec % 60 === 0 ? intdiv($sec, 60) . ' min' : ($sec < 60 ? "{$sec} s" : sprintf('%d:%02d min', intdiv($sec, 60), $sec % 60));
    }

    /**
     * Passen die Zahlen im Titel zum Ablauf? Gemeldet am 15.12.2026: Titel
     * „3×8 Minuten“, gespeichert 2 × 12 min. Geprüft wird jede Angabe
     * „N × M min/m/km/s“: es muss einen Belastungsblock mit genau dieser
     * Wiederholung und Länge geben.
     */
    public static function titleFits(?string $title, mixed $steps): bool
    {
        if (! $title || ! preg_match_all('/(\d+)\s*[×x]\s*(\d+(?:[.,]\d+)?)\s*(min|minuten|sek|s|km|m)?\b/iu', $title, $mm, PREG_SET_ORDER)) {
            return true;
        }
        if (! is_array($steps) || $steps === []) {
            return false;
        }

        $work = array_values(array_filter($steps, fn ($s) => is_array($s) && ($s['type'] ?? null) === 'work'));

        foreach ($mm as $m) {
            $reps  = (int) $m[1];
            $value = (float) str_replace(',', '.', $m[2]);
            $unit  = mb_strtolower($m[3] ?? '');
            // Ohne Einheit: ab 100 Meter, sonst Minuten („3×8“, „8×400“).
            $unit  = $unit === '' ? ($value >= 100 ? 'm' : 'min') : $unit;

            $hit = false;
            foreach ($work as $s) {
                if (max(1, (int) ($s['repetitions'] ?? 1)) !== $reps) continue;
                $ok = match ($unit) {
                    'm'                => (int) ($s['distance_m'] ?? 0) === (int) round($value),
                    'km'               => (int) ($s['distance_m'] ?? 0) === (int) round($value * 1000),
                    'sek', 's'         => empty($s['distance_m']) && abs((float) ($s['duration_min'] ?? 0) * 60 - $value) < 1,
                    default            => empty($s['distance_m']) && abs((float) ($s['duration_min'] ?? 0) - $value) < 0.05,
                };
                if ($ok) { $hit = true; break; }
            }
            // Eine Pyramide oder Ähnliches: dieselbe Wiederholung ohne
            // eigene Blöcke gleicher Länge zählt als Widerspruch.
            if (! $hit) return false;
        }

        return true;
    }

    /** Die Einheit bekommt den Ablauf. Speichert nicht. */
    public static function applyTo(TrainingSession $session, array $built, ?string $title, ?string $description, ?string $type): void
    {
        $session->type            = $type ?: $built['type'];
        $session->sport_type      = null;
        $session->steps           = $built['steps'];
        $session->duration_min    = $built['duration_min'];
        $session->distance_km     = $built['distance_km'];
        $session->pace_target     = $built['pace_target'];
        $session->zone            = $built['zone'];
        // Kein Baustein und kein gespeichertes Workout: ein eigener Ablauf
        // wie aus dem Builder (workout_variant leer), nur ohne Workout dahinter.
        $session->workout_variant = null;
        $session->workout_id      = null;
        $session->nutrition_tips  = null;
        $session->pinned_at       = now();

        $session->intensity       = app(SessionWriter::class)->intensityFor($session->type);

        $title = trim((string) $title);
        $session->title = $title !== '' && self::titleFits($title, $built['steps']) ? $title : $built['title'];

        // Zahlen stehen im Ablauf, nicht im Text (wie beim Katalog).
        $text = \App\Services\Run\SessionText::clean(trim((string) $description));
        if ($text === null || $text === '') {
            $text = \App\Services\Run\SessionText::clean((string) $session->description);
        }
        $session->description = $text !== null && $text !== '' ? $text : self::PURPOSE;
    }

    /** Der Zweck, wenn weder Coach noch Einheit einen Satz ohne Zahlen haben. */
    public const PURPOSE = 'Dein eigener Ablauf: jeder Block so gleichmäßig wie der erste, die Pausen locker traben.';
}
