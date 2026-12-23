<?php

namespace App\Services\Triathlon;

use App\Models\Activity;
use App\Models\Event;
use App\Models\User;
use App\Services\Bike\BikeWorkouts;
use App\Services\Multisport\WeeklyHours;
use App\Services\PeriodizationService;
use Carbon\CarbonImmutable;

/**
 * Die Woche eines Triathlon-Plans (Paket T1, Jans Antworten vom 20.12.2026).
 *
 * Läuft innerhalb von {@see \App\Services\WeeklyPatternService::build()},
 * nur für `events.sport = triathlon`. Ein Laufplan kommt nie hierher.
 *
 * Regeln:
 * - Das Wochenbudget sind Stunden ({@see WeeklyHours}), verteilt nach den
 *   Anteilen der Distanz auf Schwimmen, Rad und Laufen.
 * - Schwimmen nur an Beckentagen (`tri_pool_days`; ohne Angabe jeder Tag).
 * - Rad draußen nur an Rad-draußen-Tagen (`tri_bike_outdoor_days`), sonst
 *   auf der Rolle (`VirtualRide`).
 * - Eine Einheit am Tag; mit „Zwei am Tag“ (`tri_doubles`) darf das
 *   Schwimmen neben eine zweite Einheit.
 * - Ab dem Aufbau eine Koppel je Woche am langen Tag (Rad + 15 min Lauf,
 *   im Taper 10), nicht in Entlastung und Rennwoche.
 * - Ohne FTP in der ersten Planwoche der 20-Minuten-FTP-Test.
 * - Harte Einheiten nicht an zwei Tagen hintereinander; eine volle Woche
 *   behält einen Ruhetag.
 * - Schwimmen, Rad, Koppel und Renntag baut der Code
 *   ({@see TriathlonWorkouts}); Läufe bekommen wie im Laufplan Slots, die
 *   das Modell beschreibt und der Katalog baut.
 */
final class TriathlonSchedule
{
    /** Höchstens so viele harte Einheiten je Phase (Rad + Lauf zusammen). */
    public const MAX_HARD = [
        'base'      => 1,
        'build'     => 2,
        'peak'      => 2,
        'taper'     => 1,
        'race_week' => 0,
    ];

    /** Ein Tag ohne eingetragene Minuten zählt wie eine Stunde. */
    public const OPEN_DAY_MIN = 60;

    public const MIN_SESSION_MIN = 25;

    /** Mindestdauer je Art; darunter setzt die Einheit keinen Reiz. */
    public const FLOOR = [
        'swim'      => 25,
        'bike_long' => 45,
        'bike_easy' => 40,
        'bike_q'    => 45,
        'ftp'       => 55,
        'run_q'     => 35,
        'run_long'  => 40,
        'run_easy'  => 25,
    ];

    private array $ctx = [];

    public function __construct(
        private readonly TriathlonWorkouts $workouts,
        private readonly PeriodizationService $periodization,
    ) {}

    /**
     * Einmal je Gerüst: was über die Wochen gleich bleibt.
     *
     * @return array<string, mixed>
     */
    public function context(Event $event, ?int $planningPaceSec, ?array $comeback): array
    {
        $user    = $event->user_id ? User::with('runnerProfile')->find($event->user_id) : null;
        $profile = $user?->runnerProfile;

        return $this->ctx = [
            'event'       => $event,
            'user'        => $user,
            'distance'    => $event->race_distance,
            'pool_days'   => array_values((array) ($profile?->tri_pool_days ?? [])),
            'outdoor'     => array_values((array) ($profile?->tri_bike_outdoor_days ?? [])),
            'doubles'     => (bool) ($profile?->tri_doubles ?? false),
            'pool_length' => (int) ($profile?->tri_pool_length ?: 25),
            'ftp'         => $profile?->ftp ? (int) $profile->ftp : null,
            'bike_lthr'   => TriathlonWorkouts::bikeLthr($profile),
            'pace'        => $planningPaceSec,
            'comeback'    => ($comeback['step'] ?? null) !== null,
            'current'     => $user ? $this->currentHours($user) : 0.0,
            'began'       => $event->exists ? $this->periodization->planBegan($event) : CarbonImmutable::today(),
        ];
    }

    /** Der Laufkatalog kennt keine Triathlon-Distanzen; er bekommt die Laufstrecke. */
    public static function runDistanceKey(Event $event): string
    {
        $km = (float) ($event->triathlonLegs()['run_km'] ?? 5);

        return match (true) {
            $km >= 30 => 'marathon',
            $km >= 15 => 'half_marathon',
            $km >= 8  => '10k',
            default   => '5k',
        };
    }

    /**
     * Eine Woche planen. `$days` kommt mit den festen Terminen (Rennen,
     * Laufclub) schon belegt.
     *
     * @return array{planned: list<string>, dropped: list<string>, usable_days: int, hours: float|null, split: array|null}
     */
    public function planWeek(array &$days, array $dates, ?array $period): array
    {
        $ctx    = $this->ctx;
        $phase  = $period['phase'] ?? 'base';
        $phase  = $phase === 'past' ? 'race_week' : $phase;
        $recovery = (bool) ($period['recovery'] ?? false);

        $usable = array_values(array_filter($dates, fn ($d) => $days[$d]['available'] && ! $days[$d]['finalized']));
        $this->convertRaceDay($days, $usable);

        if (! $usable) {
            return ['planned' => [], 'dropped' => [], 'usable_days' => 0, 'hours' => null, 'split' => null];
        }

        $monday    = CarbonImmutable::parse($dates[0])->startOfWeek();
        $loadWeeks = $this->loadWeeks($monday);
        $available = array_sum(array_map(fn ($d) => $this->budget($days[$d]), $usable)) / 60;
        $hours     = WeeklyHours::target($ctx['distance'], $phase, $ctx['current'], $available, $loadWeeks, $recovery) ?? 3.0;
        $split     = WeeklyHours::split($ctx['distance'], $hours) ?? ['swim' => 40, 'bike' => 80, 'run' => 60];

        $maxHard = $ctx['comeback'] ? 0 : (self::MAX_HARD[$phase] ?? 1);
        if ($recovery) {
            $maxHard = min($maxHard, 1);
        }

        $raceWeek = $phase === 'race_week';
        $brick    = ! $ctx['comeback'] && ! $recovery && in_array($phase, ['build', 'peak', 'taper'], true);
        // FTP-Test in Woche 1 (Jan); trägt sie nur einen Tag, in Woche 2.
        $ftpTest  = ! $ctx['comeback'] && ! $ctx['ftp'] && ! $raceWeek && empty($this->ctx['ftp_planned'])
            && $monday->lte($ctx['began']->startOfWeek()->addWeek())
            && (count($usable) >= 2 || $monday->gt($ctx['began']->startOfWeek()));

        // Wie viele Einheiten je Sportart die Minuten tragen.
        $brickRun = $brick ? ($phase === 'taper' ? TriathlonWorkouts::BRICK_RUN_MIN_TAPER : TriathlonWorkouts::BRICK_RUN_MIN) : 0;
        $runMin   = max(0, $split['run'] - $brickRun);

        $swims = $raceWeek ? 1 : ($split['swim'] >= 150 ? 3 : ($split['swim'] >= 60 ? 2 : 1));
        $bikes = $raceWeek ? 1 : ($split['bike'] >= 240 ? 3 : ($split['bike'] >= 90 ? 2 : 1));
        $runs  = $raceWeek ? 1 : ($runMin >= 100 ? 3 : ($runMin >= 50 ? 2 : 1));

        // Was schon steht (Laufclub, ein anderes Rennen), zählt mit.
        $hard = 0;
        foreach ($usable as $d) {
            foreach ($days[$d]['slots'] as $slot) {
                if (! empty($slot['hard'])) $hard++;
                if (in_array($slot['type'], ['easy_run', 'tempo_run', 'interval', 'long_run', 'race_prep'], true) && empty($slot['system'])) {
                    $runs = max(0, $runs - 1);
                }
            }
        }

        $longDay = $this->longDay($days, $usable);

        // Minuten je Einheit.
        $longBike  = $bikes > 1 ? (int) round($split['bike'] * 0.55) : $split['bike'];
        $otherBike = $bikes > 1 ? (int) round(($split['bike'] - $longBike) / ($bikes - 1)) : 0;
        $swimEach  = (int) round($split['swim'] / max(1, $swims));
        $runQ      = (int) round($runMin * ($runs >= 3 ? 0.30 : 0.45));
        $longRun   = $runs >= 2 ? (int) round($runMin * ($runs >= 3 ? 0.40 : 0.55)) : $runMin;
        $easyRun   = $runs >= 3 ? max(self::MIN_SESSION_MIN, $runMin - $runQ - $longRun) : $runQ;

        // Reihenfolge = was zuerst einen Tag bekommt.
        $queue = [];
        if ($ftpTest) {
            $queue[] = ['kind' => 'ftp', 'min' => 55, 'hard' => true];
        }
        $queue[] = $brick
            ? ['kind' => 'brick', 'min' => $longBike, 'run' => $brickRun]
            : ['kind' => 'bike_long', 'min' => $raceWeek ? min(45, $longBike) : $longBike];
        $queue[] = ['kind' => 'swim', 'min' => $swimEach, 'swim' => $this->swimKind($phase, 1)];
        if (! $ftpTest && $bikes > 1 && ! $raceWeek) {
            $queue[] = ['kind' => 'bike_q', 'min' => $otherBike, 'hard' => $phase !== 'base'];
        }
        if ($runs >= 1) {
            $quality  = ! $raceWeek && $phase !== 'base';
            $queue[] = $runs >= 2
                ? ['kind' => 'run_q', 'min' => $runQ, 'hard' => $quality]
                : ['kind' => 'run_easy', 'min' => $raceWeek ? min(30, $runMin) : $runMin];
        }
        if ($runs >= 2) {
            $queue[] = ['kind' => 'run_long', 'min' => $longRun];
        }
        if ($swims >= 2) {
            $queue[] = ['kind' => 'swim', 'min' => $swimEach, 'swim' => $this->swimKind($phase, 2)];
        }
        if ($ftpTest && $bikes > 1) {
            $queue[] = ['kind' => 'bike_easy', 'min' => $otherBike];
        }
        if ($runs >= 3) {
            $queue[] = ['kind' => 'run_easy', 'min' => $easyRun];
        }
        if ($bikes >= 3) {
            $queue[] = ['kind' => 'bike_easy', 'min' => $otherBike];
        }
        if ($swims >= 3) {
            $queue[] = ['kind' => 'swim', 'min' => $swimEach, 'swim' => TriathlonWorkouts::SWIM_EASY];
        }

        // Eine volle Woche behält einen Ruhetag: den mit der wenigsten Zeit.
        $reserved = null;
        $free = array_values(array_filter($usable, fn ($d) => empty($days[$d]['slots'])));
        if (count($usable) >= 6 && count($free) >= 6) {
            $reserved = collect($free)->reject(fn ($d) => $d === $longDay)
                ->sortBy(fn ($d) => [$this->budget($days[$d]), $d])->first();
        }

        $planned = [];
        $dropped = [];
        foreach ($queue as $item) {
            $isHard = ! empty($item['hard']);
            if ($isHard && $hard >= $maxHard) {
                // Keine harte Einheit mehr frei: dieselbe Sportart locker.
                $item['hard'] = false;
                $item['kind'] = match ($item['kind']) {
                    'run_q'  => 'run_easy',
                    'bike_q' => 'bike_easy',
                    default  => $item['kind'],
                };
                $isHard = false;
            }

            $date = $this->pickDay($days, $usable, $item, $longDay, $reserved);
            if ($date === null) {
                $dropped[] = $item['kind'];
                continue;
            }

            $slot = $this->slotFor($item, $days[$date], $phase);
            if ($slot === null) {
                $dropped[] = $item['kind'];
                continue;
            }

            $days[$date]['slots'][] = $slot;
            $planned[] = $item['kind'];
            if ($item['kind'] === 'ftp') {
                $this->ctx['ftp_planned'] = true;
            }
            if ($isHard) $hard++;
        }

        // Was jetzt noch leer ist, bleibt frei.
        foreach ($usable as $d) {
            if (empty($days[$d]['slots'])) {
                $days[$d]['rest'] = true;
            }
        }

        foreach ($usable as $d) {
            $days[$d]['tri'] = ['hours' => $hours, 'phase' => $phase];
        }

        return [
            'planned'     => $planned,
            'dropped'     => $dropped,
            'usable_days' => count($usable),
            'hours'       => $hours,
            'split'       => $split,
        ];
    }

    /** Der Renntag des Zielrennens wird die Triathlon-Einheit, nicht ein Lauf. */
    private function convertRaceDay(array &$days, array $usable): void
    {
        $event = $this->ctx['event'];

        foreach ($usable as $d) {
            foreach ($days[$d]['slots'] as $i => $slot) {
                if (empty($slot['race']) || $d !== $event->event_date?->format('Y-m-d')) {
                    continue;
                }

                $w = $this->workouts->race($event, $this->ctx['user'], $this->ctx['pace']);
                $days[$d]['slots'][$i] = [
                    'type'       => 'race_prep',
                    'sport'      => 'Triathlon',
                    'system'     => 'race',
                    'hard'       => true,
                    'fixed'      => true,
                    'label'      => $w['title'],
                    'race'       => $slot['race'],
                    'max_min'    => 0,
                    'target_min' => $w['duration_min'],
                    'workout'    => $w,
                ];
            }
        }
    }

    private function slotFor(array $item, array $day, string $phase): ?array
    {
        $budget = (int) ($day['budget_min'] ?? 0);
        // Zweite Einheit am Tag (nur Schwimmen mit „Zwei am Tag“): was das
        // Abendfenster oder der Rest des Tages hergibt.
        if (! empty($day['slots'])) {
            $used   = collect($day['slots'])->sum(fn ($s) => (int) ($s['target_min'] ?? 0));
            $budget = max((int) ($day['second_min'] ?? 0), $this->budget($day) - $used);
        }
        // Unter dem Mindestmaß einer Einheit lohnt sie nicht: hochsetzen,
        // solange der Tag es trägt, sonst fällt sie weg.
        $floor   = self::FLOOR[$item['kind']] ?? self::MIN_SESSION_MIN;
        $minutes = max($floor, (int) $item['min']);
        $minutes = min($minutes, $budget > 0 ? $budget : PHP_INT_MAX);
        if ($minutes < $floor && $item['kind'] !== 'brick') {
            return null;
        }

        $user     = $this->ctx['user'];
        $ftp      = $this->ctx['ftp'];
        $outdoor  = in_array(strtolower(CarbonImmutable::parse($day['date'])->englishDayOfWeek), $this->ctx['outdoor'], true);
        $runPhase = ['phase' => $phase, 'tri' => true];

        return match ($item['kind']) {
            'swim' => $this->system('Swim', 'swim', false, $budget,
                $this->workouts->swim($item['swim'], $minutes, $user, $this->ctx['pool_length'])),
            'bike_long', 'bike_easy' => $this->system($outdoor && $item['kind'] === 'bike_long' ? 'Ride' : 'VirtualRide', 'bike', false, $budget,
                $this->workouts->bike(BikeWorkouts::EASY, max(40, $minutes), $ftp, $outdoor && $item['kind'] === 'bike_long', $this->ctx['bike_lthr'] ?? null)),
            'bike_q' => $this->system('VirtualRide', 'bike', ! empty($item['hard']), $budget,
                $this->workouts->bike(! empty($item['hard']) ? ($phase === 'peak' ? BikeWorkouts::VO2 : BikeWorkouts::THRESHOLD) : BikeWorkouts::EASY, max(45, $minutes), $ftp, false, $this->ctx['bike_lthr'] ?? null)),
            'ftp' => $this->system('VirtualRide', 'ftp_test', true, $budget, $this->workouts->ftpTest()),
            'brick' => $this->brickSlot($item, $budget, $outdoor),
            'run_q' => [
                'type'       => $phase === 'peak' || ($phase === 'build' && (int) CarbonImmutable::parse($day['date'])->format('W') % 2 === 0) ? 'interval' : 'tempo_run',
                'hard'       => true,
                'max_min'    => $budget ?: $minutes,
                'target_min' => $minutes,
                'target_km'  => $this->km($minutes),
                'hard_min'   => $phase === 'taper' ? 12 : ($phase === 'peak' ? 18 : 20),
            ] + $runPhase,
            'run_long' => [
                'type'       => 'long_run',
                'hard'       => false,
                'max_min'    => $budget ?: $minutes,
                'target_min' => $minutes,
                'target_km'  => $this->km($minutes, 15),
            ] + $runPhase,
            default => [
                'type'       => 'easy_run',
                'hard'       => false,
                'max_min'    => $budget ?: $minutes,
                'target_min' => $minutes,
                'target_km'  => $this->km($minutes, 10),
            ] + $runPhase,
        };
    }

    private function brickSlot(array $item, int $budget, bool $outdoor): ?array
    {
        $run  = (int) $item['run'];
        $bike = (int) $item['min'];
        if ($budget > 0) {
            $bike = min($bike, $budget - $run);
        }
        if ($bike < 40) {
            return null;
        }

        return $this->system('Brick', 'brick', false, $budget,
            $this->workouts->brick($bike, $run, $this->ctx['ftp'], $this->ctx['pace'], $outdoor, $this->ctx['bike_lthr'] ?? null));
    }

    private function system(string $sport, string $kind, bool $hard, int $budget, array $workout): array
    {
        return [
            'type'       => 'cross_training',
            'sport'      => $sport,
            'system'     => $kind,
            'hard'       => $hard,
            'max_min'    => $budget,
            'target_min' => $workout['duration_min'],
            'workout'    => $workout,
        ] + ($hard ? ['hard_min' => $kind === 'ftp_test' ? 25 : 30] : []);
    }

    /**
     * Den Tag für eine Einheit wählen.
     *
     * Koppel und langes Rad an den langen Tag, Schwimmen an einen
     * Beckentag, harte Einheiten nicht neben eine andere harte.
     */
    private function pickDay(array $days, array $usable, array $item, ?string $longDay, ?string $reserved): ?string
    {
        $kind = $item['kind'];
        $hard = ! empty($item['hard']);

        $free = array_values(array_filter($usable, fn ($d) => empty($days[$d]['slots']) && $d !== $reserved));

        if (in_array($kind, ['brick', 'bike_long'], true) && $longDay && in_array($longDay, $free, true)) {
            return $longDay;
        }

        $candidates = $free;
        if ($kind === 'swim' && $this->ctx['pool_days']) {
            $candidates = array_values(array_filter($free, fn ($d) => $this->isPoolDay($d)));
        }
        if ($kind !== 'brick' && $kind !== 'bike_long' && count($candidates) > 1) {
            $candidates = array_values(array_filter($candidates, fn ($d) => $d !== $longDay)) ?: $candidates;
        }

        // Zwei am Tag: Schwimmen darf neben eine lockere Einheit, wenn der
        // Tag ein zweites Fenster hat oder genug Zeit.
        if (! $candidates && $kind === 'swim' && $this->ctx['doubles']) {
            $candidates = array_values(array_filter($usable, fn ($d) => (! $this->ctx['pool_days'] || $this->isPoolDay($d))
                && count($days[$d]['slots']) === 1
                && empty($days[$d]['slots'][0]['race'])
                && $this->budget($days[$d]) + (int) ($days[$d]['second_min'] ?? 0)
                    - (int) ($days[$d]['slots'][0]['target_min'] ?? 0) >= 30));
        }

        if (! $candidates) {
            return null;
        }

        $hardOn = fn (string $d) => isset($days[$d]) && collect($days[$d]['slots'])->contains(fn ($s) => ! empty($s['hard']));
        $score = function (string $d) use ($days, $hard, $hardOn, $kind, $longDay) {
            $prev = CarbonImmutable::parse($d)->subDay()->format('Y-m-d');
            $next = CarbonImmutable::parse($d)->addDay()->format('Y-m-d');
            $neighbourHard = $hardOn($prev) || $hardOn($next);
            $nextToLong = $longDay && in_array($longDay, [$prev, $next], true);

            return [
                $hard && $neighbourHard ? 1 : 0,
                $hard && $nextToLong ? 1 : 0,
                $kind === 'run_long' ? -$this->budget($days[$d]) : 0,
                $hard ? -$this->budget($days[$d]) : 0,
                $d,
            ];
        };

        usort($candidates, fn ($a, $b) => $score($a) <=> $score($b));

        return $candidates[0];
    }

    /** Der Tag mit der meisten Zeit, bei Gleichstand der spätere (Wochenende). */
    private function longDay(array $days, array $usable): ?string
    {
        $free = array_values(array_filter($usable, fn ($d) => empty($days[$d]['slots'])));

        return collect($free)->sortBy(fn ($d) => [-$this->budget($days[$d]), -strtotime($d)])->first();
    }

    private function swimKind(string $phase, int $nth): string
    {
        return match ($phase) {
            'race_week'     => TriathlonWorkouts::SWIM_OPENER,
            'build', 'peak' => $nth === 1 ? TriathlonWorkouts::SWIM_THRESHOLD : TriathlonWorkouts::SWIM_EASY,
            'taper'         => $nth === 1 ? TriathlonWorkouts::SWIM_THRESHOLD : TriathlonWorkouts::SWIM_EASY,
            default         => $nth === 1 ? TriathlonWorkouts::SWIM_TECHNIQUE : TriathlonWorkouts::SWIM_EASY,
        };
    }

    private function isPoolDay(string $date): bool
    {
        return in_array(strtolower(CarbonImmutable::parse($date)->englishDayOfWeek), $this->ctx['pool_days'], true);
    }

    private function budget(array $day): int
    {
        return (int) ($day['budget_min'] ?? 0) ?: self::OPEN_DAY_MIN;
    }

    private function km(int $minutes, int $slower = 0): ?float
    {
        $pace = $this->ctx['pace'];

        return $pace ? round($minutes * 60 / ($pace + $slower), 1) : null;
    }

    /** Belastungswochen seit dem Planstart: drei von vier Wochen. */
    private function loadWeeks(CarbonImmutable $monday): int
    {
        $weeks = (int) floor($this->ctx['began']->startOfWeek()->diffInDays($monday, false) / 7);

        return max(0, $weeks - intdiv(max(0, $weeks), 4));
    }

    /** Ausdauerstunden je Woche der letzten vier Wochen, ohne Alltag. */
    private function currentHours(User $user): float
    {
        $seconds = Activity::where('user_id', $user->id)
            ->where('start_date', '>=', now()->subDays(28))
            ->whereIn('type', ['Swim', 'Ride', 'VirtualRide', 'Run', 'TrailRun', 'VirtualRun'])
            ->get(['type', 'distance', 'moving_time', 'elapsed_time'])
            ->reject(fn (Activity $a) => $a->isEveryday())
            ->sum(fn (Activity $a) => (int) ($a->moving_time ?: $a->elapsed_time));

        return round($seconds / 3600 / 4, 2);
    }
}
