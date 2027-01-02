<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\User;
use App\Services\Plan\VolumeCurve;
use App\Services\PlanContextBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Die Wochenkurve bis zum Rennen (Jan, 02.01.2027): dieselbe Formel wie das
 * Gerüst ({@see VolumeCurve::weekBudget()}), für alle drei Stufen, ohne Modell.
 */
class VolumeCurveTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY    = '2027-01-04';   // ein Montag
    private const RACE_DAY = '2027-04-11';

    private int $seq = 1;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::TODAY.' 10:00');
        CarbonImmutable::setTestNow(self::TODAY.' 10:00');
        Http::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function athlete(int $minutes = 120, bool $preview = true): User
    {
        $user = User::factory()->onboarded()->create();
        $user->forceFill(['preview_enabled' => $preview])->save();

        $days = [];
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
            $days[$day] = ['available' => true, 'duration_min' => $minutes];
        }
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 5.0, 'weekly_availability' => $days]);

        for ($w = 6; $w >= 1; $w--) {
            foreach ([8, 10, 12] as $i => $km) {
                $date = CarbonImmutable::parse(self::TODAY)->subWeeks($w)->addDays($i * 2)->toDateString();
                Activity::create([
                    'user_id' => $user->id, 'strava_id' => $this->seq++, 'name' => 'Lauf', 'type' => 'Run',
                    'distance' => $km * 1000, 'moving_time' => $km * 330, 'elapsed_time' => $km * 330,
                    'start_date' => "{$date} 07:00:00",
                ]);
            }
        }

        return $user->fresh();
    }

    private function race(User $user, array $extra = []): Event
    {
        return Event::create(array_merge([
            'user_id' => $user->id, 'name' => 'Halbmarathon Hannover', 'event_date' => self::RACE_DAY,
            'race_distance' => 'half_marathon', 'priority' => 'A',
            'target_time_hours' => 1, 'target_time_minutes' => 45,
            'plan_start_date' => self::TODAY,
        ], $extra));
    }

    private function curve(User $user, Event $event): array
    {
        return app(VolumeCurve::class)->forEvent($user, $event->fresh());
    }

    public function test_the_first_two_weeks_are_the_ceilings_of_the_skeleton_for_each_step(): void
    {
        $user  = $this->athlete();
        $event = $this->race($user);

        foreach (array_keys(Event::VOLUME_STEPS) as $step) {
            $event->update(['volume_step' => $step]);
            $skeleton = app(PlanContextBuilder::class)
                ->build($user, $event->fresh(), [], CarbonImmutable::parse(self::TODAY)->addDays(13), persist: false)
                ->skeleton;
            $budgets = array_map(fn ($km) => round($km, 1), array_values($skeleton['budgets']));

            $weeks = $this->curve($user, $event)['steps'][$step]['weeks'];
            $this->assertSame($budgets[0], $weeks[0]['budget'], $step);
            $this->assertSame($budgets[1], $weeks[1]['budget'], $step);
        }

        Http::assertNothingSent();
    }

    public function test_recovery_halves_and_taper_and_race_week_shrink(): void
    {
        $user  = $this->athlete();
        $curve = $this->curve($user, $this->race($user));
        $weeks = $curve['steps']['normal']['weeks'];

        $this->assertSame(14, $curve['weeks']);
        $this->assertTrue($weeks[0]['now']);
        $this->assertTrue(end($weeks)['race']);
        $this->assertSame('race_week', end($weeks)['phase']);

        $recoveries = 0;
        foreach ($weeks as $i => $week) {
            if ($i > 0 && $week['recovery'] && ! $weeks[$i - 1]['recovery'] && $weeks[$i - 1]['phase'] !== 'taper') {
                // Nach einer Belastungswoche: die nächste Stufe, halbiert.
                $this->assertEqualsWithDelta($weeks[$i - 1]['budget'] * 1.08 * 0.5, $week['budget'], 0.15);
                $recoveries++;
            }
        }
        $this->assertGreaterThan(0, $recoveries);

        $taper = array_values(array_filter($weeks, fn ($w) => $w['phase'] === 'taper'));
        $this->assertNotEmpty($taper);
        $peak = $curve['steps']['normal']['peak'];
        foreach ($taper as $week) {
            $this->assertLessThan($peak['km'], $week['km']);
        }
        $this->assertLessThan($curve['steps']['normal']['before_race']['km'], end($weeks)['km']);
    }

    public function test_the_steps_differ_and_bold_reaches_the_highest_peak(): void
    {
        $user  = $this->athlete();
        $curve = $this->curve($user, $this->race($user));

        $this->assertLessThan($curve['steps']['normal']['peak']['km'], $curve['steps']['careful']['peak']['km']);
        $this->assertLessThan($curve['steps']['bold']['peak']['km'], $curve['steps']['normal']['peak']['km']);
        $this->assertSame(['careful' => 5, 'normal' => 8, 'bold' => 10], array_map(fn ($s) => $s['pct'], $curve['steps']));
        $this->assertSame('normal', $curve['step']);
    }

    public function test_the_weekly_time_caps_the_curve(): void
    {
        // 7 × 25 min: rund 29 km bei der Planungspace — die Kurve stößt an.
        $user  = $this->athlete(minutes: 25);
        $curve = $this->curve($user, $this->race($user));
        $bold  = $curve['steps']['bold'];

        $this->assertSame(175, $curve['time_min']);
        $this->assertNotNull($bold['first_cap']);
        foreach ($bold['weeks'] as $week) {
            $this->assertLessThanOrEqual($curve['time_km'] + 0.05, $week['km']);
        }
    }

    public function test_the_time_counts_the_evening_window_and_day_exceptions_like_the_skeleton(): void
    {
        $user    = $this->athlete(minutes: 25);
        $profile = $user->runnerProfile;
        $grid    = $profile->weekly_availability;
        $grid['monday']['second_min'] = 40;
        $profile->update(['weekly_availability' => $grid]);

        $event = $this->race($user);
        $plan  = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => []]);
        $plan->forceFill(['is_active' => true, 'availability_overrides' => ['2027-01-12' => ['available' => false]]])->save();

        $curve = $this->curve($user->fresh(), $event);
        $this->assertSame(215, $curve['time_min']);             // 7 × 25 + 40 am Montagabend
        $bold  = $curve['steps']['bold']['weeks'];
        // Die Woche ab 11.01. hat einen Tag weniger: 190 min statt 215.
        $this->assertEqualsWithDelta(190 * 60 / $curve['pace_sec'], $bold[1]['km'], 0.1);
        $this->assertEqualsWithDelta($curve['time_km'], $bold[2]['km'], 0.1);
    }

    public function test_the_past_weeks_come_from_the_runs(): void
    {
        $user  = $this->athlete();
        $curve = $this->curve($user, $this->race($user));

        $this->assertCount(4, $curve['past']);
        $this->assertSame(30.0, $curve['past'][0]['km']);
    }

    public function test_no_curve_for_an_open_goal_or_a_triathlon(): void
    {
        $user = $this->athlete();
        $this->assertNull(app(VolumeCurve::class)->forEvent($user, $this->race($user, ['goal_type' => 'open', 'open_focus' => 'speed'])));
        $this->assertNull(app(VolumeCurve::class)->forEvent($user, $this->race($user, ['sport' => 'triathlon', 'race_distance' => 'tri_olympic'])));
    }

    public function test_the_plan_page_carries_the_curve_only_with_preview(): void
    {
        // Die Prognose der Seite läuft als Job; unter Test wäre er sofort da.
        \Illuminate\Support\Facades\Queue::fake();

        foreach ([true, false] as $preview) {
            $user  = $this->athlete(preview: $preview);
            $event = $this->race($user);
            $plan  = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => []]);
            $plan->forceFill(['is_active' => true])->save();

            $this->actingAs($user)->get(route('events.plan.show', $event))
                ->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $preview
                    ? $page->where('volumeCurve.step', 'normal')->has('volumeCurve.steps.bold.weeks', 14)
                    : $page->where('volumeCurve', null));
        }

        Http::assertNothingSent();
    }

    // ── Startumfang aus „Dein Plan steht“ (enduco Schritt 6) ────────────────

    public function test_a_chosen_start_is_the_first_full_week_and_the_step_grows_from_there(): void
    {
        $user  = $this->athlete();
        $event = $this->race($user);

        $before = $this->curve($user, $event)['steps']['normal']['weeks'];
        $this->assertGreaterThan(20.0, $before[0]['budget']);

        $event->update(['start_week_km' => 20.0]);
        $weeks = $this->curve($user, $event->fresh())['steps']['normal']['weeks'];

        $this->assertSame(20.0, $weeks[0]['budget']);
        $this->assertSame(round(20 * 1.08, 1), $weeks[1]['budget']);
        $this->assertSame(20.0, app(PlanContextBuilder::class)->volumeFor($user, $event->fresh())['next_week_max']);

        // Das Gerüst rechnet mit derselben Zahl.
        $skeleton = app(PlanContextBuilder::class)
            ->build($user, $event->fresh(), [], CarbonImmutable::parse(self::TODAY)->addDays(13), persist: false)
            ->skeleton;
        $this->assertSame(20.0, round(array_values($skeleton['budgets'])[0], 1));

        Http::assertNothingSent();
    }

    public function test_without_a_chosen_start_or_without_preview_nothing_changes(): void
    {
        $user  = $this->athlete(preview: false);
        $event = $this->race($user);
        $plain = app(PlanContextBuilder::class)->volumeFor($user, $event)['next_week_max'];

        $event->update(['start_week_km' => 12.0]);
        $this->assertSame($plain, app(PlanContextBuilder::class)->volumeFor($user, $event->fresh())['next_week_max']);
    }

    public function test_the_chosen_start_ends_after_four_weeks(): void
    {
        $user  = $this->athlete();
        $event = $this->race($user, ['start_week_km' => 20.0]);

        $later = CarbonImmutable::parse(self::TODAY)->addWeeks(\App\Services\Plan\StartWeek::WEEKS);
        Carbon::setTestNow($later->toDateString().' 10:00');
        CarbonImmutable::setTestNow($later->toDateString().' 10:00');

        $volume = app(PlanContextBuilder::class)->volumeFor($user, $event->fresh(), $later);
        $this->assertArrayNotHasKey('start_week', $volume);
        $this->assertNull(\App\Services\Plan\StartWeek::mark($event->fresh(), $later->toDateString()));
        $this->assertSame('20.0', \App\Services\Plan\StartWeek::mark($event->fresh(), $later->subDay()->toDateString()));
    }
}
