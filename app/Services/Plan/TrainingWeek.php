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
 */
class TrainingWeek
{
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
     *   planned_km: float, run_km: float, runs: int, open_runs: int, missed_runs: int, done_runs: int, plan_covers_week: bool, counts_from: string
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

        $days = [];
        for ($i = 0; $i < 7; $i++) {
            $date     = $monday->addDays($i)->toDateString();
            $dayItems = array_values(array_filter($items, fn ($it) => $it['date'] === $date));
            usort($dayItems, fn ($a, $b) => ($a['appointment'] <=> $b['appointment']));
            $main  = $this->main($dayItems);
            $runKm = round($runKmByDay[$date] ?? 0.0, 2);

            $days[] = [
                'date'       => $date,
                'items'      => $dayItems,
                'main'       => $main,
                'state'      => $this->state($main, $runKm, $date, $today->toDateString()),
                'planned_km' => round(array_sum(array_column($dayItems, 'planned_km')), 2),
                'run_km'     => $runKm,
            ];
        }

        $runs = array_values(array_filter($items, fn ($it) => $it['run'] && ! $it['unplanned'] && ! $it['appointment']));

        return [
            'monday'           => $monday->toDateString(),
            'sunday'           => $sunday->toDateString(),
            'days'             => $days,
            'planned_km'       => round(array_sum(array_column($runs, 'planned_km')), 1),
            'run_km'           => round(array_sum($runKmByDay), 1),
            'runs'             => count($runs),
            'open_runs'        => count(array_filter($runs, fn ($r) => $r['status'] === 'planned')),
            // Verpasst zählt weiter als geplant (Jan, 04.12.2026), ist aber
            // nicht mehr offen: „noch zwei Einheiten“ meint die kommenden.
            'missed_runs'      => count(array_filter($runs, fn ($r) => $r['status'] === TrainingSession::STATUS_MISSED)),
            'done_runs'        => count(array_filter($runs, fn ($r) => $r['status'] === 'completed')),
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

    /** done · today · open · rest · empty */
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
            'status'       => $s->status,
            'run'          => $s->isRun(),
            'planned_km'   => self::plannedKm($s),
            'distance_km'  => $s->distance_km !== null ? (float) $s->distance_km : null,
            'duration_min' => $s->duration_min !== null ? (int) $s->duration_min : null,
            'activity_id'  => $s->activity_id,
            'unplanned'    => (bool) $s->was_unplanned,
            'planless'     => ! $s->training_plan_id,
            'appointment'  => false,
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
