<?php

namespace App\Services\AI;

use Illuminate\Support\Facades\Log;
use App\Services\PaceFormat;

/**
 * Die Schwellenpace aus den letzten Läufen. Pace-Zonen rechnet der VDOT
 * (`RunnerProfile`), die frühere Zonen- und Profilschätzung per Modell hatte
 * keinen Aufrufer mehr und ist am 04.12.2026 entfernt worden.
 */
class AthleteProfileService
{
    use TalksToOpenAI;

    /** Unterhalb dieser Dauer ist eine Runde kein Belastungsintervall, sondern eine Steigerung. */
    private const WORK_LAP_MIN_SECONDS = 90;

    /** Nur so viele Einheiten bekommen ihre Intervalle mitgeliefert. */
    private const MAX_DETAILED = 8;

    /** Plausible Grenzen einer Schwellenpace in Minuten je Kilometer. */
    private const PACE_MIN = 2.5;
    private const PACE_MAX = 12.0;

    /**
     * Schätzt die Schwellenpace (LT2) aus den letzten Läufen.
     *
     * Was hier NICHT passiert: die Herzfrequenz als Filter benutzen. Der
     * Ø-Puls einer Intervalleinheit liegt strukturell unter der LTHR, weil
     * Einlaufen und Trabpausen mitgemittelt werden — genau die wertvollste
     * Einheit sähe damit am unwichtigsten aus. Stattdessen bekommt das Modell
     * die einzelnen Belastungsintervalle, in denen Pace und Puls tatsächlich
     * etwas über die Schwelle aussagen.
     *
     * @param  array<int,array<string,mixed>>  $activities  Vollständige Aktivitätszeilen inkl. laps.
     * @return array{pace: float, range: ?string, confidence: string, evidence: list<string>}|null
     */
    public function calculateThresholdPaceWithAI(array $activities, ?int $lthr = null): ?array
    {
        if (empty($activities)) {
            return null;
        }

        $lines    = [];
        $detailed = 0;

        foreach ($activities as $activity) {
            if (($activity['average_speed'] ?? 0) <= 0 || ($activity['distance'] ?? 0) < 3000) {
                continue;
            }

            $distanceKm  = $activity['distance'] / 1000;
            $durationMin = ($activity['moving_time'] ?? 0) / 60;
            $avgHr       = $activity['average_heartrate'] ?? null;
            $maxHr       = $activity['max_heartrate'] ?? null;

            $hrBits = [];
            if ($avgHr) $hrBits[] = 'Ø-Puls ' . (int) $avgHr . ' bpm';
            if ($maxHr) $hrBits[] = 'Max ' . (int) $maxHr . ' bpm';

            $line = sprintf(
                '- [%s] %s: %.2f km, %.0f min, Ø-Pace %s min/km%s',
                $this->activityDate($activity),
                $activity['name'] ?? 'Lauf',
                $distanceKm,
                $durationMin,
                PaceFormat::fromSpeed($activity['average_speed']),
                $hrBits ? ', ' . implode(', ', $hrBits) : ', keine Pulsdaten',
            );

            // Die Belastungsintervalle. Ohne sie sieht das Modell von einer
            // Einheit "4x 8 Min Schwelle" nur einen Mischwert aus Intervallen,
            // Trabpausen und Einlaufen — und damit eine Pace, die niemand
            // gelaufen ist.
            if ($detailed < self::MAX_DETAILED) {
                $work = $this->workIntervals($activity);
                if ($work !== []) {
                    $line .= "\n    Belastungsintervalle: " . implode(' | ', $work);
                    $detailed++;
                }
            }

            $lines[] = $line;
        }

        if (empty($lines)) {
            return null;
        }

        $activitiesText = implode("\n", $lines);

        // Die LTHR ist selbst eine Schaetzung — sie stand hier als Tatsache,
        // und jede Abweichung davon wurde dem Athleten angelastet statt dem
        // Referenzwert.
        $lthrText = $lthr
            ? "Hinterlegte LTHR: {$lthr} bpm. Das ist ein geschätzter Richtwert, kein gemessener. "
                . "Passt er zu keiner Einheit in der Liste, ist eher der Wert zu hoch angesetzt "
                . "als der Athlet zu langsam — sage das dann in der Begründung."
            : 'Keine LTHR hinterlegt.';

        $prompt = <<<PROMPT
Du bist Sportwissenschaftler mit Schwerpunkt Laktatschwellen-Diagnostik.

**Aufgabe:** Schätze die Schwellenpace (LT2) dieses Athleten.

**Definition:** Die Laufgeschwindigkeit an der oberen Schwelle — eine hohe, kontrollierte
Belastung, die je nach Athlet etwa 30 bis 60 Minuten haltbar ist. Die Dauer ist
individuell und keine feste Regel.

**Herzfrequenz richtig lesen:**
{$lthrText}
- Die HF ist ein Hinweis, kein Filter. Eine Einheit unterhalb der LTHR kann sehr wohl
  Schwellenarbeit gewesen sein.
- Der Ø-Puls einer ganzen Einheit ist bei Intervalltraining wertlos: Einlaufen,
  Trabpausen und Auslaufen ziehen ihn nach unten. Vergleiche ihn NIE direkt mit der LTHR.
- Wo "Belastungsintervalle" angegeben sind, zählen ausschließlich diese Werte.
- Cardiac Drift, Hitze, Ermüdung, Koffein und optische Messfehler verfälschen die HF.

**Gewichtung der Einheiten:**
1. Am wichtigsten: gezielte Schwellenintervalle, Tempoläufe, 20–60 min zusammenhängend
   hart, Wettkämpfe zwischen 5 km und Halbmarathon.
2. Wichtig: progressive Läufe, längere Intervalle ab 5 min.
3. Mittel: zügige Dauerläufe.
4. Kaum: lockere Dauerläufe, Recovery.
5. Gar nicht: Ultras, Backyards und sehr lange langsame Läufe. Deren Pace sagt über die
   Schwelle nichts aus — rechne sie AUF KEINEN FALL hoch.

**Wettkämpfe** sind starke Ankerpunkte. Ein Halbmarathon liegt meist etwas unter der
Schwellenpace, aber der Abstand ist individuell — benutze keine feste Prozentregel.

**Zeitliche Nähe** zählt, aber nach einem Ultra oder Marathon ist die Leistung
vorübergehend gedrückt; werte solche Wochen nicht als Rückschritt.

**Wenn die Daten es nicht hergeben:** erfinde keine Genauigkeit. Gib den plausibelsten
Bereich an und setze "confidence" ehrlich. Ein fehlender Anker im Bereich von 30–60
Minuten nahe der Schwelle bedeutet "low".

Keine einfache Durchschnittsbildung, keine lineare HF-zu-Pace-Umrechnung, keine
Schätzung aus einer einzigen Einheit.

**Aktivitäten (neueste zuerst):**
{$activitiesText}

Antworte ausschließlich mit diesem JSON:
{"threshold_pace":"M:SS","range":"M:SS-M:SS","confidence":"high|medium|low","evidence":["kurze Begründung","..."]}
PROMPT;

        $text = $this->ai->chat('threshold_pace', [
            ['role' => 'system', 'content' => 'Du bist ein präziser Sportwissenschaftler. Antworte ausschließlich mit JSON.'],
            ['role' => 'user',   'content' => $prompt],
        ], 0.1, 3000, model: $this->ai->mid(), background: true);

        $json = $this->ai->jsonObject($text);
        $pace = isset($json['threshold_pace']) ? $this->paceStringToFloat((string) $json['threshold_pace']) : null;

        if ($pace === null) {
            Log::warning('Threshold pace AI parse failed', ['text' => $text]);
            return null;
        }

        // Eine Zahl ausserhalb jeder Plausibilitaet ist keine Schaetzung,
        // sondern ein Fehler — und sie wuerde alle Pace-Zonen mitreissen.
        if ($pace < self::PACE_MIN || $pace > self::PACE_MAX) {
            Log::warning('Threshold pace outside plausible range', ['pace' => $pace]);
            return null;
        }

        $confidence = strtolower((string) ($json['confidence'] ?? 'medium'));
        if (! in_array($confidence, ['high', 'medium', 'low'], true)) {
            $confidence = 'medium';
        }

        $evidence = is_array($json['evidence'] ?? null)
            ? array_values(array_filter(array_map('trim', array_map('strval', $json['evidence']))))
            : [];

        Log::info('Threshold pace calculated', [
            'lthr'       => $lthr,
            'pace'       => $json['threshold_pace'],
            'confidence' => $confidence,
            'activities' => count($lines),
            'detailed'   => $detailed,
        ]);

        return [
            'pace'       => $pace,
            'range'      => ! empty($json['range']) ? (string) $json['range'] : null,
            'confidence' => $confidence,
            'evidence'   => array_slice($evidence, 0, 4),
        ];
    }

    /**
     * Die Belastungsintervalle einer Einheit.
     *
     * Als Belastung gilt eine Runde, die schneller lief als die Einheit im
     * Schnitt und lang genug war, um etwas auszusagen. Ein Dauerlauf ohne
     * Struktur liefert damit nichts — richtig so, dort ist der Mittelwert
     * bereits die ganze Wahrheit.
     *
     * @return list<string>
     */
    private function workIntervals(array $activity): array
    {
        $laps = $activity['laps'] ?? null;
        if (! is_array($laps) || count($laps) < 3) {
            return [];
        }

        $avgSecPerKm = 1000 / $activity['average_speed'];
        $work        = [];

        foreach ($laps as $lap) {
            $meters  = (float) ($lap['distance'] ?? 0);
            $seconds = (int) ($lap['moving_time'] ?? $lap['elapsed_time'] ?? 0);

            if ($meters <= 0 || $seconds < self::WORK_LAP_MIN_SECONDS) {
                continue;
            }

            $secPerKm = $seconds / ($meters / 1000);

            // Drei Prozent Vorsprung auf den Schnitt der Einheit: genug, um
            // Trabpausen und Auslaufen auszuschliessen, wenig genug, um einen
            // gleichmaessigen Tempolauf noch als Belastung zu erkennen.
            if ($secPerKm > $avgSecPerKm * 0.97) {
                continue;
            }

            $entry = sprintf('%.0f min @ %s', $seconds / 60, $this->secondsToPace($secPerKm));
            if (! empty($lap['average_heartrate'])) {
                $entry .= ' (' . (int) $lap['average_heartrate'] . ' bpm)';
            }

            $work[] = $entry;
        }

        // Ist alles schneller als der Schnitt, war es kein Intervalltraining,
        // sondern eine Messeigenheit — dann lieber nichts sagen.
        return count($work) >= 2 && count($work) <= 20 ? $work : [];
    }

    private function activityDate(array $activity): string
    {
        $raw = $activity['start_date'] ?? null;
        if (! $raw) {
            return '—';
        }

        return is_string($raw) ? substr($raw, 0, 10) : date('Y-m-d', strtotime((string) $raw));
    }

    private function secondsToPace(float $seconds): string
    {
        return PaceFormat::fromSeconds($seconds);
    }

    /**
     * Convert "M:SS" pace string to float minutes (e.g. "5:23" → 5.3833...)
     */
    protected function paceStringToFloat(string $pace): ?float
    {
        if (!preg_match('/^(\d+):(\d{2})$/', trim($pace), $m)) {
            return null;
        }
        return (int)$m[1] + (int)$m[2] / 60;
    }
}
