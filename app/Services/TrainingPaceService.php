<?php

namespace App\Services;

use App\Models\Event;
use App\Services\PaceFormat;
use App\Services\Vdot;

/**
 * Die konkreten Tempos, in denen ein Plan gelaufen werden soll.
 *
 * Der Planer bekam bisher eine einzige Zahl — die Schwellenpace — und sollte
 * daraus alles Übrige selbst ableiten: das Tempo für den lockeren Lauf, für
 * den langen, für die Intervalle, und vor allem das Renntempo, auf das der
 * ganze Block hinführt. Er tat das bei jeder Neuberechnung ein bisschen
 * anders, und die Zielzeit tauchte im Plan nur als Wunsch auf, nie als Pace.
 *
 * Dabei liegen die Zonen längst im Profil und stehen dem Athleten in der
 * App vor Augen. Sie hier auszurechnen und danebenzustellen, kostet nichts
 * und macht aus „zügig an der Schwelle" eine Zahl, an der man sich im
 * Training festhalten kann.
 */
class TrainingPaceService
{
    /** Sub-Schwelle: so viele Sekunden je km langsamer als T. */
    public const SUB_THRESHOLD_SEC = [5, 15];

    public function __construct(private readonly RacePredictionService $prediction) {}

    /**
     * @param  float|null   $vdot   Aus {@see VdotService::forProfile()}.
     * @param  string|null  $label  Woher der VDOT kommt — steht im Prompt daneben.
     *
     * @return array{
     *     vdot: float, vdot_label: string|null,
     *     threshold: string, easy: string, long: string, marathon: string,
     *     interval: string, repetition: string, sub_threshold: string,
     *     race_km: float|null, target_pace: string|null, target_time: string|null,
     *     predicted_pace: string|null, predicted_time: string|null,
     *     delta_sec: int|null, verdict: string|null
     * }|null
     */
    public function forEvent(Event $event, ?float $vdot, ?string $label = null): ?array
    {
        if (! $vdot || $vdot <= 0) {
            return null;
        }

        // Daniels' Intensitäten aus Vdot — dieselben, aus denen
        // RunnerProfile::calculatePaceZones() die Zonen der App rechnet.
        $long = [Vdot::paceAt($vdot, Vdot::LONG[0]), Vdot::paceAt($vdot, Vdot::LONG[1])];

        $paces = [
            'vdot'       => round($vdot, 1),
            'vdot_label' => $label,
            'threshold'  => $this->pace(Vdot::paceAt($vdot, Vdot::THRESHOLD)),
            'easy'       => $this->range(Vdot::paceAt($vdot, Vdot::EASY[0]), Vdot::paceAt($vdot, Vdot::EASY[1])),
            'long'       => $this->range(...$long),
            'marathon'   => $this->pace(Vdot::raceSeconds($vdot, 42195) / 42.195),
            'interval'   => $this->range(Vdot::paceAt($vdot, Vdot::INTERVAL[0]), Vdot::paceAt($vdot, Vdot::INTERVAL[1])),
            'repetition' => $this->pace(Vdot::paceAt($vdot, Vdot::REPETITION)),
            // Norwegisches Modell: knapp unter der Schwelle, T + 5 bis 15 s
            // je km. Ohne Laktatmessung ist die Pace (mit Pulsdeckel) die
            // Kontrolle — Entscheidung vom 25.10.2026.
            'sub_threshold' => $this->range(
                Vdot::paceAt($vdot, Vdot::THRESHOLD) + self::SUB_THRESHOLD_SEC[0],
                Vdot::paceAt($vdot, Vdot::THRESHOLD) + self::SUB_THRESHOLD_SEC[1],
            ),
            // Für eigene Workouts (Builder): die Zonen, wie der Builder sie
            // meint ({@see Vdot::ZONE_TARGET}), und die Renntempi aus der
            // heutigen Form (Jan, 08.12.2026). Über diese Schlüssel folgen
            // eingeplante Workouts einer neuen Schwelle ({@see PaceRefresh}).
            'zone1'      => $this->pace(Vdot::paceAt($vdot, Vdot::ZONE_TARGET[1])),
            'zone2'      => $this->pace(Vdot::paceAt($vdot, Vdot::ZONE_TARGET[2])),
            'zone3'      => $this->pace(Vdot::paceAt($vdot, Vdot::ZONE_TARGET[3])),
            'zone4'      => $this->pace(Vdot::paceAt($vdot, Vdot::ZONE_TARGET[4])),
            'zone5'      => $this->pace(Vdot::paceAt($vdot, Vdot::ZONE_TARGET[5])),
            'form5k'     => $this->pace(Vdot::raceSeconds($vdot, 5000) / 5),
            'form10k'    => $this->pace(Vdot::raceSeconds($vdot, 10000) / 10),
            'form_half'  => $this->pace(Vdot::raceSeconds($vdot, 21097.5) / 21.0975),
            // Der numerische Wert für alles, was mit Distanzen rechnet —
            // die Leiter der langen Läufe zum Beispiel.
            'long_sec'   => (int) round(($long[0] + $long[1]) / 2),
        ];

        $km = $this->raceKm($event);

        // Ohne Zieldistanz (Backyard) gibt es kein Renntempo — dort zählt
        // Durchhalten, nicht Zeit.
        if ($km === null) {
            return $paces + [
                'race_km'        => null,
                'target_pace'    => null,
                'target_time'    => null,
                'predicted_pace' => null,
                'predicted_time' => null,
                'target_sec'     => null,
                'predicted_sec'  => null,
                'delta_sec'      => null,
                'verdict'        => null,
            ];
        }

        $predicted   = $this->prediction->forVdot($vdot, $event->race_distance, $km);
        $targetSec   = ($event->target_time_hours * 60 + $event->target_time_minutes) * 60;
        $targetPace  = $targetSec > 0 ? $targetSec / $km : null;

        // Positiv heisst: das Ziel ist schneller als die heutige Form.
        $deltaSec = $targetPace !== null && $predicted
            ? (int) round(($predicted['total_sec'] / $km) - $targetPace)
            : null;

        return $paces + [
            'race_km'        => round($km, 3),
            // Zielpace wird abgerundet — siehe PaceFormat::target().
            'target_pace'    => $targetPace !== null ? PaceFormat::target($targetPace) : null,
            'target_time'    => $targetSec > 0 ? $this->clock($targetSec) : null,
            'predicted_pace' => $predicted['pace'] ?? null,
            'predicted_time' => $predicted['time'] ?? null,
            // Als Zahl für die Renntempo-Rampe im Gerüst (siehe
            // PlanContextBuilder::rampRacePace()).
            'target_sec'     => $targetPace,
            'predicted_sec'  => $predicted ? $predicted['total_sec'] / $km : null,
            'delta_sec'      => $deltaSec,
            'verdict'        => $deltaSec === null ? null : $this->verdict($deltaSec),
        ];
    }

    /**
     * Der Abschnitt für den Prompt. Bewusst als Tabelle mit Zahlen — „locker
     * in Zone 2" ist eine Absicht, „5:08–5:43 min/km" ist eine Anweisung.
     */
    /**
     * @param  array|null  $longRuns  Ergebnis von {@see LongRunPlanService::forEvent()}
     */
    public function toPromptSection(array $p, ?array $longRuns = null): string
    {
        $lines = [
            "- ZIELRENNTEMPO (darauf führt der Plan hin): " . ($p['target_pace'] ? "{$p['target_pace']} min/km" : 'keine Zielzeit hinterlegt'),
            "- VDOT: {$p['vdot']}" . ($p['vdot_label'] ? " ({$p['vdot_label']})" : ''),
            "- Schwelle (T, Daniels): {$p['threshold']} min/km",
            "- Marathontempo (M) aus der heutigen Form: {$p['marathon']} min/km",
            "- Locker / Grundlage (E, Zone 2): {$p['easy']} min/km",
            "- Langer Lauf (E): {$p['long']} min/km",
            "- Intervalle (I, 3–5 min Belastung): {$p['interval']} min/km",
            "- Kurze schnelle Wiederholungen (R, 200–400 m): {$p['repetition']} min/km",
        ];

        $text = "\n\n**Trainingstempi nach Daniels (aus dem VDOT berechnet — benutze DIESE Zahlen in pace_target und description, erfinde keine eigenen):**\n"
            . implode("\n", $lines);

        if ($p['target_pace']) {
            $text .= "\nFür Abschnitte im Renntempo gilt das Zielrenntempo {$p['target_pace']} min/km, nicht das Dauertempo.";
        }

        if ($p['predicted_time'] && $p['target_time']) {
            $delta = $p['delta_sec'];
            $sign  = $delta > 0 ? "{$delta} s/km schneller als die heutige Form" : abs($delta) . ' s/km langsamer als die heutige Form';

            $text .= "\n\n**Ziel gegen Ist:** Zielzeit {$p['target_time']} ({$p['target_pace']} min/km) — "
                . "aus dem aktuellen VDOT ergibt sich {$p['predicted_time']} ({$p['predicted_pace']} min/km). "
                . "Das Ziel verlangt also ein Renntempo, das {$sign} ist.\n"
                . "Einordnung: " . $this->combinedVerdict($p, $longRuns);
        }

        return $text;
    }

    /**
     * Das EINE Urteil über die Frage „ist das Ziel realistisch".
     *
     * Es gab davon zwei. Der Tempo-Vergleich sah nur die Schwellenpace und
     * schrieb „Das Ziel passt zur heutigen Form"; die Leiter der langen
     * Läufe sah nur die Ausdauer und schrieb im selben Prompt „Mit dieser
     * Vorbereitung ist die Zielzeit unwahrscheinlich". Beides stand als
     * Tatsache da, ohne Rangfolge. Das Modell musste sich für eines
     * entscheiden — und schrieb mal das eine, mal das andere in die
     * description. Für den Athleten sah das aus wie ein Fehler, und es war
     * auch einer: unserer.
     *
     * Tempo und Ausdauer sind zwei Voraussetzungen. Fehlt die Ausdauer, ist
     * das Ziel unerreichbar, egal wie gut die Schwellenpace aussieht — die
     * Leiter hat deshalb Vorrang.
     */
    private function combinedVerdict(array $p, ?array $longRuns): string
    {
        $paceVerdict = $p['verdict'];

        // Ohne Leiter oder mit tragender Leiter zählt der Tempo-Vergleich.
        if (! $longRuns || ! array_key_exists('reachable', $longRuns) || $longRuns['reachable']) {
            return $paceVerdict;
        }

        $peak  = $longRuns['peak_km'] ?? null;
        $ideal = $longRuns['ideal_peak_km'] ?? null;

        if (! $peak || ! $ideal) {
            return $paceVerdict;
        }

        return "Das Tempo trägt, die Ausdauer noch nicht. Aus dem VDOT allein wäre die Zielzeit erreichbar, "
            . "aber der lange Lauf kommt bis zum Renntag nur auf {$peak} km statt der nötigen {$ideal} km. "
            . "Der begrenzende Faktor ist also die Distanz, nicht die Geschwindigkeit. "
            . "Plane das Renntempo weiter konsequent, aber sage dem Athleten in der description des längsten Laufs "
            . "offen, dass die Zielzeit mit dieser Vorbereitung unwahrscheinlich ist und die letzten Kilometer hart "
            . "werden. Nicht beschönigen, und nicht mit mehr Umfang gegensteuern — dafür ist die Zeit zu knapp.";
    }

    /** Wie ambitioniert das Ziel gemessen an der heutigen Form ist. */
    private function verdict(int $deltaSec): string
    {
        return match (true) {
            $deltaSec >  25 => 'Das Ziel liegt deutlich über der heutigen Form. Sage im description der Schlüsseleinheiten offen, was dafür nötig wäre, und plane das spezifische Renntempo trotzdem konsequent — aber ohne den Umfang zu überziehen.',
            $deltaSec >   8 => 'Das Ziel ist ambitioniert, aber erreichbar. Die Einheiten am Renntempo sind der Hebel: plane sie regelmäßig und schütze sie durch genug lockeres Volumen.',
            $deltaSec >= -8 => 'Das Ziel passt zur heutigen Form. Halte den Block stabil, setze auf spezifisches Renntempo und riskiere keine Formeinbrüche durch zu viel Härte.',
            default         => 'Das Ziel ist konservativ — die heutige Form trägt mehr. Weise in der description einer Schlüsseleinheit darauf hin, dass ein ehrgeizigeres Ziel realistisch wäre, und plane das Renntempo eher am oberen Ende.',
        };
    }

    /** Zieldistanz in Kilometern, oder null beim Backyard. */
    private function raceKm(Event $event): ?float
    {
        if ($event->isBackyard()) {
            return null;
        }

        return RacePredictionService::ANCHORS[$event->race_distance]['km']
            ?? ($event->distance_km > 0 ? (float) $event->distance_km : null);
    }

    private function pace(float $secondsPerKm): string
    {
        return PaceFormat::fromSeconds($secondsPerKm);
    }

    private function range(float $from, float $to): string
    {
        return $this->pace($from) . '–' . $this->pace($to);
    }

    private function clock(int $sec): string
    {
        $h = intdiv($sec, 3600);
        $m = intdiv($sec % 3600, 60);

        return $h > 0 ? sprintf('%d:%02d Std', $h, $m) : "{$m} Min";
    }
}
