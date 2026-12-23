<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\ActivityImportService;
use App\Services\Admin\AdminPushService;
use App\Services\PlanContextBuilder;
use App\Services\Triathlon\BrickSummary;
use App\Services\Triathlon\TriathlonWeek;
use App\Services\Triathlon\TriathlonWorkouts;
use App\Services\TrainingPlanValidator;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Triathlon T1 (geschlossene Beta, Jan 20.12.2026): Freischaltung, Ziel,
 * Wochengerüst mit Schwimmen/Rad/Koppel/FTP-Test, Koppel-Abgleich,
 * „Koppel erkannt“, Woche in Stunden, FTP-Erinnerung. Feste Gegenwart.
 */
class TriathlonT1Test extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-01 09:00:00'); // Montag
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function athlete(bool $beta = true): User
    {
        $user = User::factory()->create(['onboarding_completed_at' => now(), 'triathlon_enabled' => $beta]);
        RunnerProfile::create([
            'user_id' => $user->id, 'threshold_speed' => 4.35,
            'tri_pool_days' => ['tuesday', 'thursday'], 'tri_bike_outdoor_days' => ['saturday'],
            'weekly_availability' => [
                'monday' => ['available' => true, 'duration_min' => 60], 'tuesday' => ['available' => true, 'duration_min' => 60],
                'wednesday' => ['available' => false, 'duration_min' => 0], 'thursday' => ['available' => true, 'duration_min' => 60],
                'friday' => ['available' => true, 'duration_min' => 60], 'saturday' => ['available' => true, 'duration_min' => 120],
                'sunday' => ['available' => true, 'duration_min' => 90],
            ],
        ]);

        return $user;
    }

    private function sprint(User $user, string $date = '2027-06-06'): Event
    {
        return Event::create(['user_id' => $user->id, 'name' => 'Sprint', 'event_date' => $date, 'race_distance' => 'tri_sprint',
            'sport' => 'triathlon', 'priority' => 'A', 'target_time_hours' => 1, 'target_time_minutes' => 20]);
    }

    private function plannedSessions(User $user, Event $event): array
    {
        $ctx = app(PlanContextBuilder::class)->build($user, $event);

        return app(TrainingPlanValidator::class)->validate([], $ctx->skeleton, $event->event_date->toDateString())['sessions'];
    }

    // ── Freischaltung ────────────────────────────────────────────────

    public function test_the_admin_switch_opens_the_beta(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $user  = $this->athlete(beta: false);

        $this->actingAs($admin)->patch(route('admin.users.toggle-triathlon', $user))->assertRedirect();
        $this->assertTrue($user->fresh()->hasTriathlon());
    }

    public function test_a_beta_athlete_creates_a_volkstriathlon_with_his_legs(): void
    {
        $user = $this->athlete();

        $this->actingAs($user)->post(route('events.store'), [
            'sport' => 'triathlon', 'name' => 'Volks am See', 'event_date' => '2027-06-06',
            'race_distance' => 'tri_volks', 'swim_m' => 400, 'bike_km' => 18, 'run_km' => 4.5, 'priority' => 'A',
        ])->assertRedirect(route('events.index'));

        $event = $user->events()->sole();
        $this->assertTrue($event->isTriathlon());
        $this->assertSame(['swim_m' => 400, 'bike_km' => 18.0, 'run_km' => 4.5], $event->triathlonLegs());
    }

    public function test_the_onboarding_takes_a_triathlon_goal_and_the_pool_days(): void
    {
        $user = User::factory()->create(['triathlon_enabled' => true]);

        $this->actingAs($user)->post(route('onboarding.goal'), [
            'sport' => 'triathlon', 'race_distance' => 'tri_olympic', 'race_date' => '2027-07-04',
        ])->assertSessionHasNoErrors();
        $this->assertTrue($user->events()->sole()->isTriathlon());

        $this->actingAs($user)->postJson(route('triathlon.settings'), [
            'pool_days' => ['tuesday', 'friday'], 'bike_outdoor_days' => ['sunday'], 'doubles' => false,
        ])->assertOk();
        $profile = $user->runnerProfile()->first();
        $this->assertSame(['tuesday', 'friday'], $profile->tri_pool_days);
        $this->assertFalse($profile->tri_doubles);
    }

    public function test_the_triathlon_settings_need_the_beta(): void
    {
        $this->actingAs($this->athlete(beta: false))->postJson(route('triathlon.settings'), ['doubles' => true])->assertForbidden();
    }

    public function test_middle_distance_is_not_offered_yet(): void
    {
        $this->actingAs($this->athlete())->post(route('events.store'), [
            'sport' => 'triathlon', 'name' => 'Mittel', 'event_date' => '2027-06-06', 'race_distance' => 'tri_middle',
        ])->assertSessionHasErrors('race_distance');
    }

    public function test_the_motors_page_needs_the_beta(): void
    {
        $this->actingAs($this->athlete(beta: false))->get(route('more.triathlon'))->assertForbidden();
        $this->actingAs($this->athlete(beta: false))->post(route('more.triathlon.ftp-test'))->assertForbidden();
        $this->actingAs($this->athlete())->get(route('more.triathlon'))->assertOk();
    }

    public function test_the_ftp_test_is_planned_once_for_tomorrow(): void
    {
        $user = $this->athlete();
        $this->actingAs($user)->post(route('more.triathlon.ftp-test'))->assertRedirect();
        $this->actingAs($user)->post(route('more.triathlon.ftp-test'))->assertRedirect();

        $test = TrainingSession::where('workout_variant', TriathlonWorkouts::FTP_TEST)->sole();
        $this->assertSame('2027-03-02', $test->planned_date->toDateString());
        $this->assertSame('VirtualRide', $test->sport_type);
        $this->assertNotNull($test->pinned_at);
    }

    // ── Wochengerüst ─────────────────────────────────────────────────

    public function test_the_plan_swims_rides_runs_and_tests_the_ftp_in_week_one(): void
    {
        $user     = $this->athlete();
        $sessions = collect($this->plannedSessions($user, $this->sprint($user)));

        $this->assertTrue($sessions->contains(fn ($s) => ($s['sport_type'] ?? null) === 'Swim'));
        $this->assertTrue($sessions->contains(fn ($s) => in_array($s['sport_type'] ?? null, ['Ride', 'VirtualRide'], true)));
        $this->assertTrue($sessions->contains(fn ($s) => ($s['sport_type'] ?? null) === null && str_contains($s['type'], 'run')));
        $ftp = $sessions->first(fn ($s) => ($s['workout'] ?? null) === TriathlonWorkouts::FTP_TEST);
        $this->assertNotNull($ftp, 'Ohne FTP steht der Test in Woche 1.');
        $this->assertLessThanOrEqual('2027-03-07', $ftp['date']);

        // Schwimmen nur an Beckentagen.
        $sessions->where('sport_type', 'Swim')->each(fn ($s) => $this->assertContains(
            strtolower(Carbon::parse($s['date'])->englishDayOfWeek), ['tuesday', 'thursday']));
    }

    public function test_a_running_plan_gets_no_swim_bike_or_brick(): void
    {
        $user  = $this->athlete();
        $event = Event::create(['user_id' => $user->id, 'name' => 'HM', 'event_date' => '2027-06-06', 'race_distance' => 'half_marathon',
            'priority' => 'A', 'target_time_hours' => 1, 'target_time_minutes' => 45]);

        $sports = collect($this->plannedSessions($user, $event))->pluck('sport_type')->filter()->unique();
        $this->assertEmpty($sports->intersect(['Swim', 'Brick', 'Triathlon'])->all());
        $this->assertNull(collect($this->plannedSessions($user, $event))->firstWhere('workout', TriathlonWorkouts::FTP_TEST));
    }

    // ── Rad ohne FTP: Puls als Rückfall (Jan, 23.12.2026) ────────────

    public function test_without_ftp_the_rides_carry_heart_rate_ranges(): void
    {
        $user = $this->athlete();
        $user->runnerProfile->update(['threshold_heart_rate' => 170, 'max_heart_rate' => 188]);

        $rides = collect($this->plannedSessions($user, $this->sprint($user)))
            ->filter(fn ($s) => in_array($s['sport_type'] ?? null, ['Ride', 'VirtualRide', 'Brick'], true)
                && ($s['workout'] ?? null) !== TriathlonWorkouts::FTP_TEST);
        $this->assertNotEmpty($rides);

        $rides->each(function ($ride) {
            foreach (collect($ride['steps'])->filter(fn ($s) => isset($s['power_low'])) as $step) {
                $this->assertNull($step['watts']);
                $this->assertGreaterThan(90, $step['hr_low']);
                $this->assertLessThanOrEqual(175, $step['hr_high']);
                $this->assertLessThanOrEqual($step['hr_high'], $step['hr_low']);
            }
            $this->assertStringContainsString('nach Puls', $ride['description']);
        });

        // Locker (60–75 % FTP) heißt unter der Rad-Schwelle von 163: 117–135.
        $easy = app(TriathlonWorkouts::class)->bike('easy', 60, null, false, 163)['steps'][1];
        $this->assertSame([117, 135], [$easy['hr_low'], $easy['hr_high']]);
    }

    public function test_without_ftp_and_without_heart_rate_it_stays_feel(): void
    {
        $user  = $this->athlete();
        $rides = collect($this->plannedSessions($user, $this->sprint($user)))
            ->filter(fn ($s) => in_array($s['sport_type'] ?? null, ['Ride', 'VirtualRide', 'Brick'], true));
        $this->assertNotEmpty($rides);

        $rides->each(function ($ride) {
            foreach ($ride['steps'] as $step) {
                $this->assertArrayNotHasKey('hr_low', $step);
            }
            $this->assertStringNotContainsString('nach Puls', $ride['description']);
        });
    }

    public function test_with_an_ftp_the_rides_carry_watts_and_no_heart_rate(): void
    {
        $user = $this->athlete();
        $user->runnerProfile->update(['threshold_heart_rate' => 170, 'ftp' => 240]);

        $rides = collect($this->plannedSessions($user, $this->sprint($user)))
            ->filter(fn ($s) => in_array($s['sport_type'] ?? null, ['Ride', 'VirtualRide', 'Brick'], true));
        $this->assertNotEmpty($rides);

        $rides->each(function ($ride) {
                foreach (collect($ride['steps'])->filter(fn ($s) => isset($s['power_low'])) as $step) {
                    $this->assertNotNull($step['watts']);
                    $this->assertArrayNotHasKey('hr_low', $step);
                }
            });
    }

    public function test_a_new_ftp_turns_heart_rate_into_watts_also_in_the_brick(): void
    {
        $user    = $this->athlete();
        $workout = app(TriathlonWorkouts::class)->brick(75, 15, null, 330, false, 163);
        $brick   = TrainingSession::create(['user_id' => $user->id, 'planned_date' => '2027-03-06', 'type' => 'cross_training',
            'sport_type' => TrainingSession::SPORT_BRICK, 'title' => 'Koppel', 'status' => 'planned', 'intensity' => 'medium',
            'duration_min' => 90, 'steps' => $workout['steps'], 'description' => $workout['description']]);
        $this->assertNotNull($brick->steps[1]['hr_low']);
        $this->assertStringContainsString('nach Puls', $brick->description);

        \App\Services\Bike\BikeWorkoutResolver::refreshWatts($user, 240);

        $brick->refresh();
        $bike = collect($brick->steps)->where('part', 'bike');
        $bike->each(function ($step) {
            $this->assertNotNull($step['watts']);
            $this->assertArrayNotHasKey('hr_low', $step);
        });
        $this->assertSame('run', collect($brick->steps)->last()['part']);
        $this->assertStringNotContainsString('nach Puls', $brick->description);
    }

    // ── Koppel ───────────────────────────────────────────────────────

    private function brick(User $user, string $date = '2027-03-06'): TrainingSession
    {
        $steps = app(TriathlonWorkouts::class)->brick(75, 15, 250, 330, true)['steps'];

        return TrainingSession::create(['user_id' => $user->id, 'planned_date' => $date, 'type' => 'cross_training',
            'sport_type' => TrainingSession::SPORT_BRICK, 'title' => 'Koppel', 'status' => 'planned', 'intensity' => 'medium',
            'duration_min' => 90, 'steps' => $steps]);
    }

    private function activity(User $user, string $type, string $start, int $sec, int $meters, int $id): Activity
    {
        return app(ActivityImportService::class)->store($user->id, 'strava', $id, [
            'name' => $type, 'type' => $type, 'sport_type' => $type, 'start_date' => Carbon::parse($start, 'Europe/Berlin'),
            'elapsed_time' => $sec, 'moving_time' => $sec, 'distance' => $meters, 'average_speed' => $meters / $sec,
        ]);
    }

    public function test_ride_then_run_completes_the_brick(): void
    {
        $user  = $this->athlete();
        $brick = $this->brick($user);
        $svc   = app(ActivityImportService::class);

        $ride = $this->activity($user, 'Ride', '2027-03-06 09:00:00', 4500, 38400, 901);
        $svc->matchActivityToSession($user->id, $ride, false);
        $run  = $this->activity($user, 'Run', '2027-03-06 10:17:10', 968, 3100, 902);
        $svc->matchActivityToSession($user->id, $run, false);

        $brick->refresh();
        $this->assertSame('completed', $brick->status);
        $this->assertSame($ride->id, $brick->activity_id);
        $this->assertSame($run->id, $brick->brick_run_activity_id);
        $this->assertSame(TrainingSession::SPORT_BRICK, $brick->sport_type);

        $summary = BrickSummary::forActivity($run);
        $this->assertSame('2:10', $summary['transition']);
        $this->assertSame(38.4, $summary['ride']['km']);
        $this->assertSame('wie geplant', $summary['rows'][0]['status']);

        $this->actingAs($user)->get(route('activities.show', $ride))
            ->assertInertia(fn ($p) => $p->where('brick.transition', '2:10')->where('linkable', []));
    }

    public function test_a_run_that_arrives_first_moves_into_the_brick(): void
    {
        $user  = $this->athlete();
        $brick = $this->brick($user);
        $svc   = app(ActivityImportService::class);

        $run = $this->activity($user, 'Run', '2027-03-06 10:17:10', 968, 3100, 912);
        $svc->matchActivityToSession($user->id, $run, false);
        $ride = $this->activity($user, 'Ride', '2027-03-06 09:00:00', 4500, 38400, 911);
        $svc->matchActivityToSession($user->id, $ride, false);

        $this->assertSame($run->id, $brick->fresh()->brick_run_activity_id);
        $this->assertSame(1, TrainingSession::where('user_id', $user->id)->count(), 'Die Zusatzeinheit des Laufs fällt weg.');
    }

    public function test_a_run_long_after_the_ride_is_no_brick(): void
    {
        $user  = $this->athlete();
        $brick = $this->brick($user);
        $svc   = app(ActivityImportService::class);

        $svc->matchActivityToSession($user->id, $this->activity($user, 'Ride', '2027-03-06 09:00:00', 4500, 38400, 921), false);
        $svc->matchActivityToSession($user->id, $this->activity($user, 'Run', '2027-03-06 12:00:00', 968, 3100, 922), false);

        $this->assertNull($brick->fresh()->brick_run_activity_id);
    }

    // ── Woche in Stunden ─────────────────────────────────────────────

    public function test_the_plan_page_shows_the_week_in_hours(): void
    {
        $user  = $this->athlete();
        $event = $this->sprint($user);
        $plan  = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'name' => 'Sprint', 'is_active' => true,
            'sessions' => [], 'start_date' => '2027-03-01', 'end_date' => '2027-06-06']);
        $this->brick($user)->update(['training_plan_id' => $plan->id]);

        $week = TriathlonWeek::for($user, $event);
        $this->assertSame(90, $week['total_min']);
        $this->assertSame('brick', collect($week['days'])->firstWhere('date', '2027-03-06')['items'][0]['sport']);

        $this->actingAs($user)->get(route('events.plan.show', $event))->assertInertia(fn ($p) => $p->where('triWeek.total_min', 90));
    }

    public function test_a_running_event_has_no_triathlon_week(): void
    {
        $user  = $this->athlete();
        $event = Event::create(['user_id' => $user->id, 'name' => '10', 'event_date' => '2027-06-06', 'race_distance' => '10km',
            'priority' => 'A', 'target_time_hours' => 0, 'target_time_minutes' => 45]);
        $this->assertNull(TriathlonWeek::for($user, $event));
    }

    // ── FTP-Erinnerung ───────────────────────────────────────────────

    public function test_a_missed_ftp_test_brings_one_reminder(): void
    {
        $user = $this->athlete();
        TrainingSession::create(['user_id' => $user->id, 'planned_date' => '2027-02-27', 'type' => 'cross_training',
            'sport_type' => 'VirtualRide', 'title' => 'FTP-Test', 'status' => 'missed', 'intensity' => 'high', 'workout_variant' => TriathlonWorkouts::FTP_TEST]);

        $this->mock(AdminPushService::class)->shouldReceive('notify')->once()->andReturn('push');

        $this->artisan('triathlon:ftp-reminders')->assertSuccessful();
        $this->artisan('triathlon:ftp-reminders')->assertSuccessful();
        $this->assertSame('2027-03-01', $user->runnerProfile->fresh()->tri_ftp_reminded_on->toDateString());
    }

    public function test_no_reminder_with_an_ftp_or_a_new_test(): void
    {
        $user = $this->athlete();
        $user->runnerProfile->update(['ftp' => 240]);
        TrainingSession::create(['user_id' => $user->id, 'planned_date' => '2027-02-27', 'type' => 'cross_training',
            'sport_type' => 'VirtualRide', 'title' => 'FTP-Test', 'status' => 'skipped', 'intensity' => 'high', 'workout_variant' => TriathlonWorkouts::FTP_TEST]);

        $this->mock(AdminPushService::class)->shouldReceive('notify')->never();
        $this->artisan('triathlon:ftp-reminders')->assertSuccessful();
    }
}
