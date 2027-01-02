<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\User;
use App\Services\Plan\VolumeCurve;
use App\Services\PlanContextBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Jan, 02.01.2027: Taper und Rennwoche rechnen von der Spitze aus — 85 %,
 * 70 %, Rennwoche 50 % des Deckels der letzten Spitzenwoche. Bis dahin wuchs
 * der Deckel im Taper weiter, die Faktoren griffen auf einen Wert, der nie
 * gelaufen wurde, und es deckelte nur noch die Wochenzeit.
 */
class TaperFromPeakTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY    = '2027-03-29';   // Montag, eine Woche vor der Spitzenwoche
    private const RACE_DAY = '2027-05-02';   // Marathon, 21 Tage Taper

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

    private function athlete(bool $preview = false, int $minutes = 180): User
    {
        $user = User::factory()->onboarded()->create();
        $user->forceFill(['preview_enabled' => $preview])->save();
        $days = [];
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
            $days[$day] = ['available' => true, 'duration_min' => $minutes];
        }
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.8, 'weekly_availability' => $days]);

        $seq = 1;
        for ($w = 6; $w >= 1; $w--) {
            foreach ([10, 12, 14, 20] as $i => $km) {
                $date = CarbonImmutable::parse(self::TODAY)->subWeeks($w)->addDays($i * 2)->toDateString();
                Activity::create([
                    'user_id' => $user->id, 'strava_id' => $seq++, 'name' => 'Lauf', 'type' => 'Run',
                    'distance' => $km * 1000, 'moving_time' => $km * 320, 'elapsed_time' => $km * 320,
                    'start_date' => "{$date} 07:00:00",
                ]);
            }
        }

        return $user->fresh();
    }

    private function marathon(User $user, array $extra = []): Event
    {
        return Event::create(array_merge([
            'user_id' => $user->id, 'name' => 'Marathon Hamburg', 'event_date' => self::RACE_DAY,
            'race_distance' => 'marathon', 'priority' => 'A',
            'target_time_hours' => 3, 'target_time_minutes' => 30,
            'plan_start_date' => '2027-01-04',
        ], $extra));
    }

    public function test_taper_and_race_week_take_their_share_of_the_peak(): void
    {
        $user = $this->athlete();
        $b    = app(PlanContextBuilder::class)
            ->build($user, $this->marathon($user), [], CarbonImmutable::parse(self::RACE_DAY), persist: false)
            ->skeleton['budgets'];

        $peak = $b['2027-W14'];                                  // Spitzenwoche ab 05.04.
        $this->assertEqualsWithDelta($b['2027-W13'] * 1.08, $peak, 0.01);
        $this->assertEqualsWithDelta($peak * 0.85, $b['2027-W15'], 0.01);
        $this->assertEqualsWithDelta($peak * 0.70, $b['2027-W16'], 0.01);
        $this->assertEqualsWithDelta($peak * 0.50, $b['2027-W17'], 0.01);
        Http::assertNothingSent();
    }

    public function test_the_curve_shows_the_same_taper_and_the_peak_before_it(): void
    {
        $user  = $this->athlete(preview: true);
        $curve = app(VolumeCurve::class)->forEvent($user, $this->marathon($user));
        $weeks = $curve['steps']['normal']['weeks'];

        $this->assertSame(['peak', 'peak', 'taper', 'taper', 'race_week'], array_column($weeks, 'phase'));
        $raw = $weeks[1]['budget'];
        $this->assertEqualsWithDelta($raw * 0.85, $weeks[2]['budget'], 0.15);
        $this->assertEqualsWithDelta($raw * 0.70, $weeks[3]['budget'], 0.15);
        $this->assertEqualsWithDelta($raw * 0.50, $weeks[4]['budget'], 0.15);
        $this->assertSame(1, $curve['steps']['normal']['peak']['index']);
        foreach (array_slice($weeks, 2) as $week) {
            $this->assertLessThan($raw, $week['budget']);
        }
    }

    public function test_with_little_time_the_taper_starts_from_the_peak_the_time_allows(): void
    {
        // 7 × 30 min: die Zeit gibt weniger her als der Deckel der Spitze.
        $user    = $this->athlete(minutes: 30);
        $event   = $this->marathon($user);
        $builder = app(PlanContextBuilder::class);
        $b       = $builder->build($user, $event, [], CarbonImmutable::parse(self::RACE_DAY), persist: false)->skeleton['budgets'];

        $pace = $builder->planningPaceFor($user, $event->fresh(), $builder->volumeFor($user, $event->fresh()));
        $time = 210 * 60 / $pace;
        $this->assertGreaterThan($time, $b['2027-W14']);          // roher Deckel über der Zeit
        $this->assertEqualsWithDelta($time * 0.85, $b['2027-W15'], 0.01);
        $this->assertEqualsWithDelta($time * 0.70, $b['2027-W16'], 0.01);
        $this->assertEqualsWithDelta($time * 0.50, $b['2027-W17'], 0.01);
    }

    public function test_the_card_shows_the_taper_below_the_peak_when_time_is_short(): void
    {
        $user  = $this->athlete(preview: true, minutes: 30);
        $curve = app(VolumeCurve::class)->forEvent($user, $this->marathon($user));
        $step  = $curve['steps']['normal'];
        $weeks = $step['weeks'];

        $this->assertTrue($weeks[1]['capped']);
        $this->assertEqualsWithDelta($curve['time_km'], $step['peak']['km'], 0.05);
        $this->assertEqualsWithDelta($curve['time_km'] * 0.85, $weeks[2]['km'], 0.1);
        $this->assertEqualsWithDelta($curve['time_km'] * 0.70, $step['before_race']['km'], 0.1);
        $this->assertEqualsWithDelta($curve['time_km'] * 0.50, $weeks[4]['km'], 0.1);
        $this->assertLessThan($step['peak']['km'], $step['before_race']['km']);
    }

    public function test_a_window_inside_the_taper_starts_from_the_peak_that_was_run(): void
    {
        Carbon::setTestNow('2027-04-19 10:00');
        CarbonImmutable::setTestNow('2027-04-19 10:00');
        $volume = ['next_week_max' => 40.0, 'weeks' => [['km' => 62.0], ['km' => 70.0], ['km' => 55.0]]];

        $b = VolumeCurve::ceilings($volume, 8, [
            'a' => ['phase' => 'taper', 'volume_factor' => 0.7],
            'b' => ['phase' => 'race_week', 'volume_factor' => 0.5],
        ]);

        $this->assertEqualsWithDelta(49.0, $b['a'], 0.001);
        $this->assertEqualsWithDelta(35.0, $b['b'], 0.001);
    }
}
