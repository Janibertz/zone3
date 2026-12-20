<?php

namespace App\Services\Triathlon;

use App\Models\Event;
use App\Models\User;
use App\Models\Workout;
use App\Services\Bike\BikeWorkouts;
use App\Services\PaceFormat;
use App\Services\Swim\SwimWorkoutResolver;

/**
 * Die Einheiten eines Triathlon-Plans, die der Code baut (Paket T1):
 * Schwimmen, Rad, die Koppel, der FTP-Test und der Renntag. Das Modell
 * schreibt hier nichts — wie beim Rad im Laufplan ({@see BikeWorkouts}).
 * Läufe baut weiter der Katalog ({@see \App\Services\Run\RunWorkouts}).
 *
 * Jede Methode liefert `{title, description, intensity, duration_min,
 * steps, variant}` — dieselbe Form wie {@see BikeWorkouts::build()}, damit
 * der Validator sie gleich einsetzt.
 */
final class TriathlonWorkouts
{
    public const SWIM_EASY      = 'swim_easy';
    public const SWIM_TECHNIQUE = 'swim_technique';
    public const SWIM_THRESHOLD = 'swim_threshold';
    public const SWIM_OPENER    = 'swim_opener';

    public const FTP_TEST = 'ftp_test';
    public const BRICK    = 'brick';

    /** Laufteil der Koppel: 15 min, im Taper 10 (Jan, 20.12.2026). */
    public const BRICK_RUN_MIN       = 15;
    public const BRICK_RUN_MIN_TAPER = 10;

    public function __construct(
        private readonly BikeWorkouts $bike,
        private readonly SwimWorkoutResolver $swim,
    ) {}

    /**
     * Eine Schwimmeinheit, die ungefähr `$minutes` dauert. Die Länge des
     * Hauptteils folgt aus dem Schwimmtempo des Athleten (CSS).
     */
    public function swim(string $kind, int $minutes, ?User $user, int $pool = 25): array
    {
        $minutes = max(20, $minutes);
        $css     = SwimWorkoutResolver::css($user)['sec'] ?? SwimWorkoutResolver::DEFAULT_CSS;

        [$in, $out, $title, $description] = match ($kind) {
            self::SWIM_TECHNIQUE => [200, 100, 'Schwimmen Technik',
                'Technik vor Tempo: saubere Wasserlage, lange Züge, ruhig ausatmen. Die Pull-Strecken gleichmäßig, nicht ziehen bis zur Erschöpfung.'],
            self::SWIM_THRESHOLD => [300, 200, 'Schwimmen Schwelle',
                'Die 100er an deiner Schwelle: alle gleich schnell, die letzte nicht langsamer als die erste. Kurze Pausen, sauber bleiben.'],
            self::SWIM_OPENER    => [200, 200, 'Schwimmen kurz und locker',
                'Kurz vor dem Rennen: ein paar schnelle 50er, damit sich das Wasser vertraut anfühlt. Nicht mehr.'],
            default              => [200, 100, 'Schwimmen Grundlage',
                'Gleichmäßig und locker, du solltest dich unterhalten können. Baut Ausdauer im Wasser auf, ohne die Beine zu belasten.'],
        };

        // Meter, die in die Zeit passen, nach dem Tempo der Stufe.
        $offset = SwimWorkoutResolver::INTENSITIES[$kind === self::SWIM_THRESHOLD ? 'threshold' : 'easy']['offset'];
        $meters = (int) round($minutes * 60 / (($css + $offset + 4) / 100));
        $main   = max(200, $meters - $in - $out);

        $blocks = [$this->block('warmup', $in, 'easy', label: 'Einschwimmen')];
        $blocks = array_merge($blocks, match ($kind) {
            self::SWIM_TECHNIQUE => [
                $this->block('active', 50, 'easy', reps: 6, rest: 20, drill: 'drill'),
                $this->block('active', 100, 'moderate', reps: max(2, (int) round(($main - 300) / 120)), rest: 20, drill: 'pull', equipment: ['pull_buoy']),
            ],
            self::SWIM_THRESHOLD => [
                $this->block('active', 100, 'threshold', reps: max(4, min(20, (int) round($main / 115))), rest: 15),
            ],
            self::SWIM_OPENER => [
                $this->block('active', 50, 'fast', reps: 6, rest: 30),
            ],
            default => [
                $this->block('active', 100, 'easy', reps: max(2, min(30, (int) round($main / 105))), rest: 15),
            ],
        });
        $blocks[] = $this->block('cooldown', $out, 'easy', label: 'Ausschwimmen');

        $resolved = $this->swim->resolve(new Workout([
            'type'          => Workout::TYPE_SWIM,
            'blocks'        => $blocks,
            'pool_length_m' => $pool,
        ]), $user);

        $meters = number_format($resolved['distance_m'], 0, ',', '.');

        return [
            'title'        => "{$title} {$meters} m",
            'description'  => $description,
            'intensity'    => $kind === self::SWIM_THRESHOLD ? 'medium' : 'low',
            'duration_min' => $resolved['duration_min'],
            'steps'        => $resolved['steps'],
            'variant'      => $kind,
            'distance_m'   => $resolved['distance_m'],
        ];
    }

    /** Eine Radeinheit; draußen gefahren heißt sie auch so. */
    public function bike(string $kind, int $minutes, ?int $ftp, bool $outdoor = false): array
    {
        $workout = $this->bike->build($kind, $minutes, $ftp);

        if ($kind === BikeWorkouts::EASY) {
            $workout['title']       = $outdoor ? 'Rad draußen locker' : 'Rad locker';
            $workout['description'] = $outdoor
                ? 'Draußen gleichmäßig im Grundlagenbereich. Berge ruhig hochrollen, nicht drücken — die Ausdauer wächst im lockeren Bereich.'
                : $workout['description'];
        }

        if (! $ftp && $kind !== BikeWorkouts::EASY) {
            $workout['description'] .= ' Ohne FTP gilt das Gefühl: Schwelle ist ein Tempo, das du rund eine Stunde halten könntest.';
        }

        return $workout + ['variant' => 'bike_' . $kind];
    }

    /**
     * Der 20-Minuten-FTP-Test (Jan, 20.12.2026: automatisch in der ersten
     * Woche). FTP ≈ 95 % der Durchschnittsleistung der 20 Minuten.
     */
    public function ftpTest(): array
    {
        $steps = [
            $this->bikeStep('warmup', 'Einfahren', 15, 0.50, 0.75),
            $this->bikeStep('work', 'Vorbelastung', 5, 1.00, 1.10),
            $this->bikeStep('rest', 'Locker', 5, 0.50, 0.55),
            $this->bikeStep('work', '20 min Test', 20, 0.95, 1.05),
            $this->bikeStep('cooldown', 'Ausfahren', 10, 0.60, 0.45),
        ];

        return [
            'title'        => 'FTP-Test 20 min',
            'description'  => 'Nach dem Einfahren 20 Minuten so gleichmäßig hart, wie du es gerade eben durchhältst. '
                . 'Nicht zu schnell anfangen. Deine FTP ist rund 95 % der Durchschnittsleistung — danach trägst du sie unter Ich → Rad ein, '
                . 'und alle Radeinheiten rechnen in deinen Watt.',
            'intensity'    => 'high',
            'duration_min' => 55,
            'steps'        => $steps,
            'variant'      => self::FTP_TEST,
        ];
    }

    /**
     * Die Koppel: Rad, dann direkt Laufen. Eine Einheit mit zwei Teilen
     * (`part` = bike | run an jedem Schritt).
     */
    public function brick(int $bikeMinutes, int $runMinutes, ?int $ftp, ?int $easyPaceSec, bool $outdoor = false): array
    {
        $bike = $this->bike->build(BikeWorkouts::EASY, max(40, $bikeMinutes), $ftp);
        $steps = array_map(fn ($s) => $s + ['part' => 'bike', 'outdoor' => $outdoor], $bike['steps']);

        $steps[] = [
            'type'         => 'work',
            'label'        => 'Koppellauf',
            'duration_min' => $runMinutes,
            'pace_target'  => $easyPaceSec ? PaceFormat::fromSeconds($easyPaceSec) : null,
            'zone'         => 2,
            'repetitions'  => null,
            'part'         => 'run',
        ];

        $bikeMin = (int) $bike['duration_min'];

        return [
            'title'        => "Koppel: Rad {$bikeMin} min + Lauf {$runMinutes} min",
            'description'  => ($outdoor ? 'Draußen aufs Rad, ' : 'Aufs Rad, ')
                . 'gleichmäßig im Grundlagenbereich. Danach zügig umziehen und direkt loslaufen: '
                . 'die ersten Minuten fühlen sich schwer an, das ist normal. Ruhig anlaufen, nach ein paar Minuten findest du deinen Schritt.',
            'intensity'    => 'medium',
            'duration_min' => $bikeMin + $runMinutes,
            'steps'        => $steps,
            'variant'      => self::BRICK,
            'bike_min'     => $bikeMin,
            'run_min'      => $runMinutes,
        ];
    }

    /** Der Renntag. Die Dauer ist die Zielzeit oder eine Schätzung. */
    public function race(Event $event, ?User $user, ?int $runPaceSec): array
    {
        $legs = $event->triathlonLegs() ?? ['swim_m' => 750, 'bike_km' => 20.0, 'run_km' => 5.0];

        $swimSec = (SwimWorkoutResolver::css($user)['sec'] ?? SwimWorkoutResolver::DEFAULT_CSS) * 1.08 * $legs['swim_m'] / 100;
        $bikeSec = $legs['bike_km'] / 27 * 3600;
        $runSec  = ($runPaceSec ? $runPaceSec - 10 : 330) * $legs['run_km'];
        $estimate = (int) round(($swimSec + $bikeSec + $runSec + 240) / 60);

        $fmt = fn (float $km) => rtrim(rtrim(number_format($km, 1, ',', '.'), '0'), ',');

        return [
            'title'        => $event->name ?: (TriathlonDistance::label($event->race_distance) ?? 'Triathlon'),
            'description'  => number_format($legs['swim_m'], 0, ',', '.') . ' m Schwimmen · '
                . $fmt($legs['bike_km']) . ' km Rad · ' . $fmt($legs['run_km']) . ' km Laufen. '
                . 'Ruhig ins Wasser, auf dem Rad nicht überziehen — gelaufen wird hinten raus.',
            'intensity'    => 'high',
            'duration_min' => (int) ($event->target_minutes ?: $estimate),
            'steps'        => null,
            'variant'      => 'triathlon_race',
        ];
    }

    private function block(string $type, int $m, string $intensity, int $reps = 1, int $rest = 0,
        string $drill = 'full', array $equipment = [], string $label = ''): array
    {
        return [
            'type' => $type, 'label' => $label, 'repetitions' => $reps, 'distance_m' => $m, 'rest_sec' => $rest,
            'stroke' => 'free', 'drill' => $drill, 'intensity' => $intensity, 'equipment' => $equipment,
        ];
    }

    private function bikeStep(string $type, string $label, int $minutes, float $low, float $high): array
    {
        return [
            'type'         => $type,
            'label'        => $label,
            'duration_min' => $minutes,
            'power_low'    => $low,
            'power_high'   => $high,
            'pace_target'  => null,
            'zone'         => null,
            'repetitions'  => null,
            'watts'        => null,
        ];
    }
}
