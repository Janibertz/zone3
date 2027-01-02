<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\User;
use App\Services\PlanContextBuilder;
use App\Services\WeeklyVolumeService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Der erste Plan eines neuen Kontos (Onboarding in vier Schritten, 05.12.2026).
 *
 * Regeln aus Jans Antworten:
 *  - „Wie viel läufst du zurzeit pro Woche?“ ist der Startumfang, solange das
 *    Konto keine eigenen Läufe hat, höchstens vier Wochen. Einsteiger (bis
 *    10 km) laufen in dieser Zeit nur locker.
 *  - Beginnt der Plan mitten in der Woche, ist in dieser Woche kein Lauf
 *    länger als der längste derselben Art in der Woche danach.
 *  - Bis vier freie Tage wird an allen gelaufen, die gesperrten Tage sind die
 *    Ruhetage. Ab fünf freien Tagen bleibt einer davon frei wie bisher.
 *  - Der eine lange Tag („Langer Lauf am“) gehört dem langen Lauf, auch wenn
 *    bei 5 und 10 km die harte Einheit zuerst an der Reihe ist.
 *  - Unter gleich langen Tagen hält die harte Einheit einen Tag Abstand zum
 *    langen Lauf und zum Kennenlernlauf (und umgekehrt).
 *
 * Feste Gegenwart: Mittwoch, 09.12.2026. Das Gerüst hängt an Wochengrenzen.
 */
class StartingVolumeTest extends TestCase
{
    use RefreshDatabase;

    private const NOW = '2026-12-09 10:00:00';

    private const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    private const RUNS = ['easy_run', 'tempo_run', 'interval', 'long_run', 'progressive_run', 'test_run'];

    private const HARD = ['tempo_run', 'interval', 'test_run', 'progressive_run'];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::NOW);
        CarbonImmutable::setTestNow(self::NOW);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /**
     * @param array<string, int> $grid  Wochentag → Minuten
     */
    private function athlete(array $grid, ?int $statedKm, ?float $threshold = 5.5, ?string $statedOn = null): User
    {
        $user = User::factory()->onboarded()->create();

        $week = [];
        foreach (self::DAYS as $day) {
            $week[$day] = isset($grid[$day])
                ? ['available' => true, 'duration_min' => $grid[$day]]
                : ['available' => false, 'duration_min' => 0];
        }

        $profile = new RunnerProfile(['user_id' => $user->id]);
        $profile->user_id               = $user->id;
        $profile->threshold_speed       = $threshold;
        $profile->weekly_availability   = $week;
        $profile->starting_weekly_km    = $statedKm;
        $profile->starting_weekly_km_on = $statedKm === null ? null : ($statedOn ?? Carbon::today()->toDateString());
        $profile->save();

        return $user->fresh();
    }

    private function race(User $user, string $distance = 'half_marathon'): Event
    {
        return Event::create([
            'user_id' => $user->id, 'name' => 'Rennen', 'event_date' => '2027-04-25',
            'race_distance' => $distance, 'priority' => 'A',
            'target_time_hours' => 0, 'target_time_minutes' => 0,
        ])->fresh();
    }

    /** @return array<string, array<string, mixed>> Datum → Tag des Gerüsts */
    private function skeleton(User $user, string $distance = 'half_marathon'): array
    {
        return app(PlanContextBuilder::class)->build($user, $this->race($user, $distance), [])->skeleton['days'];
    }

    /**
     * Die Läufe der Woche ab diesem Montag: Datum → Slot.
     *
     * @return array<string, array<string, mixed>>
     */
    private function runsOfWeek(array $days, string $monday): array
    {
        $runs = [];
        $from = CarbonImmutable::parse($monday);
        foreach ($days as $date => $day) {
            if (! CarbonImmutable::parse($date)->betweenIncluded($from, $from->addDays(6))) {
                continue;
            }
            foreach ($day['slots'] as $slot) {
                if (in_array($slot['type'], self::RUNS, true)) {
                    $runs[$date] = $slot;
                }
            }
        }

        return $runs;
    }

    // ── Startumfang ─────────────────────────────────────────────────────────

    public function test_the_stated_volume_is_the_ceiling_of_an_account_without_runs(): void
    {
        $user = $this->athlete(['monday' => 60, 'wednesday' => 60, 'friday' => 60, 'saturday' => 90], 18);

        $volume = app(WeeklyVolumeService::class)->forUser($user->id);

        $this->assertSame(18.0, $volume['next_week_max']);
        $this->assertTrue($volume['stated']);
        $this->assertFalse($volume['starter']);
        // Gemessen ist nichts: Zielprüfung und Interview lesen es weiter so.
        $this->assertFalse($volume['has_data']);
    }

    public function test_not_running_yet_still_leaves_room_for_a_few_short_runs(): void
    {
        $user = $this->athlete(['monday' => 60, 'wednesday' => 60, 'saturday' => 90], 0);

        $volume = app(WeeklyVolumeService::class)->forUser($user->id);

        $this->assertSame(6.0, $volume['next_week_max']);
        $this->assertTrue($volume['starter']);
    }

    public function test_without_an_answer_nothing_changes(): void
    {
        $user = $this->athlete(['monday' => 60, 'wednesday' => 60, 'saturday' => 90], null);

        $volume = app(WeeklyVolumeService::class)->forUser($user->id);

        $this->assertSame(0.0, $volume['next_week_max']);
        $this->assertArrayNotHasKey('stated', $volume);
    }

    public function test_the_answer_expires_after_four_weeks(): void
    {
        $user = $this->athlete(['monday' => 60, 'wednesday' => 60, 'saturday' => 90], 18, 5.5, '2026-11-11');

        $volume = app(WeeklyVolumeService::class)->forUser($user->id);

        $this->assertArrayNotHasKey('stated', $volume);
        $this->assertSame(0.0, $volume['next_week_max']);
    }

    public function test_one_day_before_the_four_weeks_end_it_still_counts(): void
    {
        $user = $this->athlete(['monday' => 60, 'wednesday' => 60, 'saturday' => 90], 18, 5.5, '2026-11-12');

        $this->assertTrue(app(WeeklyVolumeService::class)->forUser($user->id)['stated'] ?? false);
    }

    public function test_runs_from_before_the_answer_beat_the_self_assessment(): void
    {
        $user = $this->athlete(['monday' => 60, 'wednesday' => 60, 'saturday' => 90], 45);

        // Verlauf aus Strava oder FIT-Dateien: zwei Wochen mit je 12 km.
        foreach (['2026-11-24 07:00:00', '2026-12-01 07:00:00'] as $start) {
            Activity::create([
                'user_id' => $user->id, 'strava_id' => random_int(1, PHP_INT_MAX), 'name' => 'Lauf', 'type' => 'Run',
                'distance' => 12000, 'moving_time' => 4200, 'elapsed_time' => 4200, 'start_date' => $start,
            ]);
        }

        $volume = app(WeeklyVolumeService::class)->forUser($user->id);

        $this->assertArrayNotHasKey('stated', $volume);
        $this->assertTrue($volume['has_data']);
        $this->assertLessThan(20, $volume['next_week_max']);
    }

    public function test_a_starter_gets_no_hard_session_while_the_answer_applies(): void
    {
        $days = $this->skeleton($this->athlete(['monday' => 60, 'wednesday' => 60, 'friday' => 60, 'saturday' => 90], 8));

        $types = [];
        foreach ($days as $day) {
            foreach ($day['slots'] as $slot) {
                $types[] = $slot['type'];
            }
        }

        $this->assertNotEmpty(array_intersect($types, self::RUNS));
        $this->assertSame([], array_values(array_intersect($types, self::HARD)));
    }

    /**
     * Der feste Termin bleibt, was er ist, auch für Einsteiger: Intervalle
     * im Laufclub sind hart. Der Satz im Onboarding nennt ihn darum als
     * Ausnahme (`availabilityFeedback()`), statt „nur locker“ zu versprechen.
     */
    public function test_a_starter_keeps_a_hard_fixed_appointment(): void
    {
        $user    = $this->athlete(['monday' => 60, 'wednesday' => 60, 'friday' => 60, 'saturday' => 90], 8);
        $profile = $user->runnerProfile;
        $week    = $profile->weekly_availability;
        $week['monday']['fixed'] = ['type' => 'interval', 'label' => 'Laufclub'];
        $profile->weekly_availability = $week;
        $profile->save();

        $hard = [];
        foreach ($this->skeleton($user->fresh()) as $date => $day) {
            foreach ($day['slots'] as $slot) {
                if (in_array($slot['type'], self::HARD, true)) {
                    $hard[] = CarbonImmutable::parse($date)->englishDayOfWeek;
                }
            }
        }

        $this->assertNotSame([], $hard, 'der Laufclub bleibt hart');
        $this->assertSame(['Monday'], array_values(array_unique($hard)), 'sonst nichts Hartes');
    }

    public function test_from_ten_kilometres_up_the_week_has_its_hard_session(): void
    {
        $days = $this->skeleton($this->athlete(['monday' => 60, 'wednesday' => 60, 'friday' => 60, 'saturday' => 90], 18));

        $hard = array_filter($this->runsOfWeek($days, '2026-12-14'), fn ($slot) => in_array($slot['type'], self::HARD, true));

        $this->assertCount(1, $hard);
    }

    /**
     * Jan, 02.01.2027 (Dev-Konto, „10–25 km“): Intervalle 45 min, die
     * lockeren Läufe daneben nur 20 min. Mit Startangabe gibt zuerst die
     * harte Einheit nach (bis 30 min), dann die lockeren Läufe.
     */
    public function test_with_a_stated_volume_the_hard_session_gives_way_before_the_easy_runs(): void
    {
        $days = $this->skeleton($this->athlete(['monday' => 60, 'wednesday' => 45, 'friday' => 60, 'saturday' => 90], 18));

        $week = $this->runsOfWeek($days, '2026-12-14');
        $easy = array_filter($week, fn ($slot) => $slot['type'] === 'easy_run');
        $hard = array_filter($week, fn ($slot) => in_array($slot['type'], self::HARD, true));

        $this->assertCount(1, $hard);
        $this->assertNotEmpty($easy);
        foreach ($easy as $date => $slot) {
            // Vorher 20 min: mehr gibt der Deckel (18 km + 8 %) neben dem langen Lauf nicht her.
            $this->assertGreaterThan(\App\Services\WeeklyPatternService::MIN_USEFUL_RUN_MINUTES, $slot['target_min'], "lockerer Lauf am {$date}");
        }
        $this->assertSame(30, array_values($hard)[0]['target_min']);
    }

    /** Ohne Startangabe (echte Läufe) bleibt die harte Einheit bei ihren 45 Minuten. */
    public function test_with_real_runs_the_hard_session_keeps_its_minimum(): void
    {
        $user = $this->athlete(['monday' => 60, 'wednesday' => 45, 'friday' => 60, 'saturday' => 90], null);
        foreach (range(1, 18) as $i) {
            \App\Models\Activity::create([
                'user_id' => $user->id, 'strava_id' => 90000 + $i, 'name' => 'Lauf', 'type' => 'Run',
                'start_date' => Carbon::parse(self::NOW)->subDays($i * 2)->setTime(7, 0), 'distance' => 3000,
                'moving_time' => 1100, 'elapsed_time' => 1100, 'average_speed' => 2.7,
            ]);
        }

        $hard = array_filter($this->runsOfWeek($this->skeleton($user), '2026-12-14'), fn ($slot) => in_array($slot['type'], self::HARD, true));
        foreach ($hard as $slot) {
            $this->assertGreaterThanOrEqual(45, $slot['target_min']);
        }
    }

    public function test_the_long_run_lands_on_the_day_with_the_most_time(): void
    {
        $days = $this->skeleton($this->athlete(['monday' => 45, 'wednesday' => 45, 'friday' => 45, 'sunday' => 120], 18));

        $long = array_keys(array_filter($this->runsOfWeek($days, '2026-12-14'), fn ($slot) => $slot['type'] === 'long_run'));

        $this->assertSame(['2026-12-20'], $long); // Sonntag
    }

    public function test_the_week_fits_the_stated_volume(): void
    {
        $days = $this->skeleton($this->athlete(['monday' => 60, 'wednesday' => 60, 'friday' => 60, 'saturday' => 90], 18));

        $km = array_sum(array_map(fn ($slot) => (float) ($slot['target_km'] ?? 0), $this->runsOfWeek($days, '2026-12-14')));

        // 18 km Angabe plus die Steigerung der zweiten Woche; die
        // Mindestdauern der Läufe (45 min Tempo, 30 min locker) dürfen den
        // Deckel etwas überziehen. Ohne Angabe wären es hier über 30 km.
        $this->assertGreaterThan(10, $km);
        $this->assertLessThanOrEqual(18 * 1.25, $km);
    }

    public function test_without_a_threshold_the_plan_still_has_distances(): void
    {
        $days = $this->skeleton($this->athlete(['monday' => 60, 'wednesday' => 60, 'friday' => 60, 'saturday' => 90], 18, null));

        foreach ($this->runsOfWeek($days, '2026-12-14') as $date => $slot) {
            $this->assertNotNull($slot['target_km'] ?? null, "Lauf am {$date} ohne Strecke");
        }
    }

    // ── Erste, angeschnittene Woche ─────────────────────────────────────────

    public function test_no_run_in_a_partial_first_week_is_longer_than_next_weeks(): void
    {
        $days = $this->skeleton($this->athlete(
            ['monday' => 90, 'tuesday' => 90, 'wednesday' => 90, 'thursday' => 90, 'friday' => 90, 'saturday' => 120],
            32,
        ));

        $limit = ['hard' => 0, 'easy' => 0];
        foreach ($this->runsOfWeek($days, '2026-12-14') as $slot) {
            if ($slot['type'] === 'long_run') {
                continue;
            }
            $kind         = in_array($slot['type'], self::HARD, true) ? 'hard' : 'easy';
            $limit[$kind] = max($limit[$kind], (int) $slot['target_min']);
        }
        $this->assertGreaterThan(0, max($limit));

        $first = $this->runsOfWeek($days, '2026-12-07');
        $this->assertNotEmpty($first);
        foreach ($first as $date => $slot) {
            if ($slot['type'] === 'long_run' || ! empty($slot['intro'])) {
                continue;
            }
            $kind = in_array($slot['type'], self::HARD, true) ? 'hard' : 'easy';
            $max  = $limit[$kind] ?: max($limit);
            $this->assertLessThanOrEqual($max, (int) $slot['target_min'], "Lauf am {$date} ist länger als alles in der Woche danach");
        }
    }

    // ── Ruhetage ────────────────────────────────────────────────────────────

    public function test_with_three_free_days_all_three_are_run(): void
    {
        $days = $this->skeleton($this->athlete(['tuesday' => 60, 'thursday' => 60, 'saturday' => 90], 25));

        $this->assertSame(
            ['2026-12-15', '2026-12-17', '2026-12-19'],
            array_keys($this->runsOfWeek($days, '2026-12-14')),
        );
    }

    public function test_with_four_free_days_all_four_are_run(): void
    {
        $days = $this->skeleton($this->athlete(['monday' => 60, 'wednesday' => 60, 'friday' => 60, 'saturday' => 90], 32));

        $this->assertSame(
            ['2026-12-14', '2026-12-16', '2026-12-18', '2026-12-19'],
            array_keys($this->runsOfWeek($days, '2026-12-14')),
        );
    }

    public function test_with_five_free_days_one_of_them_stays_a_rest_day(): void
    {
        $days = $this->skeleton($this->athlete(
            ['monday' => 60, 'tuesday' => 60, 'wednesday' => 60, 'friday' => 60, 'saturday' => 90],
            40,
        ));

        $this->assertCount(4, $this->runsOfWeek($days, '2026-12-14'));
    }

    public function test_the_blocked_days_are_the_rest_days_and_no_free_day_is_turned_into_one(): void
    {
        $days = $this->skeleton($this->athlete(['monday' => 60, 'wednesday' => 60, 'friday' => 60, 'saturday' => 90], 32));

        foreach (['2026-12-14', '2026-12-16', '2026-12-18', '2026-12-19'] as $date) {
            $types = array_column($days[$date]['slots'], 'type');
            $this->assertNotContains('rest', $types, "Freier Tag {$date} ist ein Ruhetag");
        }
    }

    // ── Der eine lange Tag ──────────────────────────────────────────────────

    /**
     * Das Onboarding fragt „Langer Lauf am“ und gibt den anderen Tagen eine
     * Stunde. Bei 10 km ist die harte Einheit zuerst an der Reihe und nahm
     * sich den Tag mit der meisten Zeit: Intervalle über 75 Minuten am
     * Sonntag, kein langer Lauf in der ganzen Woche.
     */
    public function test_the_only_long_day_goes_to_the_long_run_not_to_the_hard_session(): void
    {
        foreach (['10km', '5km'] as $distance) {
            $days = $this->skeleton($this->athlete(
                ['monday' => 60, 'tuesday' => 60, 'thursday' => 60, 'friday' => 60, 'sunday' => 120],
                32,
            ), $distance);

            $runs = $this->runsOfWeek($days, '2026-12-14');

            $this->assertSame('long_run', $runs['2026-12-20']['type'] ?? null, "{$distance}: kein langer Lauf am langen Tag");
            $hard = array_filter($runs, fn ($slot) => in_array($slot['type'], self::HARD, true));
            $this->assertCount(1, $hard, "{$distance}: die harte Einheit fehlt");
            $this->assertNotSame('2026-12-20', array_key_first($hard));
        }
    }

    public function test_with_two_long_days_the_hard_session_still_takes_the_longest(): void
    {
        $days = $this->skeleton($this->athlete(
            ['monday' => 60, 'tuesday' => 60, 'thursday' => 60, 'saturday' => 90, 'sunday' => 120],
            32,
        ), '10km');

        $runs = $this->runsOfWeek($days, '2026-12-14');

        $this->assertContains($runs['2026-12-20']['type'], self::HARD);
        $this->assertSame('long_run', $runs['2026-12-19']['type']);
    }

    public function test_without_a_day_for_the_long_run_the_hard_session_is_planned_as_before(): void
    {
        $days = $this->skeleton($this->athlete(
            ['monday' => 45, 'wednesday' => 60, 'friday' => 45, 'sunday' => 45],
            32,
        ), '10km');

        $runs = $this->runsOfWeek($days, '2026-12-14');

        $this->assertNotContains('long_run', array_column($runs, 'type'));
        $this->assertContains($runs['2026-12-16']['type'], self::HARD);
    }

    // ── Abstand zwischen harter Einheit und langem Lauf ─────────────────────

    /** Datum → Typ der Läufe einer Woche, für lesbare Fehlermeldungen. */
    private function typesOfWeek(array $days, string $monday): array
    {
        return array_map(fn ($slot) => $slot['type'], $this->runsOfWeek($days, $monday));
    }

    private function hardDay(array $days, string $monday): ?string
    {
        foreach ($this->runsOfWeek($days, $monday) as $date => $slot) {
            if (in_array($slot['type'], self::HARD, true)) {
                return $date;
            }
        }

        return null;
    }

    /**
     * Jan, 05.12.2026: bei gleich langen Tagen nimmt die harte Einheit den,
     * der nicht neben dem langen Lauf liegt. Vorher entschied das Datum:
     * Montag, direkt nach dem langen Lauf am Sonntag.
     */
    public function test_with_equal_days_the_hard_session_keeps_a_day_from_the_long_run(): void
    {
        $days = $this->skeleton($this->athlete(
            ['monday' => 60, 'wednesday' => 60, 'friday' => 60, 'sunday' => 90],
            32,
        ));

        $week = $this->typesOfWeek($days, '2026-12-14');

        $this->assertSame('long_run', $week['2026-12-20'] ?? null, json_encode($week));
        $this->assertSame('2026-12-16', $this->hardDay($days, '2026-12-14'), json_encode($week));
    }

    /**
     * Der lange Lauf am Sonntag davor liegt außerhalb des Fensters, wenn der
     * Plan an einem Montag beginnt. Die Regel gilt trotzdem: der lange Lauf
     * steht jede Woche am selben Tag.
     */
    public function test_the_long_run_of_the_week_before_counts_even_outside_the_window(): void
    {
        Carbon::setTestNow('2026-12-14 10:00:00');
        CarbonImmutable::setTestNow('2026-12-14 10:00:00');

        $user = $this->athlete(['monday' => 60, 'wednesday' => 60, 'friday' => 60, 'sunday' => 90], 32);
        // Kein erster Plan: sonst nähme der Kennenlernlauf den Montag.
        $user->forceFill(['first_plan_at' => now()->subMonth()])->save();

        $days = $this->skeleton($user->fresh());
        $week = $this->typesOfWeek($days, '2026-12-14');

        $this->assertSame('2026-12-16', $this->hardDay($days, '2026-12-14'), json_encode($week));
    }

    /** Liegt der lange Lauf mitten in der Woche, zählen beide Nachbarn. */
    public function test_both_neighbours_of_a_long_run_in_the_middle_of_the_week_are_avoided(): void
    {
        $days = $this->skeleton($this->athlete(
            ['tuesday' => 60, 'wednesday' => 120, 'thursday' => 60, 'saturday' => 60],
            32,
        ));

        $week = $this->typesOfWeek($days, '2026-12-14');

        $this->assertSame('long_run', $week['2026-12-16'] ?? null, json_encode($week));
        $this->assertSame('2026-12-19', $this->hardDay($days, '2026-12-14'), json_encode($week));
    }

    /** Der Abstand entscheidet nur unter gleich langen Tagen. Mehr Zeit geht vor. */
    public function test_more_time_still_beats_the_distance_to_the_long_run(): void
    {
        $days = $this->skeleton($this->athlete(
            ['monday' => 75, 'wednesday' => 60, 'friday' => 60, 'sunday' => 120],
            32,
        ));

        $week = $this->typesOfWeek($days, '2026-12-14');

        $this->assertSame('long_run', $week['2026-12-20'] ?? null, json_encode($week));
        $this->assertSame('2026-12-14', $this->hardDay($days, '2026-12-14'), json_encode($week));
    }

    /** Nach dem Kennenlernlauf am ersten Tag folgt nicht gleich die harte Einheit. */
    public function test_the_hard_session_does_not_follow_the_intro_run_directly(): void
    {
        Carbon::setTestNow('2026-12-14 10:00:00');
        CarbonImmutable::setTestNow('2026-12-14 10:00:00');

        $days = $this->skeleton($this->athlete(
            ['monday' => 60, 'tuesday' => 60, 'thursday' => 60, 'saturday' => 90],
            32,
        ));

        $intro = array_filter($days['2026-12-14']['slots'], fn ($slot) => ! empty($slot['intro']));
        $week  = $this->typesOfWeek($days, '2026-12-14');

        $this->assertCount(1, $intro, 'Der Kennenlernlauf steht am ersten Tag');
        $this->assertSame('2026-12-17', $this->hardDay($days, '2026-12-14'), json_encode($week));
    }

    /**
     * Auch von der anderen Seite: bei 10 km ist die harte Einheit zuerst an
     * der Reihe. Der lange Lauf nimmt dann unter gleich langen Tagen den, der
     * nicht neben ihr liegt.
     */
    public function test_the_long_run_keeps_a_day_from_a_hard_session_placed_first(): void
    {
        $days = $this->skeleton($this->athlete(
            ['monday' => 90, 'tuesday' => 90, 'thursday' => 90],
            32,
        ), '10km');

        $week = $this->typesOfWeek($days, '2026-12-14');
        $hard = $this->hardDay($days, '2026-12-14');
        $long = array_search('long_run', $week, true);

        $this->assertNotNull($hard, json_encode($week));
        $this->assertNotFalse($long, json_encode($week));
        $this->assertGreaterThan(
            1,
            abs(CarbonImmutable::parse($hard)->diffInDays(CarbonImmutable::parse($long))),
            json_encode($week),
        );
    }
}
