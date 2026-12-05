<?php

namespace App\Services\Suunto;

use App\Models\TrainingSession;
use App\Services\Watch\AppleWorkoutWriter;
use RuntimeException;
use ZipArchive;

/**
 * Eine Laufeinheit als SuuntoPlus Guide (Guide-Beschreibung von
 * apizone.suunto.com, Stand 02.12.2026).
 *
 * Gelesen wird wie bei Garmin und der Apple Watch, damit drei Uhren eine
 * Einheit gleich verstehen: eine Strecke ist die Ansage (`stepDistance`),
 * sonst die Zeit (`stepDuration`), ein offener Abschnitt endet mit der
 * Rundentaste (`manualLap`). Gleiche Wiederholungszahl hintereinander = ein
 * `repeat`. Zielpace auf allem außer Pausen, eine einzelne Pace ±5 %.
 *
 * **Jeder Abschnitt setzt eine Runde** (`createManualLap`): dann passen die
 * Runden 1:1 zu den Abschnitten, und Soll/Ist (`WorkoutExecution`) kann
 * zuordnen.
 *
 * Uhren zeigen nur einen kleinen Zeichensatz — Umlaute werden ausgeschrieben
 * (ä → ae), alles andere fällt weg. Titel höchstens 13 Zeichen.
 */
class SuuntoGuideBuilder
{
    public const OWNER = 'Zone3';

    /** Laufen in Suuntos Liste der Sportarten. */
    public const ACTIVITY_RUNNING = 1;

    /** Suunto nimmt höchstens 1000 Schritte. */
    public const MAX_STEPS = 1000;

    public function __construct(private readonly AppleWorkoutWriter $steps) {}

    public static function supports(TrainingSession $session): bool
    {
        return AppleWorkoutWriter::supports($session);
    }

    public static function externalId(TrainingSession $session): string
    {
        return 'zone3-session-' . $session->id;
    }

    /** @return array<string, mixed> der Inhalt von guide.json */
    public function forSession(TrainingSession $session): array
    {
        $count = 0;
        $steps = $this->blocks(array_values($this->steps->stepsFor($session)), $count);
        $steps[] = ['type' => 'fields', 'title' => 'Geschafft', 'fields' => [['type' => 'text', 'value' => 'Gut gemacht!']]];

        if ($count > self::MAX_STEPS) {
            throw new RuntimeException("Guide hat {$count} Schritte, Suunto nimmt höchstens " . self::MAX_STEPS . '.');
        }

        $date  = $session->planned_date->format('Y-m-d');
        $title = self::text($session->titleWithDayPart() ?: 'Training', 60) ?: 'Training';
        $about = self::text((string) $session->description, 256);

        return [
            'type'             => 'sequence',
            'name'             => $title,
            'description'      => $about !== '' ? $about : $title,
            'shortDescription' => self::text($this->short($session), 23) ?: 'Zone3',
            'owner'            => self::OWNER,
            'url'              => rtrim((string) config('app.url'), '/') . '/plan',
            'activities'       => [self::ACTIVITY_RUNNING],
            'usage'            => 'workout',
            'localDate'        => $date,
            'externalId'       => self::externalId($session),
            'steps'            => $steps,
        ];
    }

    /** Die ZIP-Datei, die Suunto erwartet: guide.json und icon.png (300 × 300). */
    public function zip(array $guide): string
    {
        $path = tempnam(sys_get_temp_dir(), 'suunto-guide');
        $zip  = new ZipArchive();

        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Guide-ZIP ließ sich nicht anlegen.');
        }

        $zip->addFromString('guide.json', json_encode($guide, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
        $zip->addFile(resource_path('brand/suunto/guide-icon.png'), 'icon.png');
        $zip->close();

        $bytes = (string) file_get_contents($path);
        @unlink($path);

        return $bytes;
    }

    /** Was auf der Uhr unter dem Namen steht: „8,4 km · 45 min“. */
    private function short(TrainingSession $session): string
    {
        $parts = [];
        if ($session->distance_km > 0) {
            $parts[] = str_replace('.', ',', (string) round((float) $session->distance_km, 1)) . ' km';
        }
        if ($session->duration_min > 0) {
            $parts[] = (int) round((float) $session->duration_min) . ' min';
        }

        return implode(' - ', $parts);
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     * @return list<array<string, mixed>>
     */
    private function blocks(array $steps, int &$count): array
    {
        $out = [];

        for ($i = 0; $i < count($steps); $i++) {
            $reps  = max(1, (int) ($steps[$i]['repetitions'] ?? 1));
            $group = [$steps[$i]];

            while ($reps > 1 && isset($steps[$i + 1]) && (int) ($steps[$i + 1]['repetitions'] ?? 1) === $reps) {
                $group[] = $steps[++$i];
            }

            if ($reps === 1) {
                $out[] = $this->step($group[0], inRepeat: false);
                $count++;
                continue;
            }

            $out[] = [
                'type'  => 'repeat',
                'times' => $reps,
                'steps' => array_map(fn ($s) => $this->step($s, inRepeat: true), $group),
            ];
            $count += 1 + count($group) * $reps;
        }

        return $out;
    }

    /** @param array<string, mixed> $step */
    private function step(array $step, bool $inRepeat): array
    {
        $type   = $step['type'] ?? 'work';
        $title  = match ($type) {
            'warmup'           => 'Einlaufen',
            'cooldown'         => 'Auslaufen',
            'rest', 'recovery' => 'Pause',
            default            => $inRepeat ? 'Intervall' : 'Belastung',
        };
        // Pace auf allem außer Pausen, auch Ein- und Auslaufen (Jan, 05.12.2026).
        $isWork = ! in_array($type, ['rest', 'recovery'], true);
        $meters = (int) ($step['distance_m'] ?? 0);
        $sec    = (int) round(((float) ($step['duration_min'] ?? 0)) * 60);
        $open   = ! empty($step['open']) || ($meters <= 0 && $sec <= 0);
        $range  = $isWork ? AppleWorkoutWriter::paceRange($step['pace_target'] ?? null) : null;

        $fields = [];
        if ($range) {
            $fields[] = ['type' => 'targetPace', 'min' => round($range[0], 4), 'max' => round($range[1], 4)];
        }
        $fields[] = ['type' => 'pace'];
        $fields[] = ['type' => 'heartRate'];

        [$condition, $amount] = match (true) {
            $open       => [['type' => 'manualLap'], 'bis Lap-Taste'],
            $meters > 0 => [['type' => 'stepDistance', 'value' => (float) $meters], self::meters($meters)],
            default     => [['type' => 'stepDuration', 'value' => (float) $sec], self::duration($sec)],
        };

        if ($open) {
            $fields[] = ['type' => 'text', 'value' => 'Weiter mit Lap-Taste'];
        } elseif ($meters > 0) {
            $fields[] = ['type' => 'stepDistanceCountdown', 'value' => (float) $meters];
        } else {
            $fields[] = ['type' => 'stepDurationCountdown', 'value' => (float) $sec];
        }

        $pace = $range ? ' in ' . self::pace($range[1]) . '-' . self::pace($range[0]) : '';

        return [
            'type'            => 'fields',
            'title'           => $title,
            'createManualLap' => true,
            'notification'    => ['title' => $title, 'text' => self::text($amount . $pace, 54)],
            'fields'          => $fields,
            'transitions'     => [['condition' => $condition]],
        ];
    }

    private static function meters(int $m): string
    {
        return $m >= 1000 && $m % 100 === 0 ? str_replace('.', ',', (string) ($m / 1000)) . ' km' : $m . ' m';
    }

    private static function duration(int $sec): string
    {
        return $sec % 60 === 0 ? intdiv($sec, 60) . ' min' : sprintf('%d:%02d min', intdiv($sec, 60), $sec % 60);
    }

    /** Geschwindigkeit in m/s → „4:05“ (pro km). */
    private static function pace(float $speed): string
    {
        $s = (int) round(1000 / $speed);

        return sprintf('%d:%02d', intdiv($s, 60), $s % 60);
    }

    /** Auf den Zeichensatz der Uhren gebracht und gekürzt. */
    public static function text(string $text, int $max): string
    {
        $text = strtr($text, [
            'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss',
            '×' => 'x', '–' => '-', '—' => '-', '·' => '-', '„' => '"', '“' => '"', '”' => '"', '‚' => "'", '‘' => "'", '’' => "'",
            '…' => '...', "\u{00A0}" => ' ', "\u{202F}" => ' ',
        ]);
        $text = preg_replace('/\s+/u', ' ', $text);
        $text = (string) preg_replace('/[^A-Za-z0-9 !"#$%&\'()*+,\-.\/:;<=>?|°]/u', '', (string) $text);

        return trim(mb_substr(trim($text), 0, $max, 'UTF-8'));
    }
}
