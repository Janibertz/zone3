<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\GarminConnection;
use App\Models\GarminDailyMetric;
use App\Models\User;
use App\Services\Health\HealthSources;
use App\Services\VdotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Health Connect aus der Android-App (08.12.2026): derselbe Weg wie Apple
 * Health, eigene Quelle, eigene Einwilligung, hinter allen Uhren.
 */
class HealthConnectImportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Carbon::setTestNow('2026-12-08 18:00:00');

        $this->user = User::factory()->onboarded()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function consent(): void
    {
        $this->user->forceFill(['health_connect_consent_at' => now()])->save();
    }

    private function day(array $values = []): array
    {
        return $values + [
            'date'        => '2026-12-08',
            'sleep_min'   => 420,
            'hrv_ms'      => 61,
            'resting_hr'  => 50,
            'vo2max'      => 51.2,
            'spo2'        => 97.0,
            'respiration' => 13.8,
        ];
    }

    /** 30 min Lauf, 6 km, ohne Runden (Health Connect kennt keine), Strecke je Minute. */
    private function hcRun(string $start = '2026-12-08T16:00:00Z'): array
    {
        $stream = [];
        for ($i = 0; $i <= 30; $i++) {
            $stream[] = [$i * 60, $i * 200];
        }

        return [
            'start'       => $start,
            'end'         => Carbon::parse($start)->addMinutes(30)->toIso8601String(),
            'type'        => 'running',
            'duration_s'  => 1800,
            'distance_m'  => 6000,
            'avg_hr'      => 150,
            'max_hr'      => 172,
            'source_name' => 'Samsung Health',
            'stream'      => $stream,
        ];
    }

    public function test_nothing_is_stored_without_consent(): void
    {
        $this->actingAs($this->user)
            ->postJson('/health/connect/metrics', ['days' => [$this->day()]])
            ->assertOk()
            ->assertJson(['accepted' => false]);

        $this->assertSame(0, GarminDailyMetric::count());
    }

    public function test_consent_needs_the_checkbox_and_is_its_own(): void
    {
        $this->actingAs($this->user)
            ->patch('/health/connect/consent', ['enabled' => true])
            ->assertSessionHasErrors('ai_consent');

        $this->actingAs($this->user)
            ->patch('/health/connect/consent', ['enabled' => true, 'ai_consent' => true])
            ->assertSessionHasNoErrors();

        $fresh = $this->user->fresh();
        $this->assertNotNull($fresh->health_connect_consent_at);
        $this->assertNull($fresh->apple_health_consent_at);
    }

    public function test_metrics_land_as_health_connect(): void
    {
        $this->consent();

        $this->actingAs($this->user)
            ->postJson('/health/connect/metrics', ['days' => [$this->day()]])
            ->assertOk()
            ->assertJson(['accepted' => true]);

        $row = GarminDailyMetric::where('user_id', $this->user->id)->sole();
        $this->assertSame('health_connect', $row->source);
        $this->assertSame(7.0, $row->sleep_hours);
        $this->assertSame(61.0, $row->hrv);
        $this->assertSame(50, $row->resting_hr);
        $this->assertNotNull($this->user->fresh()->health_connect_synced_at);
        $this->assertSame(HealthSources::HEALTH_CONNECT, HealthSources::leading($this->user->fresh()));
    }

    public function test_a_watch_wins_and_apple_ranks_before_health_connect(): void
    {
        $this->consent();
        $this->user->forceFill(['apple_health_consent_at' => now()])->save();

        $this->assertSame(HealthSources::APPLE, HealthSources::leading($this->user->fresh()));
        $this->actingAs($this->user->fresh())
            ->postJson('/health/connect/metrics', ['days' => [$this->day()]])
            ->assertJson(['accepted' => false]);

        $this->user->forceFill(['apple_health_consent_at' => null])->save();
        GarminConnection::create([
            'user_id'                 => $this->user->id,
            'garmin_user_id'          => 'g-1',
            'access_token'            => 'a',
            'refresh_token'           => 'r',
            'access_token_expires_at' => now()->addHours(20),
            'permissions'             => [GarminConnection::HEALTH],
            'ai_consent_at'           => now(),
        ]);

        $this->actingAs($this->user->fresh())
            ->postJson('/health/connect/metrics', ['days' => [$this->day()]])
            ->assertJson(['accepted' => false]);

        $this->assertSame(0, GarminDailyMetric::where('source', 'health_connect')->count());
    }

    public function test_revoking_deletes_only_its_own_metrics(): void
    {
        $this->consent();
        GarminDailyMetric::create(['user_id' => $this->user->id, 'date' => '2026-12-07', 'source' => 'health_connect', 'hrv' => 55]);
        GarminDailyMetric::create(['user_id' => $this->user->id, 'date' => '2026-11-01', 'source' => 'apple', 'hrv' => 40]);
        $this->actingAs($this->user)->postJson('/health/connect/workouts', ['workouts' => [$this->hcRun()]])->assertJson(['accepted' => true]);

        $this->actingAs($this->user)
            ->patch('/health/connect/consent', ['enabled' => false])
            ->assertSessionHasNoErrors();

        $this->assertNull($this->user->fresh()->health_connect_consent_at);
        $this->assertSame(['apple'], GarminDailyMetric::pluck('source')->all());
        $this->assertSame(1, Activity::where('source', 'health_connect')->count());
    }

    public function test_a_run_becomes_an_activity_without_laps(): void
    {
        $this->consent();

        $this->assertSame(Activity::SOURCE_HEALTH_CONNECT, $this->user->fresh()->activitySource());

        $this->actingAs($this->user)
            ->postJson('/health/connect/workouts', ['workouts' => [$this->hcRun()]])
            ->assertOk()
            ->assertJson(['accepted' => true, 'outcomes' => ['imported' => 1]]);

        $activity = Activity::where('user_id', $this->user->id)->sole();
        $this->assertSame('health_connect', $activity->source);
        $this->assertSame('Run', $activity->type);
        $this->assertSame(Carbon::parse('2026-12-08T16:00:00Z')->timestamp, (int) $activity->health_connect_start);
        $this->assertNull($activity->apple_start);
        $this->assertEquals(6000, $activity->distance);
        $this->assertSame('Samsung Health', $activity->device_name);
        $this->assertEmpty($activity->laps ?? []);

        $fiveK = $activity->bestEfforts()->where('distance_m', 5000)->first();
        $this->assertNotNull($fiveK);
        $this->assertSame(1500, (int) $fiveK->elapsed_time);

        $this->actingAs($this->user)
            ->postJson('/health/connect/workouts', ['workouts' => [$this->hcRun()]])
            ->assertJson(['outcomes' => ['imported' => 0, 'known' => 1]]);
        $this->assertSame(1, Activity::count());
    }

    public function test_apple_workouts_are_refused_while_health_connect_is_the_source(): void
    {
        $this->consent();

        $this->actingAs($this->user)
            ->postJson('/health/apple/workouts', ['workouts' => [$this->hcRun()]])
            ->assertJson(['accepted' => false]);

        $this->assertSame(0, Activity::count());
    }

    public function test_the_app_learns_what_to_send(): void
    {
        $this->actingAs($this->user)->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('auth.healthConnect', null));

        $this->consent();

        $this->actingAs($this->user->fresh())->get('/dashboard')
            ->assertInertia(fn ($page) => $page
                ->where('auth.appleHealth', null)
                ->where('auth.healthConnect.metrics', true)
                ->where('auth.healthConnect.workouts', true)
                ->where('auth.healthConnect.metrics_synced', false));
    }

    public function test_the_profile_and_devices_know_it(): void
    {
        $this->consent();

        $this->actingAs($this->user->fresh())->get('/profile')
            ->assertInertia(fn ($page) => $page
                ->whereNot('healthConnect.consent_at', null)
                ->where('activitySource.usable', ['health_connect']));
    }

    public function test_vo2max_names_its_source(): void
    {
        $this->consent();
        GarminDailyMetric::create(['user_id' => $this->user->id, 'date' => '2026-12-07', 'source' => 'health_connect', 'vo2max' => 51.2]);

        $info = app(VdotService::class)->forProfile($this->user->runnerProfile ?? $this->user->runnerProfile()->create([]));

        $this->assertStringContainsString('Health Connect', $info['label']);
    }
}
