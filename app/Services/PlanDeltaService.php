<?php

namespace App\Services;

use App\Models\TrainingSession;
use Illuminate\Support\Collection;

/**
 * Welche Tage muss die Neuberechnung überhaupt anfassen?
 *
 * Bis hierher: alle. Eine Neuberechnung löschte jede geplante Einheit und
 * liess das Modell den gesamten Rest neu erfinden — auch die Tage, an denen
 * sich nichts geändert hatte. Weil ein Sprachmodell nicht deterministisch
 * ist, kam dort jedes Mal etwas anderes heraus: derselbe Donnerstag trug
 * mal 8 km locker, mal 10, mal einen anderen Titel.
 *
 * Das Gerüst dagegen IST deterministisch. Es entsteht aus Verfügbarkeit,
 * Renndistanz, Wiedereinstiegs-Stufe und der Leiter der langen Läufe — alles
 * Grössen, die sich nicht von selbst ändern. Wenn ein Tag im neuen Gerüst
 * denselben Slot trägt wie im alten und dort bereits eine Einheit steht,
 * gibt es nichts neu zu erfinden.
 *
 * Übrig bleiben die Tage, die wirklich anders werden. Nur die wandern in den
 * Prompt. Sind es keine, entfällt der Aufruf beim Modell ganz.
 */
class PlanDeltaService
{
    /**
     * Wie weit eine Einheit von ihrem Zielumfang abweichen darf, bevor der
     * Tag als geändert gilt.
     *
     * Dieselben Werte, die der Validator anlegt — und das ist keine
     * Kosmetik: Wäre der Vergleich hier strenger, würde er genau die
     * Einheiten als veraltet melden, die der Validator gerade erst
     * durchgewunken hat. Die Folge wäre eine Schleife, in der jede
     * Neuberechnung wieder das Modell ruft.
     */
    private const LONG_RUN_TOLERANCE = 0.10;
    private const RUN_TOLERANCE      = 0.30;

    /**
     * @param  array                             $skeleton  Das frisch gebaute Gerüst
     * @param  Collection<int,TrainingSession>   $existing  Die aktuell geplanten Einheiten
     * @param  string|null                       $comebackMark  Der Wiedereinstieg, der jetzt gilt
     *         ({@see PlanContext::comebackMark()})
     *
     * @param  string|null  $volumeMark  Die Stufe der Wochenkurve, die jetzt gilt
     *         ({@see PlanContext::volumeMark()}, null = normal)
     * @param  string|null  $volumeFrom  Ab diesem Tag zählt die Stufe (Montag der
     *         nächsten Woche: die laufende bleibt, wie sie steht)
     *
     * @param  (callable(string): ?string)|null  $feelMark  Die Wirkung der Wochenantwort je Tag
     *         ({@see PlanContext::weekFeelMark()})
     *
     * @param  (callable(string): ?string)|null  $startMark  Der Startumfang je Tag
     *         ({@see PlanContext::startMark()}, „Dein Plan steht“)
     *
     * @return array{keep: list<string>, stale: list<string>}
     */
    public function split(array $skeleton, Collection $existing, ?string $comebackMark = null, ?string $volumeMark = null, ?string $volumeFrom = null, ?callable $feelMark = null, ?callable $startMark = null): array
    {
        $byDate = $existing
            ->filter(fn ($s) => $s->planned_date !== null)
            ->groupBy(fn ($s) => $s->planned_date->format('Y-m-d'));

        $keep  = [];
        $stale = [];

        foreach ($skeleton['days'] ?? [] as $date => $day) {
            // Abgeschlossene und abgesagte Tage gehören dem Athleten; die
            // Neuberechnung hat dort ohnehin nichts zu suchen.
            if (! empty($day['finalized'])) {
                continue;
            }

            $sessions = $byDate->get($date);

            // Noch nichts da — der Tag muss geschrieben werden.
            if ($sessions === null || $sessions->isEmpty()) {
                $stale[] = $date;
                continue;
            }

            // Geschrieben während eines Wiedereinstiegs, der nicht mehr gilt:
            // Art und Umfang passen oft noch (20 min locker), Titel und Text
            // aber nicht („Sanft wieder anlaufen … nur symptomfrei starten“
            // stand am 23.12.2026 bei Jan, zehn Tage nach einem Kranktag und
            // längst wieder im Training). Gepinnte bleiben.
            if ($sessions->contains(fn ($s) => $s->pinned_at === null
                && $s->comeback_key !== null
                && $s->comeback_key !== $comebackMark)) {
                $stale[] = $date;
                continue;
            }

            // Auf eine andere Stufe der Wochenkurve gebaut (Vorsichtig ·
            // Normal · Mutig): die 30 % Luft unten ließen die Woche sonst fast
            // immer stehen, obwohl der Athlet „ab nächster Woche“ eine andere
            // Stufe gewählt hat. Nur ab `$volumeFrom`, nur ungepinnte Läufe.
            if ($volumeFrom !== null && $date >= $volumeFrom
                && $sessions->contains(fn ($s) => $s->pinned_at === null
                    && in_array($s->type, \App\Models\TrainingSession::RUN_TYPES, true)
                    && ($s->volume_step ?? null) !== $volumeMark)) {
                $stale[] = $date;
                continue;
            }

            // Auf eine andere Wochenantwort gebaut („Wie war deine Woche?“):
            // wie bei der Stufe ließen die 30 % Luft die Woche sonst stehen.
            if ($feelMark !== null) {
                $mark = $feelMark($date);
                if ($sessions->contains(fn ($s) => $s->pinned_at === null
                    && in_array($s->type, \App\Models\TrainingSession::RUN_TYPES, true)
                    && ($s->week_feel ?? null) !== $mark)) {
                    $stale[] = $date;
                    continue;
                }
            }

            // Auf einen anderen Startumfang gebaut (gewählt auf „Dein Plan
            // steht“): die 30 % Luft ließen eine kleinere Woche sonst stehen.
            if ($startMark !== null) {
                $mark = $startMark($date);
                if ($sessions->contains(fn ($s) => $s->pinned_at === null
                    && in_array($s->type, \App\Models\TrainingSession::RUN_TYPES, true)
                    && $s->workout_variant !== \App\Services\Run\RunWorkouts::INTRO
                    && ($s->start_km ?? null) !== $mark)) {
                    $stale[] = $date;
                    continue;
                }
            }

            if ($this->matches($day, $sessions)) {
                $keep[] = $date;
            } else {
                $stale[] = $date;
            }
        }

        // Einheiten an Tagen, die das Gerüst gar nicht mehr kennt (Fenster
        // verschoben, Verfügbarkeit geändert), fallen weg — der Validator
        // verwirft sie ohnehin.
        return ['keep' => $keep, 'stale' => $stale];
    }

    /**
     * Trägt der Tag noch das, was das Gerüst dort vorsieht?
     *
     * @param  Collection<int,TrainingSession>  $sessions
     */
    private function matches(array $day, Collection $sessions): bool
    {
        // Ein Lauf, dessen Beschreibung noch eigene Minuten oder Paces nennt,
        // stammt von vor dem Katalog und widerspricht seinem Ablauf — er wird
        // neu geschrieben. Gepinnte bleiben: die hat der Athlet gewählt.
        if ($sessions->contains(fn ($s) => $s->pinned_at === null
            && ! in_array($s->type, ['rest', 'strength', 'core', 'mobility', 'race_prep', 'cross_training'], true)
            && \App\Services\Run\SessionText::hasStructure($s->description))) {
            return false;
        }

        $actual = $sessions->pluck('type')->sort()->values()->all();

        // Gesperrter Tag: genau ein Ruhetag.
        if (empty($day['available'])) {
            return $actual === ['rest'];
        }

        // Festgelegter Ruhetag: ebenso.
        if (! empty($day['rest'])) {
            return $actual === ['rest'];
        }

        $slots = $day['slots'] ?? [];

        if ($slots === []) {
            // Ein Tag ohne Vorgabe darf Ruhe oder eine lockere Einheit
            // tragen — beides bleibt stehen, statt neu gewürfelt zu werden.
            return true;
        }

        // Optionale Zweiteinheiten darf das Modell weglassen. Ein Tag gilt
        // deshalb als passend, wenn die Pflicht-Slots gedeckt sind und
        // nichts Fremdes danebensteht.
        $required = collect($slots)->reject(fn ($s) => ! empty($s['optional']))
            ->pluck('type')->sort()->values()->all();
        $allowed  = collect($slots)->pluck('type')->sort()->values()->all();

        if (array_diff($required, $actual) !== []) {
            return false;
        }

        if (array_diff($actual, $allowed) !== []) {
            return false;
        }

        // Einheiten vom System (Triathlon: Schwimmen, Rad, Koppel, Rennen)
        // tragen denselben Typ; ob es noch dieselbe ist, sagt erst der Sport.
        foreach ($slots as $slot) {
            if (! empty($slot['system'])
                && ! $sessions->contains(fn ($s) => $s->type === $slot['type'] && $s->sport_type === ($slot['sport'] ?? null))) {
                return false;
            }
        }

        return $this->targetsStillFit($slots, $sessions);
    }

    /**
     * Trägt jede Einheit noch den Umfang, den das Gerüst für sie vorsieht?
     *
     * Beim langen Lauf kommt die Zahl aus der Leiter und wird eng geführt.
     * Bei allen anderen ist sie ein Anteil am Wochenumfang — dort darf mehr
     * abweichen, sonst gilt ein Tag als geändert, den der Validator gerade
     * erst akzeptiert hat.
     *
     * Feste Termine bleiben aussen vor. Ihr Zielumfang ist nur ein Richtwert
     * für die Wochenbilanz; was der Laufclub tatsächlich macht, weiss der
     * Plan nicht, und der Prompt verlangt dort ausdrücklich KEINE erfundene
     * Struktur. Ohne diese Ausnahme war ein Tag mit festem Termin dauerhaft
     * „veraltet" — und damit lief bei jeder Neuberechnung wieder das Modell,
     * obwohl sich nichts geändert hatte.
     *
     * @param  Collection<int,TrainingSession>  $sessions
     */
    private function targetsStillFit(array $slots, Collection $sessions): bool
    {
        // An einem Doppel-Tag (norwegisches Modell) stehen zwei Einheiten
        // desselben Typs. Sie werden in ihrer Reihenfolge verglichen —
        // morgens mit morgens, abends mit abends —, sonst galt der Tag mit
        // dem Abendziel gegen die Morgeneinheit gemessen ewig als veraltet.
        $ordered = $sessions->sortBy('sort_order')->values();
        $used    = [];

        foreach ($slots as $slot) {
            $type = $slot['type'];
            $nth  = $used[$type] ?? 0;
            $used[$type] = $nth + 1;

            $target  = $slot['target_km'] ?? null;
            $session = $ordered->where('type', $type)->values()->get($nth);

            // Eine Stufe des Wiedereinstiegs hat eine Höchstdauer, und die
            // Karte auf Heute nennt sie („max. 30 min“). Ein Lauf, der für
            // eine andere Stufe oder vor der Krankheit geschrieben wurde,
            // bleibt deshalb nicht stehen, nur weil seine Strecke in die
            // 30 % passt. 10 % Luft, damit ein frisch gebauter Tag nie als
            // veraltet gilt. Der feste Termin bleibt wie unten außen vor.
            if ($session && isset($slot['comeback']) && ! empty($slot['max_min']) && empty($slot['fixed'])
                && $session->pinned_at === null
                && (int) $session->duration_min > (int) $slot['max_min'] * 1.1) {
                return false;
            }

            if (! $target || ! empty($slot['fixed'])) {
                continue;
            }

            if (! $session) {
                return false;
            }

            // Ohne Distanz lässt sich nichts vergleichen — dann entscheidet
            // die Dauer, die immer dasteht.
            if (! $session->distance_km) {
                continue;
            }

            $tolerance = $slot['type'] === 'long_run' ? self::LONG_RUN_TOLERANCE : self::RUN_TOLERANCE;

            if (abs($session->distance_km - $target) > $target * $tolerance) {
                return false;
            }
        }

        return true;
    }
}
