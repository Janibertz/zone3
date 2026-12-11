<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\GarminConnection;
use App\Models\GarminDailyMetric;
use App\Models\StravaAccount;
use App\Models\User;
use App\Services\GarminHealthSummary;
use App\Services\VdotService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Apple Health aus der iOS-App, Stufe 2 (08.11.2026): Erholungswerte und
 * Trainings an den Server, nur mit Einwilligung.
 */
class AppleHealthImportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Carbon::setTestNow('2026-11-08 18:00:00');

        $this->user = User::factory()->onboarded()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function consent(): void
    {
        $this->user->forceFill(['apple_health_consent_at' => now()])->save();
    }

    private function day(array $values = []): array
    {
        return $values + [
            'date'        => '2026-11-08',
            'sleep_min'   => 450,
            'hrv_ms'      => 52,
            'resting_hr'  => 48,
            'vo2max'      => 53.4,
            'spo2'        => 96.5,
            'respiration' => 14.2,
        ];
    }

    /** 30 min Lauf, 6 km, eine Rundenmarke nach 3 km, Strecke je Minute. */
    private function watchRun(string $start = '2026-11-08T16:00:00Z'): array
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
            'avg_hr'      => 148.4,
            'max_hr'      => 171,
            'source_name' => 'Apple Watch von Jan',
            'laps'        => [
                ['duration_s' => 900, 'distance_m' => 3000, 'avg_hr' => 142, 'max_hr' => 155],
                ['duration_s' => 900, 'distance_m' => 3000, 'avg_hr' => 155, 'max_hr' => 171],
            ],
            'stream'      => $stream,
        ];
    }

    public function test_nothing_is_stored_without_consent(): void
    {
        $this->actingAs($this->user)
            ->postJson('/health/apple/metrics', ['days' => [$this->day()]])
            ->assertOk()
            ->assertJson(['accepted' => false]);

        $this->assertSame(0, GarminDailyMetric::count());
    }

    public function test_consent_needs_the_checkbox(): void
    {
        $this->actingAs($this->user)
            ->patch('/health/apple/consent', ['enabled' => true])
            ->assertSessionHasErrors('ai_consent');

        $this->assertNull($this->user->fresh()->apple_health_consent_at);

        $this->actingAs($this->user)
            ->patch('/health/apple/consent', ['enabled' => true, 'ai_consent' => true])
            ->assertSessionHasNoErrors();

        $this->assertNotNull($this->user->fresh()->apple_health_consent_at);
    }

    /** Freigeben geht schon im Verbinden-Schritt des Onboardings (09.11.2026). */
    public function test_consent_works_during_onboarding(): void
    {
        $fresh = User::factory()->create(['onboarding_completed_at' => null]);

        $this->actingAs($fresh)
            ->from('/onboarding')
            ->patch('/health/apple/consent', ['enabled' => true, 'ai_consent' => true])
            ->assertRedirect('/onboarding');

        $this->assertNotNull($fresh->fresh()->apple_health_consent_at);

        $this->actingAs($fresh)
            ->postJson('/health/apple/metrics', ['days' => [$this->day()]])
            ->assertOk()
            ->assertJson(['accepted' => true]);

        $this->actingAs($fresh)->get('/onboarding')
            ->assertInertia(fn ($page) => $page
                ->where('connections.appleHealth.watch_metrics', false)
                ->whereNot('connections.appleHealth.consent_at', null)
                ->where('connections.source.current', 'apple'));
    }

    public function test_metrics_land_in_the_daily_metrics_as_apple(): void
    {
        $this->consent();

        $this->actingAs($this->user)
            ->postJson('/health/apple/metrics', ['days' => [$this->day(), $this->day(['date' => '2026-11-07', 'spo2' => null])]])
            ->assertOk()
            ->assertJson(['accepted' => true]);

        $row = GarminDailyMetric::where('user_id', $this->user->id)->whereDate('date', '2026-11-08')->first();
        $this->assertSame('apple', $row->source);
        $this->assertSame(7.5, $row->sleep_hours);
        $this->assertSame(52.0, $row->hrv);
        $this->assertSame(48, $row->resting_hr);
        $this->assertSame(96.5, $row->spo2);
        $this->assertSame(14.2, $row->respiration_rate);
        $this->assertNotNull($this->user->fresh()->apple_health_synced_at);
        $this->assertTrue($this->user->fresh()->receivesHealthMetrics());

        // Ein Tag ohne Wert bleibt ohne Wert, nicht 0.
        $this->assertNull(GarminDailyMetric::whereDate('date', '2026-11-07')->first()->spo2);
    }

    public function test_a_watch_with_its_own_connection_wins(): void
    {
        $this->consent();
        GarminDailyMetric::create(['user_id' => $this->user->id, 'date' => '2026-11-01', 'source' => 'apple', 'hrv' => 40]);
        GarminConnection::create([
            'user_id'                 => $this->user->id,
            'garmin_user_id'          => 'g-1',
            'access_token'            => 'a',
            'refresh_token'           => 'r',
            'access_token_expires_at' => now()->addHours(20),
            'permissions'             => [GarminConnection::HEALTH],
            'ai_consent_at'           => now(),
        ]);
        GarminDailyMetric::create(['user_id' => $this->user->id, 'date' => '2026-11-08', 'source' => 'garmin', 'hrv' => 70]);

        $this->actingAs($this->user->fresh())
            ->postJson('/health/apple/metrics', ['days' => [$this->day()]])
            ->assertJson(['accepted' => false]);

        $this->assertSame(['garmin'], GarminDailyMetric::where('user_id', $this->user->id)->pluck('source')->all());
        $this->assertSame(70.0, GarminDailyMetric::first()->hrv);
    }

    public function test_revoking_deletes_the_metrics_but_keeps_the_activities(): void
    {
        $this->consent();
        GarminDailyMetric::create(['user_id' => $this->user->id, 'date' => '2026-11-08', 'source' => 'apple', 'hrv' => 50]);
        $this->actingAs($this->user)->postJson('/health/apple/workouts', ['workouts' => [$this->watchRun()]])->assertJson(['accepted' => true]);

        $this->actingAs($this->user)
            ->patch('/health/apple/consent', ['enabled' => false])
            ->assertSessionHasNoErrors();

        $this->assertNull($this->user->fresh()->apple_health_consent_at);
        $this->assertSame(0, GarminDailyMetric::count());
        $this->assertSame(1, Activity::where('source', 'apple')->count());
    }

    public function test_a_watch_run_becomes_an_activity(): void
    {
        $this->consent();

        $this->assertSame(Activity::SOURCE_APPLE, $this->user->fresh()->activitySource());

        $this->actingAs($this->user)
            ->postJson('/health/apple/workouts', ['workouts' => [$this->watchRun()]])
            ->assertOk()
            ->assertJson(['accepted' => true, 'outcomes' => ['imported' => 1]]);

        $activity = Activity::where('user_id', $this->user->id)->sole();
        $this->assertSame('apple', $activity->source);
        $this->assertSame('Run', $activity->type);
        $this->assertSame('Lauf', $activity->name);
        $this->assertSame(Carbon::parse('2026-11-08T16:00:00Z')->timestamp, (int) $activity->apple_start);
        $this->assertEquals(6000, $activity->distance);
        $this->assertSame(1800, (int) $activity->moving_time);
        $this->assertEquals(148.4, $activity->average_heartrate);
        $this->assertSame('Apple Watch von Jan', $activity->device_name);
        $this->assertCount(2, $activity->laps);
        $this->assertEquals(155, $activity->laps[1]['average_heartrate']);

        // Bestzeiten aus der Streckenreihe: 1 km und 5 km in 5:00/km.
        $fiveK = $activity->bestEfforts()->where('distance_m', 5000)->first();
        $this->assertNotNull($fiveK);
        $this->assertSame(1500, (int) $fiveK->elapsed_time);

        // Derselbe Lauf noch einmal: nichts Neues.
        $this->actingAs($this->user)
            ->postJson('/health/apple/workouts', ['workouts' => [$this->watchRun()]])
            ->assertJson(['outcomes' => ['imported' => 0, 'known' => 1]]);
        $this->assertSame(1, Activity::count());
    }

    /**
     * Der Rückblick über 90 Tage schickt 25 Trainings je Anfrage, ein Lauf
     * bis zu 2.000 Messpunkte. Mit Platzhalter-Regeln (`stream.*.*`) brauchte
     * allein die Prüfung dafür über 30 s, der Webserver brach ab, und der
     * Rückblick scheiterte bei jedem Öffnen von Neuem (11.12.2026, Athlet 30).
     */
    public function test_a_full_backfill_batch_is_checked_quickly(): void
    {
        $this->consent();

        $workouts = [];
        for ($w = 0; $w < 25; $w++) {
            $run = $this->watchRun(Carbon::parse('2026-09-15T07:00:00Z')->addDays($w * 3)->toIso8601String());
            $run['stream'] = [];
            for ($i = 0; $i < 2000; $i++) {
                $run['stream'][] = [$i * 0.9, $i * 3];
            }
            $workouts[] = $run;
        }

        $started = microtime(true);
        $this->actingAs($this->user)
            ->postJson('/health/apple/workouts', ['workouts' => $workouts])
            ->assertOk()
            ->assertJson(['accepted' => true, 'outcomes' => ['imported' => 25]]);

        $this->assertLessThan(15, microtime(true) - $started);
    }

    public function test_a_broken_stream_point_is_rejected(): void
    {
        $this->consent();

        foreach ([[[0, 0], [60]], [[0, 0], [60, -5]], [[0, 0], [60, 'x']], [[0, 0], 7]] as $stream) {
            $run = $this->watchRun();
            $run['stream'] = $stream;

            $this->actingAs($this->user)
                ->postJson('/health/apple/workouts', ['workouts' => [$run]])
                ->assertStatus(422)
                ->assertJsonValidationErrors('workouts.0.stream');
        }

        $this->assertSame(0, Activity::count());
    }

    /**
     * iPhone und Watch zusammengezählt (Saskia, 03.12.2026): 6 km in 30 min,
     * die Reihe sagt 12 km — daraus darf keine 5 km in 12:30 werden.
     */
    public function test_a_doubled_distance_stream_yields_no_best_efforts(): void
    {
        $this->consent();

        $run = $this->watchRun();
        $run['stream'] = array_map(fn ($p) => [$p[0], $p[1] * 2], $run['stream']);

        $this->actingAs($this->user)
            ->postJson('/health/apple/workouts', ['workouts' => [$run]])
            ->assertJson(['outcomes' => ['imported' => 1]]);

        $activity = Activity::where('user_id', $this->user->id)->sole();
        $this->assertEquals(6000, $activity->distance);
        $this->assertSame(0, $activity->bestEfforts()->count());
    }

    public function test_the_stream_check_allows_small_deviations(): void
    {
        $stream = [[0, 0], [1800, 6150]];

        $this->assertTrue(\App\Services\PhoneHealth\PhoneWorkoutImporter::streamMatches($stream, 6000));
        $this->assertFalse(\App\Services\PhoneHealth\PhoneWorkoutImporter::streamMatches([[0, 0], [1800, 12000]], 6000));
        $this->assertFalse(\App\Services\PhoneHealth\PhoneWorkoutImporter::streamMatches($stream, 0));
    }

    /** Die Migration vom 03.12.2026: falsche Apple-Bestzeiten weg, Schwelle neu, Paces neu. */
    public function test_the_repair_drops_apple_best_efforts_and_resets_the_threshold(): void
    {
        $this->consent();
        $profile = $this->user->runnerProfile ?? $this->user->runnerProfile()->create([]);
        $profile->forceFill(['threshold_speed' => 8.2333, 'threshold_pace_calculated_at' => now()])->save();

        $apple = Activity::create([
            'user_id' => $this->user->id, 'apple_start' => now()->subDays(3)->timestamp, 'source' => 'apple',
            'name' => 'Lauf', 'type' => 'Run', 'start_date' => now()->subDays(3),
            'distance' => 6000, 'moving_time' => 2685, 'elapsed_time' => 2712, 'average_speed' => 2.23,
        ]);
        $garmin = Activity::create([
            'user_id' => $this->user->id, 'garmin_activity_id' => 4711, 'source' => 'garmin',
            'name' => 'Lauf', 'type' => 'Run', 'start_date' => now()->subDays(4),
            'distance' => 5000, 'moving_time' => 1800, 'elapsed_time' => 1800, 'average_speed' => 2.78,
        ]);
        foreach ([[$apple, 1115], [$garmin, 1800]] as [$activity, $time]) {
            \App\Models\BestEffort::create([
                'user_id' => $this->user->id, 'activity_id' => $activity->id, 'distance_key' => '5k',
                'distance_m' => 5000, 'elapsed_time' => $time, 'achieved_at' => $activity->start_date,
            ]);
        }
        $profile->forceFill(['pending_pr_activity_id' => $apple->id])->save();

        // Seit 04.12.2026 zählt die erfundene 18:35 schon vor der Reparatur
        // nicht mehr (BestEffortService::implausible()): es gelten die 5 km in 30:00.
        $this->assertLessThan(35, $profile->fresh()->vdotInfo()['value']);

        // Zwei geplante Läufe: einer vom Plan, einer vom Coach (gepinnt).
        $structure = app(\App\Services\Run\SessionStructure::class);
        $sessions  = [];
        foreach ([null, now()] as $i => $pinned) {
            $session = \App\Models\TrainingSession::create([
                'user_id' => $this->user->id, 'planned_date' => now()->addDays($i + 1)->toDateString(),
                'type' => 'easy_run', 'title' => 'Locker', 'intensity' => 'low', 'status' => 'planned',
                'duration_min' => 45, 'distance_km' => 8, 'workout_variant' => 'locker', 'pinned_at' => $pinned,
            ]);
            $session->setRelation('user', $this->user->fresh());
            $structure->apply($session);
            $session->save();
            $sessions[] = $session;
        }
        $fastKm = $sessions[0]->distance_km;

        (require base_path('database/migrations/2026_12_03_190000_remove_doubled_apple_best_efforts.php'))->up();

        $this->assertSame(0, $apple->bestEfforts()->count());
        $this->assertSame(1, $garmin->bestEfforts()->count());

        $profile = $profile->fresh();
        $this->assertNull($profile->threshold_speed);
        $this->assertNull($profile->threshold_pace_calculated_at);
        $this->assertNull($profile->pending_pr_activity_id);
        // Jetzt zählt die 5 km in 30:00, nicht mehr die erfundene 18:35.
        $this->assertLessThan(35, $profile->vdotInfo()['value']);

        // Dieselben 45 min im richtigen Tempo — nie mehr Kilometer als vorher.
        foreach ($sessions as $session) {
            $this->assertSame(45, (int) $session->fresh()->duration_min);
            $this->assertLessThanOrEqual($fastKm, $session->fresh()->distance_km);
        }
    }

    public function test_workouts_are_ignored_while_another_source_delivers(): void
    {
        $this->consent();
        StravaAccount::create([
            'user_id'          => $this->user->id,
            'strava_id'        => 4711,
            'access_token'     => 'tok',
            'refresh_token'    => 'ref',
            'token_expires_at' => now()->addDay(),
        ]);

        $user = $this->user->fresh();
        $this->assertSame(['strava', 'apple'], $user->usableActivitySources());
        $this->assertSame('strava', $user->activitySource());

        $this->actingAs($user)
            ->postJson('/health/apple/workouts', ['workouts' => [$this->watchRun()]])
            ->assertJson(['accepted' => false]);

        $this->assertSame(0, Activity::count());
    }

    public function test_the_app_learns_what_to_send(): void
    {
        $this->actingAs($this->user)->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('auth.appleHealth', null));

        $this->consent();

        $this->actingAs($this->user->fresh())->get('/dashboard')
            ->assertInertia(fn ($page) => $page
                ->where('auth.appleHealth.metrics', true)
                ->where('auth.appleHealth.workouts', true)
                ->where('auth.appleHealth.metrics_synced', false));
    }

    public function test_apple_vo2max_names_its_source(): void
    {
        $this->consent();
        GarminDailyMetric::create(['user_id' => $this->user->id, 'date' => '2026-11-07', 'source' => 'apple', 'vo2max' => 53.4]);

        $info = app(VdotService::class)->forProfile($this->user->runnerProfile ?? $this->user->runnerProfile()->create([]));

        $this->assertSame('garmin', $info['source']);
        $this->assertStringContainsString('Apple Health', $info['label']);
    }

    public function test_breathing_and_oxygen_reach_the_plan_summary(): void
    {
        foreach (range(1, 20) as $i) {
            GarminDailyMetric::create([
                'user_id' => $this->user->id, 'date' => now()->subDays($i)->toDateString(), 'source' => 'apple',
                'respiration_rate' => $i <= 7 ? 16.0 : 14.0, 'spo2' => 96.0,
            ]);
        }

        $summary = app(GarminHealthSummary::class)->forUser($this->user->id, CarbonImmutable::parse('2026-11-08'));

        $this->assertTrue(collect($summary['lines'])->contains(fn ($l) => str_starts_with($l, 'Atemfrequenz nachts')));
        $this->assertTrue(collect($summary['lines'])->contains(fn ($l) => str_starts_with($l, 'Blutsauerstoff: 96')));
        $this->assertContains('Atemfrequenz liegt über der Grundlinie', $summary['flags']);
    }
}
