<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingSession;
use Carbon\CarbonImmutable;

/**
 * Wie viel der Athlet tatsächlich läuft — Woche für Woche.
 *
 * Im Plan-Prompt stand davon bisher nichts. Er kannte die letzten zehn
 * Aktivitäten einzeln, aber nirgends die Summe: keine Wochenkilometer, keine
 * Entwicklung, nicht den längsten Lauf der letzten Wochen. Genau das sind
 * aber die Größen, aus denen ein Trainingsplan gebaut wird. Ohne sie musste
 * das Modell die Umfänge raten, und es riet konservativ und schwankend —
 * eine Woche 40 km, die nächste 60, ohne dass sich am Athleten etwas
 * geändert hätte.
 *
 * Gezählt werden nur Läufe. Radfahren und Spaziergänge stehen getrennt, weil
 * sie die Laufbelastung nicht ersetzen.
 */
class WeeklyVolumeService
{
    private const WEEKS = 6;

    /**
     * So viel darf der Wochenumfang je Belastungswoche wachsen. Auch Gerüst
     * und Leiter rechnen damit — siehe WeeklyPatternService::applyVolumeBudget().
     * 8 % statt 10 % seit dem 30.10.2026 (Jans Mats-Plan als Vorbild).
     */
    public const MAX_PROGRESSION_PCT = 8;

    /**
     * Das Niveau vor einer Pause: der beste Vierwochenschnitt der letzten
     * zwölf Wochen. Nach einer Pause startet der Plan bei diesem Anteil
     * davon statt bei dem, was in der Pause gelaufen wurde.
     */
    private const LEVEL_WEEKS     = 12;
    private const LEVEL_WINDOW    = 4;
    public const LEVEL_START_SHARE = 0.6;

    /**
     * „Wie viel läufst du zurzeit pro Woche?“ aus dem Onboarding (Jan,
     * 05.12.2026): der Startumfang eines Kontos ohne Läufe. Die Angabe gilt
     * so viele Wochen als Deckel; danach zählen die gelaufenen Wochen allein.
     */
    private const STATED_WEEKS = 4;

    /** „Noch gar nicht“ heißt nicht null: Platz für ein paar kurze Läufe. */
    private const STATED_MIN_KM = 6.0;

    /**
     * Bis zu diesem Umfang gilt jemand als Einsteiger: das Gerüst plant in
     * den Wochen der Angabe keine harte Einheit ({@see WeeklyPatternService::build()}).
     */
    public const STARTER_MAX_KM = 10;

    /**
     * Ohne VDOT kennt der Plan kein Tempo, und ohne Tempo lässt sich kein
     * Kilometer-Deckel in Minuten umrechnen. Für ein Konto mit angegebenem
     * Startumfang rechnet er mit 6:30 je Kilometer, bis ein VDOT da ist.
     */
    public const STATED_PACE_SEC = 390;

    /**
     * @return array{
     *     has_data: bool, weeks: list<array{label: string, km: float, runs: int, longest: float}>,
     *     avg_km: float, median_km: float, last_km: float, trend_pct: float|null,
     *     longest_run: float, next_week_max: float
     * }
     */
    public function forUser(int $userId, ?CarbonImmutable $today = null, ?float $progressionPct = null): array
    {
        // Die Stufe am Rennen (Vorsichtig 5, Normal 8, Mutig 10 %, nur mit
        // Vorschau, {@see PeriodizationService::stepPct()}); ohne gilt 8 %.
        $progressionPct ??= (float) self::MAX_PROGRESSION_PCT;
        $today = $today ?? CarbonImmutable::today();
        $from  = $today->startOfWeek()->subWeeks(self::WEEKS - 1);

        $runs = Activity::where('user_id', $userId)
            ->runs()
            ->where('distance', '>=', 1000)
            ->where('start_date', '>=', $from->toDateTimeString())
            ->orderBy('start_date')
            ->get(['id', 'start_date', 'distance', 'moving_time']);

        $races = $this->raceActivityIds($userId, $runs);

        $weeks = [];
        for ($i = 0; $i < self::WEEKS; $i++) {
            $start = $from->addWeeks($i);
            $key   = $start->format('o-\WW');

            $weeks[$key] = [
                'label'   => $start->format('d.m.'),
                'km'      => 0.0,
                'runs'    => 0,
                'longest' => 0.0,
                'current' => $start->format('o-\WW') === $today->format('o-\WW'),
            ];
        }

        foreach ($runs as $run) {
            $key = CarbonImmutable::parse($run->start_date)->format('o-\WW');
            if (! isset($weeks[$key])) {
                continue;
            }

            $km = $run->distance / 1000;

            $weeks[$key]['km']      = round($weeks[$key]['km'] + $km, 1);
            $weeks[$key]['runs']++;

            // Ein Rennen ist kein Trainingslauf. Der Berlin-Marathon stand
            // hier als „längster Lauf: 42,5 km", und die Leiter der langen
            // Läufe begann den neuen Halbmarathon-Plan deshalb sofort auf
            // ihrer Spitze von 20 km — fünf Wochen nach dem letzten Lauf.
            // In den Wochenumfang zählt das Rennen weiter: gelaufen ist es.
            if (! isset($races[$run->id])) {
                $weeks[$key]['longest'] = round(max($weeks[$key]['longest'], $km), 1);
            }
        }

        // Die laufende Woche ist noch nicht vorbei — sie verzerrt jeden
        // Schnitt und jeden Trend. Für beides zählen nur volle Wochen.
        $complete = array_values(array_filter($weeks, fn ($w) => ! $w['current']));
        $withRuns = array_values(array_filter($complete, fn ($w) => $w['runs'] > 0));

        // Die Angabe aus dem Onboarding, solange sie gilt (sonst null).
        $stated = $this->stated($userId, $today);

        if (! $withRuns) {
            // Sechs Wochen ohne Lauf, aber davor gelaufen: ohne Deckel füllte
            // das Gerüst die Woche nach Verfügbarkeit. Es gilt der Abschlag
            // vom Niveau davor.
            $level = $this->level($userId, $today);

            // Noch nie gelaufen, aber im Onboarding gesagt, wie viel: das ist
            // der Deckel. `has_data` bleibt aus — gemessen ist nichts, und
            // Zielprüfung, Interview und Prompt sollen das weiter so lesen.
            $start = $level > 0 ? round($level * self::LEVEL_START_SHARE, 1) : (float) ($stated['km'] ?? 0.0);

            return [
                'has_data' => $level > 0, 'weeks' => array_values($weeks),
                'avg_km' => 0.0, 'median_km' => 0.0, 'last_km' => 0.0, 'trend_pct' => null,
                'longest_run' => 0.0, 'level_km' => $level,
                'next_week_max' => $start,
            ] + ($stated && $level <= 0 ? ['stated' => true, 'starter' => $stated['starter']] : []);
        }

        $recent  = array_slice($withRuns, -4);
        $avg     = round(array_sum(array_column($recent, 'km')) / count($recent), 1);
        $last    = (float) end($complete)['km'];
        $longest = round(max(array_column($complete, 'longest')), 1);

        // Der Median daneben, weil der Mittelwert bei zackigem Training das
        // Falsche misst. Wer drei ruhige Wochen um 25 km laeuft und dazu
        // einen Backyard ueber 69 km, hat einen Schnitt von 44 — und einen
        // Alltag von 25. Fuer alles, was nach Regelmaessigkeit fragt, ist der
        // Median die ehrlichere Zahl; ein einzelner grosser Tag ersetzt keine
        // Wiederholung.
        $sorted = array_column($recent, 'km');
        sort($sorted);
        $mid    = intdiv(count($sorted), 2);
        $median = count($sorted) % 2
            ? $sorted[$mid]
            : round(($sorted[$mid - 1] + $sorted[$mid]) / 2, 1);

        // Gemessen wurde nur die Zeit seit der Pause. Jans Plan nach Marathon
        // und OP startete deshalb mit 21 km — zwei Läufe die Woche, während
        // sein Coach-Plan bei Mats in Woche 1 mit 3:25 h Laufen begann. Der
        // Start richtet sich jetzt nach dem Niveau davor, mit Abschlag.
        $level = $this->level($userId, $today);
        $next  = round(max($avg, $last) * (1 + $progressionPct / 100), 1);

        // Die ersten Wochen eines neuen Kontos sind angeschnitten (Start am
        // Donnerstag, zwei Läufe): gemessen wäre der Deckel der zweiten Woche
        // kleiner als der der ersten. Solange die Angabe gilt, ist sie die
        // Untergrenze.
        return [
            'has_data'      => true,
            'weeks'         => array_values($weeks),
            'avg_km'        => $avg,
            'median_km'     => round($median, 1),
            'last_km'       => $last,
            'trend_pct'     => $avg > 0 ? round(($last - $avg) / $avg * 100) : null,
            'longest_run'   => $longest,
            'level_km'      => $level,
            'next_week_max' => max($next, round($level * self::LEVEL_START_SHARE, 1), (float) ($stated['km'] ?? 0.0)),
        ] + ($stated ? ['stated' => true, 'starter' => $stated['starter']] : []);
    }

    /**
     * Der Startumfang aus dem Onboarding, solange er gilt.
     *
     * Er gilt nur für ein Konto ohne Vorgeschichte: gibt es einen Lauf vor
     * dem Tag der Angabe (Strava, FIT-Verlauf, Apple Health), zählen die
     * gelaufenen Wochen, nicht die Selbsteinschätzung. Und er gilt
     * {@see STATED_WEEKS} Wochen — danach hat das Konto eigene volle Wochen.
     *
     * @return array{km: float, starter: bool}|null
     */
    private function stated(int $userId, CarbonImmutable $today): ?array
    {
        $profile = RunnerProfile::where('user_id', $userId)->first(['id', 'starting_weekly_km', 'starting_weekly_km_on']);
        if (! $profile || $profile->starting_weekly_km === null || ! $profile->starting_weekly_km_on) {
            return null;
        }

        $on = CarbonImmutable::parse($profile->starting_weekly_km_on)->startOfDay();
        if ($today->gte($on->addWeeks(self::STATED_WEEKS))) {
            return null;
        }

        $before = Activity::where('user_id', $userId)
            ->runs()
            ->where('distance', '>=', 1000)
            ->where('start_date', '>=', $today->startOfWeek()->subWeeks(self::LEVEL_WEEKS)->toDateTimeString())
            ->where('start_date', '<', $on->toDateTimeString())
            ->exists();
        if ($before) {
            return null;
        }

        return [
            'km'      => max(self::STATED_MIN_KM, (float) $profile->starting_weekly_km),
            'starter' => $profile->starting_weekly_km <= self::STARTER_MAX_KM,
        ];
    }

    /**
     * Der beste Vierwochenschnitt (Kilometer je Woche) der letzten zwölf
     * vollen Wochen, Rennen herausgerechnet — ein Marathon ist kein Niveau.
     */
    private function level(int $userId, CarbonImmutable $today): float
    {
        $from = $today->startOfWeek()->subWeeks(self::LEVEL_WEEKS);
        $to   = $today->startOfWeek();

        $runs = Activity::where('user_id', $userId)
            ->runs()
            ->where('distance', '>=', 1000)
            ->where('start_date', '>=', $from->toDateTimeString())
            ->where('start_date', '<', $to->toDateTimeString())
            ->get(['id', 'start_date', 'distance']);

        if ($runs->isEmpty()) {
            return 0.0;
        }

        $races = $this->raceActivityIds($userId, $runs);
        $km    = array_fill(0, self::LEVEL_WEEKS, 0.0);

        foreach ($runs as $run) {
            if (isset($races[$run->id])) {
                continue;
            }
            $i = (int) floor($from->diffInDays(CarbonImmutable::parse($run->start_date)->startOfWeek()) / 7);
            if (isset($km[$i])) {
                $km[$i] += $run->distance / 1000;
            }
        }

        $best = 0.0;
        for ($i = 0; $i + self::LEVEL_WINDOW <= self::LEVEL_WEEKS; $i++) {
            $best = max($best, array_sum(array_slice($km, $i, self::LEVEL_WINDOW)) / self::LEVEL_WINDOW);
        }

        return round($best, 1);
    }

    /**
     * Welche dieser Läufe Rennen waren: zugeordnet zu einer Renn-Einheit,
     * oder am Tag eines eingetragenen Rennens gelaufen.
     *
     * @return array<int, true>
     */
    private function raceActivityIds(int $userId, $runs): array
    {
        if ($runs->isEmpty()) {
            return [];
        }

        $ids = TrainingSession::where('user_id', $userId)
            ->where('type', 'race_prep')
            ->whereIn('activity_id', $runs->pluck('id'))
            ->pluck('activity_id')
            ->all();

        $raceDays = Event::races()->where('user_id', $userId)
            ->pluck('event_date')
            ->map(fn ($d) => CarbonImmutable::parse($d)->toDateString())
            ->flip();

        foreach ($runs as $run) {
            if (isset($raceDays[CarbonImmutable::parse($run->start_date)->toDateString()])) {
                $ids[] = $run->id;
            }
        }

        return array_fill_keys($ids, true);
    }

    /**
     * Der Abschnitt für den Prompt — samt der Regel, wie weit der Umfang
     * wachsen darf. Ohne diese Grenze plante das Modell Sprünge, die jeder
     * Coach als Verletzungsrisiko erkennen würde.
     */
    public function toPromptSection(array $v, Event $event, ?float $nextLongRunKm = null, float $weekFactor = 1.0): string
    {
        if (! $v['has_data']) {
            return "\n\n**Wochenumfang:** keine Laufdaten der letzten Wochen — steige vorsichtig ein und steigere den Umfang erst, wenn Einheiten tatsächlich absolviert werden.";
        }

        $lines = [];
        foreach ($v['weeks'] as $w) {
            $mark = $w['current'] ? ' (laufende Woche, noch unvollständig)' : '';

            if ($w['runs'] === 0) {
                $lines[] = "- Woche ab {$w['label']}: keine Läufe{$mark}";
                continue;
            }

            $runs    = $w['runs'] === 1 ? '1 Lauf' : "{$w['runs']} Läufen";
            $longest = ", längster Lauf {$w['longest']} km";
            $lines[] = "- Woche ab {$w['label']}: {$w['km']} km in {$runs}{$longest}{$mark}";
        }

        $trend = $v['trend_pct'] === null
            ? ''
            : ($v['trend_pct'] >= 0
                ? " Die letzte volle Woche lag {$v['trend_pct']} % über dem Schnitt."
                : ' Die letzte volle Woche lag ' . abs($v['trend_pct']) . ' % unter dem Schnitt.');

        $weeksLeft = $event->weeks_until;

        // Ein langer Lauf, der allein schon an die Wochengrenze stößt, macht
        // die Grenze unsinnig. Dann steigt sie mit ihm — der lange Lauf ist
        // das Rückgrat der Woche, nicht ihr Rest.
        $ceiling = $nextLongRunKm > 0
            ? max($v['next_week_max'], round($nextLongRunKm * 1.8, 1))
            : $v['next_week_max'];

        // Eine Entlastungs- oder Taperwoche hat einen kleineren Deckel — mit
        // demselben Faktor, mit dem das Gerüst rechnet.
        $ceiling = round($ceiling * $weekFactor, 1);

        // Dieselbe Steigerung wie im Gerüst: die Stufe am Rennen, sonst 8 %.
        $pct = (int) (PeriodizationService::stepPct($event) ?? self::MAX_PROGRESSION_PCT);
        $reduced = $weekFactor < 1.0
            ? ' Darin ist die Reduktion aus der Periodisierung schon enthalten (' . (int) round($weekFactor * 100) . ' % einer normalen Woche).'
            : '';

        return "\n\n**Wochenumfang (nur Läufe):**\n" . implode("\n", $lines)
            . "\n\nDurchschnitt der letzten vollen Wochen: {$v['avg_km']} km. Längster Lauf im Zeitraum: {$v['longest_run']} km.{$trend}"
            . "\n\n**Regeln zum Umfang (bindend):**\n"
            . "- Der Wochenumfang der kommenden Woche darf {$ceiling} km NICHT überschreiten (max. " . $pct . " % Steigerung), den langen Lauf eingerechnet.{$reduced} Wer krank war oder Einheiten abgesagt hat, steigert gar nicht, sondern hält oder reduziert.\n"
            . "- Der lange Lauf ist davon ausgenommen: seine Distanz steht in der Leiter weiter unten und geht vor. Der Rest der Woche füllt auf, was danach noch übrig ist.\n"
            . "- Welche Woche entlastet, steht in der Periodisierung — nicht hier entscheiden.\n"
            . "- Höchstens 20 % der Laufzeit sind hart (Zone 4–5 und Renntempo), mindestens 80 % locker. Das gilt über die Woche, nicht über die einzelne Einheit; die Obergrenzen stehen im Wochengerüst.\n"
            . "- Rechne die geplanten Distanzen selbst zusammen und halte diese Summe ein. Noch {$weeksLeft} Wochen bis zum Rennen — der Umfang muss dorthin führen, nicht ins Übertraining.";
    }
}
