<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\GarminConnection;
use App\Models\GarminScheduledWorkout;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Bike\BikeWorkouts;
use App\Services\Garmin\GarminBikeBuilder;
use App\Services\Garmin\GarminWorkoutBuilder;
use App\Services\Garmin\GarminWorkoutSync;
use App\Services\Triathlon\TriathlonWorkouts;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Triathlon, Paket T2: Rad, Koppel und FTP-Test auf der Garmin-Uhr.
 * Das Rad im Laufplan bleibt bei Zwift. Feste Gegenwart.
 */
class TriathlonWatchTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Event $tri;
    private TrainingPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-03-01 09:00:00'); // Montag
        config(['services.garmin.client_id' => 'c', 'services.garmin.client_secret' => 's']);
        Queue::fake();

        $this->user = User::factory()->onboarded()->create(['triathlon_enabled' => true]);
        RunnerProfile::create(['user_id' => $this->user->id, 'threshold_speed' => 4.35]);
        GarminConnection::create([
            'user_id' => $this->user->id, 'garmin_user_id' => 'g-1', 'access_token' => 'tok', 'refresh_token' => 'ref',
            'access_token_expires_at' => now()->addHours(20),
            'permissions' => [GarminConnection::WORKOUTS, GarminConnection::ACTIVITY], 'ai_consent_at' => now(),
        ]);
        $this->tri = Event::create(['user_id' => $this->user->id, 'name' => 'Sprint', 'event_date' => '2027-06-06',
            'race_distance' => 'tri_sprint', 'sport' => 'triathlon', 'priority' => 'A']);
        $this->plan = TrainingPlan::create(['user_id' => $this->user->id, 'event_id' => $this->tri->id, 'sessions' => [], 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function planned(array $workout, array $attrs = []): TrainingSession
    {
        return TrainingSession::create($attrs + [
            'user_id' => $this->user->id, 'training_plan_id' => $this->plan->id, 'event_id' => $this->tri->id,
            'planned_date' => '2027-03-02', 'type' => 'cross_training', 'sport_type' => 'VirtualRide',
            'title' => $workout['title'] ?? 'Rad', 'description' => $workout['description'] ?? null,
            'duration_min' => 60, 'intensity' => 'low', 'status' => 'planned', 'steps' => $workout['steps'],
            'workout_variant' => $workout['variant'] ?? null,
        ]);
    }

    private function flat(array $steps): array
    {
        $out = [];
        foreach ($steps as $s) {
            $s['type'] === 'WorkoutRepeatStep' ? array_push($out, ...$this->flat($s['steps'])) : $out[] = $s;
        }

        return $out;
    }

    public function test_a_triathlon_ride_with_ftp_is_a_cycling_workout_in_watts(): void
    {
        $s = $this->planned(app(TriathlonWorkouts::class)->bike(BikeWorkouts::EASY, 60, 250, outdoor: true), ['sport_type' => 'Ride']);

        $this->assertTrue(GarminWorkoutBuilder::supports($s));
        $w = app(GarminWorkoutBuilder::class)->forSession($s);

        $this->assertSame('CYCLING', $w['sport']);
        $this->assertCount(1, $w['segments']);
        $this->assertSame('CYCLING', $w['segments'][0]['sport']);

        $steps = $this->flat($w['segments'][0]['steps']);
        $this->assertNotEmpty($steps);
        foreach ($steps as $step) {
            $this->assertSame('POWER', $step['targetType']);
            $this->assertSame('TIME', $step['durationType']);
            $this->assertGreaterThan(80, $step['targetValueLow']);
            $this->assertLessThanOrEqual(250, $step['targetValueHigh']);
            $this->assertLessThan($step['targetValueHigh'], $step['targetValueLow']);
        }
    }

    public function test_without_ftp_the_ride_carries_the_heart_rate_range(): void
    {
        $s = $this->planned(app(TriathlonWorkouts::class)->bike(BikeWorkouts::EASY, 60, null, bikeLthr: 160));

        $steps = $this->flat(app(GarminWorkoutBuilder::class)->forSession($s)['segments'][0]['steps']);
        foreach ($steps as $step) {
            $this->assertSame('HEART_RATE', $step['targetType']);
            $this->assertGreaterThanOrEqual(60, $step['targetValueLow']);
            $this->assertLessThanOrEqual(160, $step['targetValueHigh']);
        }
    }

    public function test_without_ftp_and_heart_rate_the_steps_have_no_target(): void
    {
        $s = $this->planned(app(TriathlonWorkouts::class)->bike(BikeWorkouts::EASY, 60, null));

        foreach ($this->flat(app(GarminWorkoutBuilder::class)->forSession($s)['segments'][0]['steps']) as $step) {
            $this->assertSame('OPEN', $step['targetType']);
            $this->assertNull($step['targetValueLow']);
        }
    }

    public function test_the_brick_is_one_multisport_workout_with_bike_then_run(): void
    {
        $s = $this->planned(app(TriathlonWorkouts::class)->brick(75, 15, 250, 330, true), ['sport_type' => TrainingSession::SPORT_BRICK, 'title' => 'Koppel']);

        $this->assertTrue(GarminWorkoutBuilder::supports($s));
        $w = app(GarminWorkoutBuilder::class)->forSession($s);

        $this->assertSame('MULTI_SPORT', $w['sport']);
        $this->assertTrue($w['isSessionTransitionEnabled']);
        $this->assertSame(['CYCLING', 'RUNNING'], array_column($w['segments'], 'sport'));

        $bike = $this->flat($w['segments'][0]['steps']);
        $run  = $this->flat($w['segments'][1]['steps']);
        $this->assertSame('POWER', $bike[0]['targetType']);
        $this->assertSame('PACE', $run[0]['targetType']);

        // Die Schritte zählen über beide Segmente fort.
        $orders = array_column([...$bike, ...$run], 'stepOrder');
        $this->assertSame($orders, array_values(array_unique($orders)));
        $this->assertGreaterThan(max(array_column($bike, 'stepOrder')), min(array_column($run, 'stepOrder')));
    }

    public function test_the_ftp_test_goes_on_the_watch_also_without_a_goal(): void
    {
        $s = $this->planned(app(TriathlonWorkouts::class)->ftpTest() + ['variant' => TriathlonWorkouts::FTP_TEST],
            ['training_plan_id' => null, 'event_id' => null]);

        $this->assertSame(TriathlonWorkouts::FTP_TEST, $s->workout_variant);
        $this->assertTrue(GarminWorkoutBuilder::supports($s));
        $this->assertSame('CYCLING', app(GarminWorkoutBuilder::class)->forSession($s)['sport']);
    }

    public function test_the_race_day_stays_off_the_watch(): void
    {
        $s = TrainingSession::create(['user_id' => $this->user->id, 'training_plan_id' => $this->plan->id, 'event_id' => $this->tri->id,
            'planned_date' => '2027-03-02', 'type' => 'race_prep', 'sport_type' => 'Triathlon', 'title' => 'Sprint', 'status' => 'planned', 'intensity' => 'high']);

        $this->assertFalse(GarminWorkoutBuilder::supports($s));
    }

    public function test_the_bike_in_a_running_plan_stays_with_zwift(): void
    {
        $run  = Event::create(['user_id' => $this->user->id, 'name' => 'HM', 'event_date' => '2027-06-06', 'race_distance' => 'half_marathon', 'priority' => 'B']);
        $ride = $this->planned(app(TriathlonWorkouts::class)->bike(BikeWorkouts::EASY, 60, 250), ['event_id' => $run->id]);
        $free = $this->planned(app(TriathlonWorkouts::class)->bike(BikeWorkouts::EASY, 60, 250), ['event_id' => null, 'training_plan_id' => null]);

        $this->assertFalse(GarminBikeBuilder::supports($ride));
        $this->assertFalse(GarminWorkoutBuilder::supports($ride));
        $this->assertFalse(GarminWorkoutBuilder::supports($free));
        $this->assertTrue($ride->goesToIndoorApp());
    }

    public function test_an_outdoor_ride_no_longer_goes_to_the_indoor_apps(): void
    {
        $out = $this->planned(app(TriathlonWorkouts::class)->bike(BikeWorkouts::EASY, 60, 250, outdoor: true), ['sport_type' => 'Ride']);
        $in  = $this->planned(app(TriathlonWorkouts::class)->bike(BikeWorkouts::EASY, 60, 250));

        $this->assertFalse($out->goesToIndoorApp());
        $this->assertTrue($in->goesToIndoorApp());

        $this->actingAs($this->user)->get(route('training-sessions.show', $out))->assertOk()
            ->assertJsonPath('session.zwo_url', null)->assertJsonPath('session.garmin_bike', true);
    }

    public function test_the_sync_puts_ride_and_brick_into_the_garmin_calendar(): void
    {
        $next = 1000;
        Http::fake(function (Request $request) use (&$next) {
            if (str_contains($request->url(), '/workoutportal/workout/v2')) {
                return Http::response(['workoutId' => $next++]);
            }
            if (str_contains($request->url(), '/training-api/schedule')) {
                return Http::response(['scheduleId' => $next++, 'workoutId' => $request['workoutId'], 'date' => $request['date']]);
            }

            return Http::response(null, 404);
        });

        $ride  = $this->planned(app(TriathlonWorkouts::class)->bike(BikeWorkouts::EASY, 60, 250));
        $brick = $this->planned(app(TriathlonWorkouts::class)->brick(75, 15, 250, 330, true),
            ['sport_type' => TrainingSession::SPORT_BRICK, 'title' => 'Koppel', 'planned_date' => '2027-03-06']);

        app(GarminWorkoutSync::class)->sync($this->user->fresh());

        $this->assertEqualsCanonicalizing([$ride->id, $brick->id], GarminScheduledWorkout::pluck('training_session_id')->all());
        $sports = Http::recorded(fn (Request $r) => str_contains($r->url(), '/workoutportal/workout/v2'))
            ->map(fn ($pair) => $pair[0]['sport'])->values()->all();
        $this->assertEqualsCanonicalizing(['CYCLING', 'MULTI_SPORT'], $sports);
    }

    public function test_a_rejected_multisport_brick_becomes_two_workouts_and_stays(): void
    {
        $next = 1000;
        Http::fake(function (Request $request) use (&$next) {
            if ($request->method() === 'DELETE') {
                return Http::response(null, 204);
            }
            if (str_contains($request->url(), '/workoutportal/workout/v2')) {
                return $request['sport'] === 'MULTI_SPORT'
                    ? Http::response(['message' => 'sport not supported'], 400)
                    : Http::response(['workoutId' => $next++]);
            }
            if (str_contains($request->url(), '/training-api/schedule')) {
                return Http::response(['scheduleId' => $next++, 'workoutId' => $request['workoutId'], 'date' => $request['date']]);
            }

            return Http::response(null, 404);
        });

        $brick = $this->planned(app(TriathlonWorkouts::class)->brick(75, 15, 250, 330, true),
            ['sport_type' => TrainingSession::SPORT_BRICK, 'title' => 'Koppel', 'planned_date' => '2027-03-06']);

        $first = app(GarminWorkoutSync::class)->sync($this->user->fresh());
        $this->assertSame(1, $first['created']);
        $this->assertSame(2, GarminScheduledWorkout::where('training_session_id', $brick->id)->count());

        $created = fn () => Http::recorded(fn (Request $r) => $r->method() === 'POST' && str_contains($r->url(), '/workoutportal/workout/v2'))->values();
        $this->assertSame(['MULTI_SPORT', 'CYCLING', 'RUNNING'], $created()->map(fn ($p) => $p[0]['sport'])->all());
        $this->assertStringStartsWith('1 Rad', $created()[1][0]['workoutName']);
        $this->assertStringStartsWith('2 Lauf', $created()[2][0]['workoutName']);

        // Der nächste Lauf lässt beide stehen und versucht nichts neu.
        $second = app(GarminWorkoutSync::class)->sync($this->user->fresh());
        $this->assertSame(0, $second['created']);
        $this->assertSame(0, $second['removed']);
        $this->assertSame(2, $second['kept']);
        $this->assertCount(3, $created());
    }
}
