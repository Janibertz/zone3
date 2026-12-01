<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\RunnerProfile;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\ActivityImportService;
use App\Services\Strength\StrengthCatalog;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Kraftbereich neu (01.12.2026, Jan): Übungen tauschen (Leichter/Schwerer),
 * geführtes Training mit Protokoll, und die Uhr hängt sich danach an.
 */
class StrengthGuidedTrainingTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-12-01';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::DAY.' 17:00:00');
        Queue::fake();
        app(StrengthCatalog::class)->forget();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function athlete(array $equipment = []): User
    {
        $user = User::factory()->onboarded()->create();
        RunnerProfile::updateOrCreate(['user_id' => $user->id], ['strength_equipment' => $equipment]);

        return $user->fresh();
    }

    private function strength(User $user, array $attrs = []): TrainingSession
    {
        return TrainingSession::create(array_merge([
            'user_id' => $user->id, 'planned_date' => self::DAY, 'type' => 'strength', 'title' => 'Beine & Rumpf',
            'duration_min' => 35, 'intensity' => 'medium', 'status' => 'planned',
            'exercises' => [
                ['key' => 'goblet_squat', 'name' => 'Goblet Squat', 'sets' => 3, 'reps' => '10', 'load' => '12 kg', 'note' => null],
                ['key' => 'plank', 'name' => 'Unterarmstütz', 'sets' => 3, 'reps' => '45 s', 'load' => null, 'note' => null],
            ],
        ], $attrs));
    }

    public function test_alternatives_stay_in_the_family_and_respect_the_equipment(): void
    {
        $catalog = app(StrengthCatalog::class);
        $shown = $catalog->present([['key' => 'bulgarian_split_squat', 'sets' => 3, 'reps' => '8 je Bein']], ['equipment' => ['dumbbells']]);

        $easier = $shown[0]['easier'];
        $this->assertNotEmpty($easier);
        foreach ($easier as $alt) {
            $e = $catalog->all()->firstWhere('key', $alt['key']);
            $this->assertTrue($e->active);
            $this->assertSame('beginner', $e->level);
            $this->assertNotEmpty(array_intersect($e->equipment, ['bodyweight', 'dumbbells']), "{$alt['key']} braucht Geräte, die fehlen");
        }

        // Nur was mit Körpergewicht oder Kurzhanteln geht.
        $all = collect($shown[0]['easier'])->concat($shown[0]['harder'])->pluck('key');
        foreach ($all as $key) {
            $this->assertNotEmpty(array_intersect($catalog->all()->firstWhere('key', $key)->equipment, ['bodyweight', 'dumbbells']), $key);
        }
    }

    public function test_the_plan_detail_offers_alternatives_only_while_the_session_is_open(): void
    {
        $user = $this->athlete();
        $open = $this->strength($user);
        $past = $this->strength($user, ['planned_date' => '2026-11-30']);

        $catalog = app(StrengthCatalog::class);
        $this->assertArrayHasKey('easier', $catalog->presentFor($open)[0]);
        $this->assertArrayNotHasKey('easier', $catalog->presentFor($past)[0]);

        $res = $this->actingAs($user)->getJson(route('training-sessions.show', $open))->assertOk();
        $this->assertTrue($res->json('session.can_train'));
        $this->assertSame('/images/exercises/goblet-squat-peak.webp', $res->json('session.exercises.0.image_end'));
    }

    public function test_swapping_keeps_the_numbers_and_pins_the_session(): void
    {
        $user = $this->athlete(['dumbbells']);
        $session = $this->strength($user);

        $this->actingAs($user)->postJson(route('training-sessions.exercises.swap', $session), ['index' => 0, 'key' => 'dumbbell_split_squat'])
            ->assertOk()
            ->assertJsonPath('session.exercises.0.key', 'dumbbell_split_squat')
            ->assertJsonPath('session.exercises.0.sets', 3)
            ->assertJsonPath('session.exercises.0.load', '12 kg');

        $fresh = $session->fresh();
        $this->assertNotNull($fresh->pinned_at);
        $this->assertSame('plank', $fresh->exercises[1]['key']);
    }

    public function test_swapping_a_hold_for_reps_takes_the_new_defaults(): void
    {
        $user = $this->athlete();
        $session = $this->strength($user);

        $this->actingAs($user)->postJson(route('training-sessions.exercises.swap', $session), ['index' => 1, 'key' => 'dead_bug'])->assertOk();

        $this->assertSame('dead_bug', $session->fresh()->exercises[1]['key']);
        $this->assertNotSame('45 s', $session->fresh()->exercises[1]['reps'], 'aus 45 s Halten werden Wiederholungen');
    }

    public function test_swap_is_refused_for_strangers_past_sessions_and_unknown_keys(): void
    {
        $user = $this->athlete();
        $session = $this->strength($user);

        $this->actingAs(User::factory()->onboarded()->create())
            ->postJson(route('training-sessions.exercises.swap', $session), ['index' => 0, 'key' => 'squat'])->assertForbidden();
        $this->actingAs($user)->postJson(route('training-sessions.exercises.swap', $session), ['index' => 0, 'key' => 'nope'])->assertStatus(422);
        $this->actingAs($user)->postJson(route('training-sessions.exercises.swap', $session), ['index' => 0, 'key' => 'tibialis_raise'])
            ->assertStatus(422);

        $past = $this->strength($user, ['planned_date' => '2026-11-30']);
        $this->actingAs($user)->postJson(route('training-sessions.exercises.swap', $past), ['index' => 0, 'key' => 'squat'])->assertStatus(422);
    }

    public function test_finishing_the_guided_training_completes_the_session_with_the_log(): void
    {
        $user = $this->athlete();
        $session = $this->strength($user);

        $this->actingAs($user)->postJson(route('training-sessions.strength-log', $session), [
            'started_at' => now()->subMinutes(32)->toIso8601String(),
            'exercises'  => [
                ['key' => 'goblet_squat', 'sets' => [['reps' => 10], ['reps' => 10], ['reps' => 8]]],
                ['key' => 'plank', 'sets' => [['seconds' => 45], ['seconds' => 40]]],
                ['key' => 'erfunden', 'sets' => [['reps' => 99]]],
            ],
        ])->assertOk()->assertJsonPath('session.status', 'completed');

        $fresh = $session->fresh();
        $this->assertSame('completed', $fresh->status);
        $this->assertSame(32, $fresh->strength_log['minutes']);
        $this->assertSame(['goblet_squat', 'plank'], array_column($fresh->strength_log['exercises'], 'key'));
        $this->assertSame([['reps' => 10], ['reps' => 10], ['reps' => 8]], $fresh->strength_log['exercises'][0]['sets']);
        $this->assertSame([['seconds' => 45], ['seconds' => 40]], $fresh->strength_log['exercises'][1]['sets']);

        // Zweimal abschließen geht nicht.
        $this->actingAs($user)->postJson(route('training-sessions.strength-log', $session), [
            'exercises' => [['key' => 'plank', 'sets' => []]],
        ])->assertStatus(422);
    }

    public function test_the_watch_attaches_to_a_guided_session_and_the_log_stays(): void
    {
        $user = $this->athlete();
        $session = $this->strength($user, [
            'status' => 'completed',
            'strength_log' => ['minutes' => 30, 'exercises' => [['key' => 'plank', 'name' => 'Unterarmstütz', 'sets' => [['seconds' => 45]]]]],
        ]);

        $activity = Activity::create([
            'user_id' => $user->id, 'garmin_activity_id' => 4711, 'source' => 'garmin', 'name' => 'Krafttraining',
            'type' => 'WeightTraining', 'start_date' => self::DAY.' 16:20:00', 'distance' => 0,
            'moving_time' => 1920, 'elapsed_time' => 1980, 'average_speed' => 0, 'average_heartrate' => 112,
        ]);

        app(ActivityImportService::class)->matchActivityToSession($user->id, $activity);

        $fresh = $session->fresh();
        $this->assertSame($activity->id, $fresh->activity_id);
        $this->assertSame('completed', $fresh->status);
        $this->assertSame(32, $fresh->duration_min, 'Dauer von der Uhr');
        $this->assertSame('plank', $fresh->strength_log['exercises'][0]['key']);
        $this->assertSame(1, TrainingSession::where('user_id', $user->id)->count(), 'keine ungeplante Zusatzeinheit');
    }

    public function test_a_run_does_not_attach_to_a_guided_strength_session(): void
    {
        $user = $this->athlete();
        $session = $this->strength($user, ['status' => 'completed', 'strength_log' => ['exercises' => []]]);

        $run = Activity::create([
            'user_id' => $user->id, 'garmin_activity_id' => 4712, 'source' => 'garmin', 'name' => 'Lauf',
            'type' => 'Run', 'start_date' => self::DAY.' 07:00:00', 'distance' => 8000, 'moving_time' => 2700,
            'elapsed_time' => 2700, 'average_speed' => 2.96,
        ]);

        app(ActivityImportService::class)->matchActivityToSession($user->id, $run);

        $this->assertNull($session->fresh()->activity_id);
    }
}
