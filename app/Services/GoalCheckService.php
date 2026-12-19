<?php

namespace App\Services;

use App\Models\Event;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Prüft wöchentlich, ob die Zielzeit noch zum Athleten passt.
 *
 * Ein Trainingsplan steht auf einer Annahme: dass das Ziel erreichbar ist.
 * Diese Annahme hat bisher niemand nachgerechnet — der Athlet trägt beim
 * Anlegen des Events eine Zahl ein, und der Plan zieht sie monatelang
 * durch. Wer selbst merkt, dass sein Ziel nicht mehr stimmt, braucht dafür
 * keinen Coach; der Sinn eines Coachs ist, es vor einem zu merken.
 *
 * **Das Urteil steht auf zwei Beinen, und das ist der ganze Punkt.**
 *
 * Die Prognose aus der Schwellenpace beschreibt das Tempo — was der Motor
 * hergibt. Sie sagt nichts darüber, ob der Athlet dieses Tempo über die
 * Distanz halten kann. Ein Läufer mit 4:22 Schwellenpace und 25
 * Wochenkilometern bekommt eine Marathonprognose von 3:26, und die ist als
 * Tempoaussage richtig und als Rennaussage falsch. Ein Check, der nur die
 * Prognose hochrechnet, würde genau dort „passt schon" sagen — mit einer
 * Zahl, die Sicherheit vortäuscht.
 *
 * Deshalb kommt die Ausdauer dazu: Wochenumfang und längster Lauf gegen
 * das, was die Distanz verlangt. Erst wenn beide Beine dasselbe sagen, ist
 * die Aussage belastbar. Sagen sie Verschiedenes, benennt die Frage genau
 * das — statt einer Empfehlung, die eine Hälfte verschweigt.
 *
 * **Die Ausdauer misst gegen den Plan, nicht nur gegen heute** (seit
 * 04.12.2026). Vorher hieß „Umfang heute unter 70 %" immer: langsameres
 * Ziel vorschlagen. Ein Testkonto mit Ziel 1:45 und einer Form für 1:42:58
 * bekam so den blauen Knopf „Ziel 1:50" — ein langsameres Ziel, obwohl die
 * Form das Ziel schon trägt und der Plan dafür da ist, die Ausdauer
 * aufzubauen. Jetzt fragt die Prüfung die Leiter der langen Läufe, wie der
 * Plan sie baut ({@see PlanContextBuilder::longRunLadder()}): kommt sie
 * rechtzeitig an, ist der dünne Umfang ein Weg und kein Urteil.
 */
class GoalCheckService
{
    /**
     * Was die Distanz an Ausdauer verlangt, wenn man sie ernsthaft laufen
     * will: Wochenumfang und längster Lauf. Bewusst als Richtwert für ein
     * ambitioniertes Rennen — daran wird gemessen, nicht bestanden.
     */
    private const NEEDS = [
        'marathon'      => ['weekly' => 60.0, 'long' => 30.0, 'penalty' => 0.15],
        'half_marathon' => ['weekly' => 40.0, 'long' => 18.0, 'penalty' => 0.08],
        '10km'          => ['weekly' => 30.0, 'long' => 14.0, 'penalty' => 0.04],
        '5km'           => ['weekly' => 25.0, 'long' => 10.0, 'penalty' => 0.03],
    ];

    /** Ab dieser Abweichung lohnt die Frage. Darunter ist es Rauschen. */
    private const ASK_FASTER_SEC = 8;    // Ziel ist schneller als die Form
    private const ASK_SLOWER_SEC = 20;   // Ziel ist deutlich langsamer

    /**
     * Darunter trägt der Unterbau die Zielzeit nicht.
     *
     * Zuerst standen hier 60 %. Das klang nach einer vorsichtigen Schwelle,
     * ist aber keine: Wer zwei Drittel des nötigen Marathonumfangs läuft,
     * hat nicht „fast genug", sondern zu wenig — und bekam von der Prüfung
     * trotzdem Schweigen. Ein realer Fall lag bei 61 % und fiel damit um
     * einen Prozentpunkt durch das Raster.
     *
     * Der Preis ist bekannt: bei 70 % wird häufiger gefragt. Das ist die
     * richtige Richtung für den Fehler, den man machen kann — eine Frage zu
     * viel kostet einen Klick, eine Frage zu wenig kostet ein Rennen.
     */
    private const THIN_BASE = 0.7;

    /** So kurz vor dem Rennen ist die Zielzeit Renntaktik, keine Planungsfrage. */
    private const QUIET_DAYS_BEFORE_RACE = 14;

    /**
     * Ein Ziel wird erst nach einer Woche geprüft, und erst mit drei Läufen.
     *
     * Wer sich gerade angemeldet und ein Ziel eingetragen hat, bekam am
     * ersten Tag „Passt deine Zielzeit noch?" — aus einem oder zwei Läufen.
     * Das Urteil war geraten, und es war das Erste, was ein neuer Athlet von
     * seinem Coach hörte.
     */
    private const QUIET_DAYS_AFTER_GOAL = 7;
    private const MIN_RUNS = 3;

    public function __construct(
        private readonly RacePredictionService $prediction,
        private readonly WeeklyVolumeService $volume,
        private readonly PlanContextBuilder $plans,
    ) {}

    /**
     * @return array{
     *     kind: string, status: array{tone: string, label: string},
     *     headline: string, rows: list<array{label: string, tone: string, text: string}>,
     *     primary: array{action: string, label: string},
     *     secondary: array{action: string, label: string}|null,
     *     link: array{action: string, label: string}|null,
     *     detail: string, target: string, predicted: string, suggested: string|null,
     *     suggested_hours: int|null, suggested_minutes: int|null,
     *     weekly_km: float, longest_km: float, needs_weekly: float, needs_long: float
     * }|null  null, wenn es nichts zu fragen gibt
     */
    public function forEvent(User $user, Event $event, ?CarbonImmutable $today = null): ?array
    {
        $today = $today ?? CarbonImmutable::today();
        $spec  = self::NEEDS[$event->race_distance] ?? null;

        // Backyard hat keine Zielzeit, die man verfehlen könnte.
        // Ein Ziel ohne Rennen hat keine Zielzeit.
        if (! $spec || $event->isBackyard() || $event->isOpen()) {
            return null;
        }

        $targetSec = ($event->target_time_hours * 60 + $event->target_time_minutes) * 60;
        $vdot = $user->runnerProfile?->vdot();

        if ($targetSec <= 0 || ! $vdot) {
            return null;
        }

        $daysLeft = $event->days_until;
        if ($daysLeft < self::QUIET_DAYS_BEFORE_RACE) {
            return null;
        }

        // Ein frisch eingetragenes Ziel bekommt eine Woche Ruhe.
        if ($event->created_at && $event->created_at->gt($today->subDays(self::QUIET_DAYS_AFTER_GOAL)->endOfDay())) {
            return null;
        }

        $predicted = $this->prediction->forVdot($vdot, $event->race_distance);
        if (! $predicted) {
            return null;
        }

        $km          = RacePredictionService::ANCHORS[$event->race_distance]['km'];
        $targetPace  = $targetSec / $km;
        $predictPace = $predicted['total_sec'] / $km;

        // Positiv: das Ziel verlangt mehr Tempo, als die Form hergibt.
        $deltaSec = (int) round($predictPace - $targetPace);

        $volume    = $this->volume->forUser($user->id, $today);
        $longestKm = $volume['longest_run'] ?? 0.0;

        // Ohne Laufdaten ist jede Aussage geraten, und aus ein, zwei Läufen
        // auch.
        $runs = array_sum(array_column($volume['weeks'] ?? [], 'runs'));
        if (! ($volume['has_data'] ?? false) || $runs < self::MIN_RUNS) {
            return null;
        }

        // Der Median, nicht der Mittelwert.
        //
        // Wer drei ruhige Wochen um 25 km läuft und dazu einen Backyard über
        // 69 km, hat einen Schnitt von 44 — und einen Alltag von 25. Der
        // Mittelwert hätte hier „Unterbau reicht" gesagt und die Frage
        // verschluckt, die genau dieser Athlet braucht. Umfang ist eine Frage
        // der Wiederholung, und ein einzelner großer Tag ist keine.
        //
        // Beim längsten Lauf bleibt es beim Maximum: dort ist die Spitze die
        // richtige Kennzahl. Man hat 30 km geschafft oder nicht.
        $weeklyKm = $volume['median_km'] ?? 0.0;

        // Der schwächere der beiden Werte bestimmt die Ausdauer — ein langer
        // Lauf allein trägt keinen Marathon, und Wochenkilometer ohne langen
        // Lauf auch nicht.
        $endurance = min(
            $spec['weekly'] > 0 ? $weeklyKm / $spec['weekly'] : 1.0,
            $spec['long']   > 0 ? $longestKm / $spec['long']  : 1.0,
        );

        // Wohin der Plan die langen Läufe bis zum Rennen bringt. Gefragt wird
        // nur, wenn der Umfang heute dünn ist — sonst trägt er schon.
        $thin   = $endurance < self::THIN_BASE;
        $ladder = $thin ? $this->plans->longRunLadder($user, $event, $today) : null;
        $base   = $this->base($thin, $ladder);

        $verdict = $this->verdict($deltaSec, $endurance, $base, $event);
        if ($verdict === null) {
            return null;
        }

        // Für den Vorschlag zählt, wo die Ausdauer am Renntag steht: mit
        // Leiter der lange Lauf, den sie erreicht, gegen den, den sie ohne
        // Engpass anpeilt — sonst der Stand von heute.
        $atRace = $ladder
            ? min(1.0, $ladder['peak_km'] / max(1.0, $ladder['free_peak_km']))
            : $endurance;

        $suggestedSec = $this->suggest($verdict, $predicted['total_sec'], $targetSec, $atRace, $spec);

        $target = $this->clock($targetSec);
        $weeks  = max(1, (int) ceil($daysLeft / 7));
        $rows   = [
            $this->paceRow($verdict, $deltaSec, $predicted['time'], $weeks),
            $this->volumeRow($base, $weeklyKm, $longestKm, $spec, $ladder),
        ];

        return [
            'kind'      => $verdict,
            'status'    => $this->status($verdict),
            'headline'  => $this->headline($verdict, $target, $deltaSec, $predicted['total_sec'] - $targetSec),
            'rows'      => $rows,
            ...$this->actions($verdict, $target, $deltaSec, $suggestedSec ? $this->clock($suggestedSec) : null),
            // Die Begründung in einem Stück, für alles, was keine Zeilen zeigt.
            'detail'    => implode(' ', array_map(fn (array $r) => "{$r['label']}: {$r['text']}", $rows)),
            'target'    => $target,
            'target_full' => $this->clockFull($targetSec),
            'predicted' => $predicted['time'],
            'suggested' => $suggestedSec ? $this->clock($suggestedSec) : null,
            'suggested_hours'   => $suggestedSec ? intdiv($suggestedSec, 3600) : null,
            'suggested_minutes' => $suggestedSec ? intdiv($suggestedSec % 3600, 60) : null,
            'target_hours'      => intdiv($targetSec, 3600),
            'target_minutes'    => intdiv($targetSec % 3600, 60),
            'weekly_km'    => $weeklyKm,
            'longest_km'   => $longestKm,
            'needs_weekly' => $spec['weekly'],
            'needs_long'   => $spec['long'],
        ];
    }

    /**
     * Wie es um die Ausdauer steht:
     *
     * - `solid`    der Umfang trägt die Strecke schon heute
     * - `building` heute dünn, aber der Plan bringt den langen Lauf rechtzeitig
     *              auf die Länge, die die Distanz verlangt
     * - `day`      der längste Trainingstag der Woche ist zu kurz dafür — das
     *              lässt sich nicht wegtrainieren, nur umräumen
     * - `weeks`    die Wochen bis zum Rennen reichen nicht
     *
     * Ob die Leiter trägt, sagt sie selbst (`reachable`) — dasselbe Urteil
     * steht im Plan-Prompt ({@see TrainingPaceService}). Eine Leiter, die
     * ihr Ziel nur erreicht, weil der Sonntag 85 Minuten hat, trägt keinen
     * Halbmarathon: dann liegt ihr Ziel unter dem, das sie ohne den kurzen
     * Tag hätte (`free_peak_km`).
     */
    private function base(bool $thin, ?array $ladder): string
    {
        if (! $thin) {
            return 'solid';
        }

        // Ohne Leiter (keine Aufbauwoche mehr) bleibt nur der Stand von heute.
        if (! $ladder) {
            return 'weeks';
        }

        if ($ladder['ideal_peak_km'] < $ladder['free_peak_km'] - 0.5) {
            return 'day';
        }

        return $ladder['reachable'] ? 'building' : 'weeks';
    }

    /**
     * Welche Art von Frage sich stellt — oder keine.
     *
     * Die interessanteste ist `pace_ok_base_thin`: Tempo und Ausdauer sagen
     * Verschiedenes. Genau dort ist eine einzelne Zahl als Antwort falsch.
     * `base_building` ist ihr gutes Ende: das Tempo passt, und der Plan baut
     * die Ausdauer rechtzeitig auf. Das ist keine Frage, sondern eine
     * Auskunft — sie kommt einmal je Ziel, bis sie bestätigt ist.
     */
    private function verdict(int $deltaSec, float $endurance, string $base, Event $event): ?string
    {
        if ($deltaSec > self::ASK_FASTER_SEC) {
            return 'too_ambitious';
        }

        if ($base === 'building') {
            return $event->goal_confirmed_at === null ? 'base_building' : null;
        }

        if ($base !== 'solid') {
            return 'pace_ok_base_thin';
        }

        if ($deltaSec < -self::ASK_SLOWER_SEC && $endurance >= 0.8) {
            return 'too_conservative';
        }

        return null;
    }

    /**
     * Ein Vorschlag, keine Wahrheit. Bei zu ehrgeizigen Zielen bekommt die
     * Prognose einen Aufschlag für den fehlenden Unterbau — beim Marathon
     * mehr als beim 5000er, weil dort der Umfang über das Rennen entscheidet.
     *
     * Der Unterbau ist der am Renntag, nicht der von heute: Jan stand nach
     * einer OP-Pause bei einer Form für 1:34:54 und bekam 1:40
     * vorgeschlagen, fünf Minuten langsamer als er heute laufen könnte —
     * der Aufschlag rechnete mit 17 Wochenkilometern, obwohl sein Plan den
     * langen Lauf in 19 Wochen auf knapp 18 km bringt.
     */
    private function suggest(string $verdict, int $predictedSec, int $targetSec, float $enduranceAtRace, array $spec): ?int
    {
        if ($verdict === 'base_building') {
            return null;
        }

        if ($verdict === 'too_conservative') {
            return $this->roundToFive($predictedSec);
        }

        // Der Aufschlag misst gegen den vollstaendigen Unterbau, nicht gegen
        // 80 % davon. Mit 0.8 als Bezug bekam ein Athlet bei 61 % Unterbau
        // ganze 2,9 % Aufschlag — zwei Minuten auf einen Marathon, bei dem
        // vierzig Prozent des noetigen Umfangs fehlen. Der Fehlbetrag muss
        // sich im Vorschlag wiederfinden, sonst ist er Zierde.
        $shortfall = max(0.0, 1.0 - $enduranceAtRace);
        $suggested = $this->roundToFive((int) round($predictedSec * (1 + $shortfall * $spec['penalty'])));

        // Gerundet wird vor dem Vergleich, nicht danach: 3:32 wurde sonst zu
        // 3:30 und damit zum Vorschlag, das Ziel auf das Ziel zu aendern.
        // Und weniger als eine Rundungsstufe Unterschied ist kein Vorschlag.
        return $suggested >= $targetSec + 300 ? $suggested : null;
    }

    /** Zielzeiten sind Verabredungen, keine Messwerte — auf fünf Minuten gerundet. */
    private function roundToFive(int $seconds): int
    {
        return (int) (round($seconds / 300) * 300);
    }

    /** Die farbige Zeile über der Überschrift. */
    private function status(string $verdict): array
    {
        return match ($verdict) {
            'too_ambitious'     => ['tone' => 'warn', 'label' => 'Ziel ist sportlich'],
            'pace_ok_base_thin' => ['tone' => 'warn', 'label' => 'Ausdauer wird knapp'],
            'too_conservative'  => ['tone' => 'ok',   'label' => 'Da geht mehr'],
            'base_building'     => ['tone' => 'ok',   'label' => 'Ziel passt'],
        };
    }

    private function headline(string $verdict, string $target, int $deltaSec, int $gapSec): string
    {
        return match ($verdict) {
            'too_ambitious'     => "Für {$target} fehlen dir heute {$this->gap($gapSec)}.",
            'too_conservative'  => 'Du bist schneller als dein Ziel.',
            'pace_ok_base_thin' => "Das Tempo für {$target} hast du. Die Ausdauer wird knapp.",
            'base_building'     => $deltaSec <= 0
                ? "{$target} ist drin. Jetzt kommt die Ausdauer."
                : "{$target} ist in Reichweite. Jetzt kommt die Ausdauer.",
        };
    }

    /** Der Abstand zwischen Form und Ziel, so wie man ihn sagen würde. */
    private function gap(int $seconds): string
    {
        return $seconds >= 120
            ? ((int) round($seconds / 60)) . ' Minuten'
            : "{$seconds} Sekunden";
    }

    private function paceRow(string $verdict, int $deltaSec, string $predicted, int $weeks): array
    {
        return match (true) {
            $verdict === 'too_ambitious' => [
                'label' => 'Tempo', 'tone' => 'warn',
                'text'  => sprintf(
                    'Heute wären %s möglich. Das Ziel verlangt %d Sekunden je Kilometer mehr, bis zum Rennen sind es %d Wochen.',
                    $predicted, $deltaSec, $weeks,
                ),
            ],
            $verdict === 'too_conservative' => [
                'label' => 'Tempo', 'tone' => 'ok',
                'text'  => sprintf(
                    'Heute wären %s möglich. Dein Ziel liegt %d Sekunden je Kilometer darunter.',
                    $predicted, abs($deltaSec),
                ),
            ],
            $deltaSec <= 0 => [
                'label' => 'Tempo', 'tone' => 'ok',
                'text'  => "Passt. Heute wären {$predicted} möglich.",
            ],
            default => [
                'label' => 'Tempo', 'tone' => 'ok',
                'text'  => "Fast da. Heute wären {$predicted} möglich.",
            ],
        };
    }

    /**
     * Die Zahlen gehören in die Begründung: was gelaufen wird, was üblich
     * ist, und wohin der Plan kommt. Der lange Lauf am Ende ist der aus der
     * Leiter — dieselbe Zahl, die im Plan stehen wird.
     */
    private function volumeRow(string $base, float $weekly, float $longest, array $spec, ?array $ladder): array
    {
        $km     = fn (float $v) => (string) (int) round($v);
        $week   = "{$km($weekly)} km pro Woche";
        $usual  = "{$week}, üblich sind etwa {$km($spec['weekly'])}.";
        $peak   = $ladder ? $km($ladder['peak_km']) : null;
        $wanted = $ladder ? $km($ladder['free_peak_km']) : null;
        $budget = $ladder['day_budget_min'] ?? null;

        return match ($base) {
            'solid' => [
                'label' => 'Umfang', 'tone' => 'ok',
                'text'  => "{$week}, längster Lauf {$km($longest)} km. Das trägt die Strecke.",
            ],
            'building' => [
                'label' => 'Umfang', 'tone' => 'warn',
                'text'  => "{$usual} Der Plan baut das bis zum Rennen auf, der lange Lauf wächst auf {$peak} km.",
            ],
            'day' => [
                'label' => 'Umfang', 'tone' => 'warn',
                'text'  => $budget
                    ? "{$week}. Dein längster Trainingstag hat {$budget} Minuten, damit wird der lange Lauf höchstens {$peak} km, gut wären {$wanted}. Mehr Zeit stellst du unter Ich → Deine Woche ein."
                    : "{$week}. Der lange Lauf wird höchstens {$peak} km, gut wären {$wanted}.",
            ],
            default => [
                'label' => 'Umfang', 'tone' => 'warn',
                'text'  => $peak
                    ? "{$usual} Bis zum Rennen kommt der lange Lauf auf {$peak} km, gut wären {$wanted}."
                    : "{$usual} Dein längster Lauf hat {$km($longest)} km, üblich sind etwa {$km($spec['long'])}.",
            ],
        };
    }

    /**
     * Was die Knöpfe tun. `edit` öffnet die Eingabe der Zielzeit (vorbelegt
     * mit dem Vorschlag), `confirm` lässt das Ziel stehen.
     *
     * **Der gefüllte Knopf schlägt nie ein langsameres Ziel vor, wenn die
     * Form das Ziel schon trägt.** Wird nur die Ausdauer knapp, heißt er
     * „behalten", und das Anpassen steht daneben.
     */
    private function actions(string $verdict, string $target, int $deltaSec, ?string $suggested): array
    {
        $take = $suggested ? "Ziel {$suggested} nehmen" : 'Ziel anpassen';
        $keep = "{$target} behalten";

        return match ($verdict) {
            'too_ambitious', 'too_conservative' => [
                'primary'   => ['action' => 'edit', 'label' => $take],
                'secondary' => ['action' => 'confirm', 'label' => $keep],
                'link'      => null,
            ],
            'pace_ok_base_thin' => [
                'primary'   => ['action' => 'confirm', 'label' => $keep],
                'secondary' => ['action' => 'edit', 'label' => 'Ziel anpassen'],
                'link'      => null,
            ],
            'base_building' => [
                'primary'   => ['action' => 'confirm', 'label' => 'Alles klar'],
                'secondary' => null,
                'link'      => $deltaSec < 0 ? ['action' => 'edit', 'label' => 'Ziel schneller setzen?'] : null,
            ],
        };
    }

    private function clock(int $sec): string
    {
        return sprintf('%d:%02d', intdiv($sec, 3600), intdiv($sec % 3600, 60));
    }

    /**
     * Wie die Prognose daneben: mit Sekunden. „1:29“ neben „1:28:28“ las
     * sich wie zwei verschiedene Einheiten.
     */
    private function clockFull(int $sec): string
    {
        return sprintf('%d:%02d:%02d', intdiv($sec, 3600), intdiv($sec % 3600, 60), $sec % 60);
    }
}
