<?php

namespace App\Services\Plan;

use App\Models\Activity;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\PeriodizationService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Die eine Stelle, die sagt, was an einem Tag und in einer Woche ansteht
 * (02.12.2026, Jan: „Warum kommen immer wieder solche Fehler zum Vorschein?“).
 *
 * Vorher rechneten Heute-Kachel, Coach-Satz, Widget, Live Activity,
 * Telegram und Planseite jede für sich — und jede kannte andere Sonderfälle.
 * Am 02.12. zählte der Coach-Satz einen ausgelassenen Laufclub als geplant
 * (21,6 km), die Kachel darunter nicht (10,9 km). Wer hier eine Regel
 * ändert, ändert sie für alle Ansichten; wer eine Ansicht baut, liest von
 * hier und rechnet nicht selbst.
 *
 * Die Regeln:
 * - **Zur Woche gehören** die Einheiten des aktiven Plans, die eingeplanten
 *   ohne Plan (Builder, Coach, angenommener Vorschlag) und der feste Termin,
 *   den noch kein Plan trägt (vor dem Planstart, ohne Zahlen).
 * - **Ausgelassen** gehört nicht dazu: der Tag ist dann leer.
 * - **Verpasst** gehört dazu (seit 04.12.2026): „ausgelassen“ ist die
 *   Entscheidung des Athleten, „verpasst“ nicht — das Wochenziel schrumpft
 *   nicht, weil ein Tag verstrichen ist. Der Tag bleibt `open` (blass), in
 *   `open_runs` zählt die Einheit nicht mehr.
 * - **Geplant** ist der Sollwert: bei einer erledigten Einheit der aus dem
 *   Schnappschuss, nicht die gelaufene Strecke. Ein ungeplanter Lauf, den
 *   der Import als Einheit anlegt, ist nicht geplant.
 * - **Gelaufen** sind alle Läufe Montag bis Sonntag aus den Aktivitäten
 *   (auch Trail und Laufband); beginnt der Plan mitten in der Woche, erst
 *   ab dem Planstart.
 * - **Ein Lauf** ist `TrainingSession::isRun()` — Trail und Laufband
 *   eingeschlossen, Rad und Schwimmen nicht.
 * - **Pause** (seit 04.12.2026): ein Tag der Trainingspause, an dem nichts
 *   gelaufen wurde und nichts ansteht, hat den Zustand `pause` — nicht
 *   „leer“ und nicht „Ruhetag“. Wer aus einer Pause zurückkam, sah vier
 *   leere Säulen und „0 von 10,8 km“: ein Versäumnis statt einer Pause.
 *   {@see pause()} liefert die Tage für Planseite und Kalender.
 */
class TrainingWeek
{
    /** So viele Tage einer Pause zeigen Planseite und Kalender höchstens. */
    private const PAUSE_DAYS_SHOWN = 120;

    /**
     * Welche Einheiten für diesen Athleten zählen: die des aktiven Plans und
     * die eingeplanten ohne Plan. Einheiten alter, abgeschalteter Pläne nie.
     * Wer Einheiten für eine Ansicht abfragt, beginnt hier.
     *
     * @return Builder<TrainingSession>
     */
    public function query(User $user): Builder
    {
        return TrainingSession::currentFor($user);
    }

    /**
     * Die nächste geplante Einheit nach einem Tag (ohne Ruhetage), oder null.
     */
    public function nextAfter(User $user, CarbonImmutable $day): ?TrainingSession
    {
        return $this->query($user)
            ->with('activity')
            ->whereDate('planned_date', '>', $day->toDateString())
            ->where('status', 'planned')
            ->where('type', '!=', 'rest')
            ->orderBy('planned_date')
            ->orderBy('sort_order')
            ->first();
    }

    /**
     * Die Einheiten eines Zeitraums (von, bis einschließlich), ohne
     * ausgelassene, nach Tag und Reihenfolge.
     *
     * @return Collection<int, TrainingSession>
     */
    public function sessions(User $user, CarbonImmutable $from, CarbonImmutable $until): Collection
    {
        return $this->query($user)
            ->with('activity')
            ->whereDate('planned_date', '>=', $from->toDateString())
            ->whereDate('planned_date', '<=', $until->toDateString())
            ->where('status', '!=', 'skipped')
            ->orderBy('planned_date')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();
    }

    /**
     * Feste Termine ohne Planeinheit im Zeitraum (von, bis einschließlich).
     *
     * @return list<array<string, mixed>>
     */
    public function appointments(User $user, CarbonImmutable $from, CarbonImmutable $until): array
    {
        return FixedAppointment::unplanned($user, $from, $until);
    }

    /** Ist die Einheit ein Lauf? Dieselbe Regel für alle Ansichten. */
    public static function isRun(TrainingSession $s): bool
    {
        return $s->isRun();
    }

    /** Die geplanten Kilometer einer Einheit: der Sollwert, nicht das Gelaufene. */
    public static function plannedKm(TrainingSession $s): float
    {
        if ($s->was_unplanned || ! $s->isRun()) {
            return 0.0;
        }
        $snapshot = is_array($s->planned_snapshot) ? $s->planned_snapshot : null;
        $km       = $s->status === 'completed' && $snapshot && array_key_exists('distance_km', $snapshot)
            ? $snapshot['distance_km']
            : $s->distance_km;

        return round((float) $km, 2);
    }

    /**
     * Die Einheiten eines Tages in einer Form für alle Ansichten.
     *
     * @return list<array<string, mixed>>
     */
    public function day(User $user, CarbonImmutable $day): array
    {
        return $this->week($user, $day)['days'][$day->dayOfWeekIso - 1]['items'];
    }

    /**
     * Die Woche (Montag bis Sonntag), in der `$day` liegt.
     *
     * @return array{
     *   monday: string, sunday: string,
     *   days: list<array{date: string, items: list<array<string, mixed>>, main: ?array, state: string, planned_km: float, run_km: float}>,
     *   pause: array{days: list<string>, running: bool, reason: ?string, line: string}|null,
     *   planned_km: float, run_km: float, runs: int, open_runs: int, missed_runs: int, done_runs: int, sessions: int, done_sessions: int, plan_covers_week: bool, counts_from: string
     * }
     */
    public function week(User $user, CarbonImmutable $day): array
    {
        $today  = CarbonImmutable::today();
        $monday = $day->startOfWeek()->startOfDay();
        $sunday = $monday->addDays(6);

        $sessions = $this->sessions($user, $monday, $sunday);
        $items    = $sessions->map(fn (TrainingSession $s) => $this->item($s))->all();
        foreach ($this->appointments($user, $monday, $sunday) as $a) {
            $items[] = $this->appointmentItem($a);
        }

        $countsFrom = $this->countsFrom($user, $monday, $sunday);
        $runKmByDay = $this->runKmByDay($user, $countsFrom, $sunday);
        $span       = $user->runnerProfile?->pauseSpan();
        // Ob an einem Pausentag gelaufen wurde, zählt ab Montag — auch wenn
        // die Wochensumme erst ab dem Planstart rechnet ({@see pause()}).
        $ranByDay   = $span && $countsFrom->gt($monday) ? $this->runKmByDay($user, $monday, $sunday) : $runKmByDay;

        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $date     = $monday->addDays($i)->toDateString();
            $dayItems = array_values(array_filter($items, fn ($it) => $it['date'] === $date));
            usort($dayItems, fn ($a, $b) => ($a['appointment'] <=> $b['appointment']));
            $main  = $this->main($dayItems);
            $runKm = round($runKmByDay[$date] ?? 0.0, 2);
            $pause = self::showsPause($span, $date, $dayItems, (float) ($ranByDay[$date] ?? 0.0));

            $days[] = [
                'date'       => $date,
                'items'      => $dayItems,
                'main'       => $main,
                'state'      => $pause ? 'pause' : $this->state($main, $runKm, $date, $today->toDateString()),
                'planned_km' => round(array_sum(array_column($dayItems, 'planned_km')), 2),
                'run_km'     => $runKm,
            ];
        }

        $runs = array_values(array_filter($items, fn ($it) => $it['run'] && ! $it['unplanned'] && ! $it['appointment']));
        // Alle Planeinheiten der Woche, jede Sportart, ohne Ruhetage, feste
        // Termine und ungeplante (Bilanz im Widget, 02.01.2027).
        $planned = array_values(array_filter($items, fn ($it) => $it['type'] !== 'rest' && ! $it['unplanned'] && ! $it['appointment']));

        return [
            'monday'           => $monday->toDateString(),
            'sunday'           => $sunday->toDateString(),
            'days'             => $days,
            'pause'            => $this->weekPause($span, $days, $today),
            'planned_km'       => round(array_sum(array_column($runs, 'planned_km')), 1),
            'run_km'           => round(array_sum($runKmByDay), 1),
            'runs'             => count($runs),
            'open_runs'        => count(array_filter($runs, fn ($r) => $r['status'] === 'planned')),
            // Verpasst zählt weiter als geplant (Jan, 04.12.2026), ist aber
            // nicht mehr offen: „noch zwei Einheiten“ meint die kommenden.
            'missed_runs'      => count(array_filter($runs, fn ($r) => $r['status'] === TrainingSession::STATUS_MISSED)),
            'done_runs'        => count(array_filter($runs, fn ($r) => $r['status'] === 'completed')),
            'sessions'         => count($planned),
            'done_sessions'    => count(array_filter($planned, fn ($r) => $r['status'] === 'completed')),
            // „Diese Woche steht“ nur, wenn der Plan die Woche bis Sonntag kennt.
            'plan_covers_week' => $sessions->contains(fn ($s) => $s->planned_date->toDateString() === $sunday->toDateString())
                || $today->toDateString() >= $sunday->toDateString(),
            'counts_from'      => $countsFrom->toDateString(),
        ];
    }

    /**
     * Ab wann gelaufene Kilometer zählen: Montag, oder der Planstart, wenn
     * der Plan mitten in dieser Woche beginnt. Sonst stand „18,3 von 22,5 km“
     * da, bevor die erste geplante Einheit gelaufen war.
     */
    private function countsFrom(User $user, CarbonImmutable $monday, CarbonImmutable $sunday): CarbonImmutable
    {
        $event = $user->activeTrainingPlan?->event;
        if (! $event) {
            return $monday;
        }
        $began = app(PeriodizationService::class)->planBegan($event)->startOfDay();

        return $began->gt($monday) && $began->lte($sunday) ? $began : $monday;
    }

    /** @return array<string, float> gelaufene km je Tag */
    private function runKmByDay(User $user, CarbonImmutable $from, CarbonImmutable $sunday): array
    {
        return Activity::where('user_id', $user->id)
            ->whereIn('type', TrainingSession::RUN_SPORTS)
            ->where('start_date', '>=', $from->startOfDay())
            ->where('start_date', '<=', $sunday->endOfDay())
            ->get(['start_date', 'distance'])
            ->groupBy(fn ($a) => CarbonImmutable::parse($a->start_date)->toDateString())
            ->map(fn ($g) => $g->sum('distance') / 1000)
            ->all();
    }

    /** Die Einheit, die einen Tag vertritt: dieselbe Reihenfolge wie oben auf Heute ({@see TrainingToday::lead()}). */
    private function main(array $items): ?array
    {
        return TrainingToday::lead($items);
    }

    /**
     * Zeigt der Tag „Pause“? Ja, wenn er in der Trainingspause liegt, nichts
     * gelaufen wurde und außer einem Ruhetag nichts dasteht. Wer in der
     * Pause trotzdem trainiert oder sich etwas einplant, sieht das.
     *
     * @param  array{from: CarbonImmutable, until: CarbonImmutable, reason: ?string}|null  $span
     * @param  list<array<string, mixed>>  $items
     */
    private static function showsPause(?array $span, string $date, array $items, float $runKm): bool
    {
        if (! $span || $date < $span['from']->toDateString() || $date > $span['until']->toDateString()) {
            return false;
        }
        if ($runKm > 0) {
            return false;
        }

        return ! array_filter($items, fn ($it) => $it['type'] !== 'rest');
    }

    /**
     * Die Pausentage dieser Woche mit einem Satz dazu, oder null.
     *
     * @param  list<array<string, mixed>>  $days
     * @return array{days: list<string>, running: bool, reason: ?string, line: string}|null
     */
    private function weekPause(?array $span, array $days, CarbonImmutable $today): ?array
    {
        $dates = array_values(array_map(fn ($d) => $d['date'], array_filter($days, fn ($d) => $d['state'] === 'pause')));
        if (! $span || ! $dates) {
            return null;
        }

        $running = $today->toDateString() <= $span['until']->toDateString() && $today->toDateString() >= $span['from']->toDateString();
        $why     = $span['reason'] ? " ({$span['reason']})" : '';
        $short   = fn (string $d) => CarbonImmutable::parse($d)->locale('de')->isoFormat('dd');
        $sunday  = end($days)['date'];

        if ($running) {
            $until = $span['until'];
            $line  = $until->toDateString() <= $sunday
                ? 'Pause bis ' . $until->locale('de')->isoFormat('dddd') . $why . '.'
                : 'Pause bis ' . $until->format('d.m.') . $why . '.';
        } else {
            $first = $dates[0];
            $last  = end($dates);
            $line  = ($first === $last ? "Pause am {$short($first)}" : "Pause {$short($first)} bis {$short($last)}") . $why . '.';

            // Was nach der Pause in dieser Woche noch kommt.
            $open = [];
            foreach ($days as $d) {
                foreach ($d['items'] as $it) {
                    if ($d['date'] >= $today->toDateString() && $it['type'] !== 'rest' && $it['status'] === 'planned') {
                        $open[] = $it + ['weekday' => CarbonImmutable::parse($d['date'])->locale('de')->isoFormat('dddd'), 'today' => $d['date'] === $today->toDateString()];
                    }
                }
            }
            // Am ersten Tag nach der Pause: „Die Woche beginnt für dich heute“.
            $lead = $span['until']->addDay()->toDateString() === $today->toDateString()
                ? ' Die Woche beginnt für dich heute: noch '
                : ' Diese Woche noch ';
            if (count($open) === 1) {
                $line .= $lead . 'eine Einheit ' . ($open[0]['today'] ? 'heute' : "am {$open[0]['weekday']}") . '.';
            } elseif ($open) {
                $line .= $lead . count($open) . ' Einheiten.';
            }
        }

        return ['days' => $dates, 'running' => $running, 'reason' => $span['reason'], 'line' => $line];
    }

    /**
     * Die letzte Trainingspause mit den Tagen, die „Pause“ zeigen — für
     * Ansichten, die mehr als eine Woche zeichnen (Planseite, Kalender).
     * Dieselbe Regel wie in {@see week()}.
     *
     * @return array{from: string, until: string, reason: ?string, running: bool, label: string, days: list<string>}|null
     */
    public function pause(User $user): ?array
    {
        $span = $user->runnerProfile?->pauseSpan();
        if (! $span) {
            return null;
        }

        // Eine sehr lange Pause: die letzten Monate reichen für jede Ansicht.
        $from  = $span['from']->max($span['until']->subDays(self::PAUSE_DAYS_SHOWN - 1));
        $until = $span['until'];
        $today = CarbonImmutable::today();

        $busy = [];
        foreach ($this->sessions($user, $from, $until) as $s) {
            if ($s->type !== 'rest') {
                $busy[$s->planned_date->toDateString()] = true;
            }
        }
        foreach ($this->appointments($user, $from, $until) as $a) {
            $busy[$a['planned_date']] = true;
        }
        foreach ($this->runKmByDay($user, $from, $until) as $date => $km) {
            if ($km > 0) {
                $busy[$date] = true;
            }
        }

        $days = [];
        for ($d = $from; $d->lte($until); $d = $d->addDay()) {
            if (! isset($busy[$d->toDateString()])) {
                $days[] = $d->toDateString();
            }
        }

        return [
            'from'    => $span['from']->toDateString(),
            'until'   => $until->toDateString(),
            'reason'  => $span['reason'],
            'running' => $today->gte($span['from']) && $today->lte($until),
            'label'   => $span['reason'] ? "Pause · {$span['reason']}" : 'Pause',
            'days'    => $days,
        ];
    }

    /** done · today · open · rest · empty (und `pause`, siehe {@see showsPause()}) */
    private function state(?array $main, float $runKm, string $date, string $today): string
    {
        if ($runKm > 0 || ($main && $main['status'] === 'completed')) {
            return 'done';
        }
        if (! $main) {
            return $date === $today ? 'today' : 'empty';
        }
        if ($main['type'] === 'rest') {
            return 'rest';
        }

        return $date === $today ? 'today' : 'open';
    }

    /** @return array<string, mixed> */
    private function item(TrainingSession $s): array
    {
        return [
            'id'           => $s->id,
            'date'         => $s->planned_date->toDateString(),
            'type'         => $s->type,
            'sport_type'   => $s->sport_type,
            'title'        => $s->title,
            'day_part'     => $s->dayPartLabel(),
            'status'       => $s->status,
            'run'          => $s->isRun(),
            'planned_km'   => self::plannedKm($s),
            'distance_km'  => $s->distance_km !== null ? (float) $s->distance_km : null,
            'duration_min' => $s->duration_min !== null ? (int) $s->duration_min : null,
            'activity_id'  => $s->activity_id,
            'unplanned'    => (bool) $s->was_unplanned,
            'planless'     => ! $s->training_plan_id,
            'appointment'  => false,
            // Der Kennenlernlauf: der Coach-Satz begrüßt, solange er offen ist.
            'intro'        => $s->isIntroRun(),
            'session'      => $s,
        ];
    }

    /** @return array<string, mixed> */
    private function appointmentItem(array $a): array
    {
        return [
            'id'           => $a['id'],
            'date'         => $a['planned_date'],
            'type'         => $a['type'],
            'sport_type'   => null,
            'title'        => $a['title'],
            'status'       => 'appointment',
            'run'          => in_array($a['type'], TrainingSession::RUN_TYPES, true),
            'planned_km'   => 0.0,
            'distance_km'  => null,
            'duration_min' => null,
            'activity_id'  => null,
            'unplanned'    => false,
            'planless'     => true,
            'appointment'  => true,
            'intro'        => false,
            'session'      => null,
            'raw'          => $a,
        ];
    }

    /**
     * Die Woche für das Frontend (ohne Modelle).
     *
     * @return array<string, mixed>
     */
    public function present(array $week): array
    {
        $strip = fn (?array $i) => $i ? array_diff_key($i, ['session' => true, 'raw' => true]) : null;

        $week['days'] = array_map(fn ($d) => [
            ...$d,
            'items' => array_map($strip, $d['items']),
            'main'  => $strip($d['main']),
        ], $week['days']);

        return $week;
    }
}
