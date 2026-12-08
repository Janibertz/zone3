<?php

namespace Tests\Feature;

use App\Models\RunnerProfile;
use App\Models\TrainingSession;
use App\Models\User;
use App\Models\Workout;
use App\Services\PaceFormat;
use App\Services\Run\PaceRefresh;
use App\Services\Vdot;
use App\Services\WorkoutPaceResolver;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Tempo im Builder (Jan, 08.12.2026): Zone, Renntempo aus der heutigen Form
 * oder „Schwelle ±“, das mit der Schwelle wandert.
 */
class WorkoutTempoTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private RunnerProfile $profile;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-08 08:00:00');
        Queue::fake();

        $this->user    = User::factory()->onboarded()->create();
        $this->profile = RunnerProfile::create(['user_id' => $this->user->id, 'threshold_speed' => 4.35]); // 4:21
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function threshold(): int
    {
        return (int) round(Vdot::paceAt($this->profile->fresh()->vdot(), Vdot::THRESHOLD));
    }

    private function workout(array $step): Workout
    {
        return Workout::create([
            'user_id' => $this->user->id, 'name' => 'Test', 'type' => 'interval',
            'blocks'  => [
                ['type' => 'repeat', 'repetitions' => 4, 'steps' => [
                    ['type' => 'work', 'duration_mode' => 'time', 'duration_sec' => 180] + $step,
                    ['type' => 'rest', 'duration_mode' => 'time', 'duration_sec' => 120, 'pace_zone' => 1],
                ]],
            ],
        ]);
    }

    private function work(Workout $w): array
    {
        return app(WorkoutPaceResolver::class)->resolve($w, $this->profile->fresh())['steps'][0];
    }

    public function test_zone_four_is_the_threshold_and_carries_a_key(): void
    {
        $step = $this->work($this->workout(['pace_zone' => 4]));

        $this->assertSame('zone4', $step['pace_key']);
        $this->assertSame(PaceFormat::fromSeconds($this->threshold()), $step['pace_target']);
        $this->assertSame(4, $step['zone']);
    }

    public function test_threshold_minus_ten_is_ten_seconds_faster_and_interval_zone(): void
    {
        $step = $this->work($this->workout(['pace_mode' => 'threshold', 'threshold_offset' => -10]));

        $this->assertSame('threshold-10', $step['pace_key']);
        $this->assertSame(PaceFormat::target($this->threshold() - 10), $step['pace_target']);
        $this->assertSame(5, $step['zone']);
    }

    public function test_threshold_plus_twenty_is_slower_and_zone_three(): void
    {
        $step = $this->work($this->workout(['pace_mode' => 'threshold', 'threshold_offset' => 20]));

        $this->assertSame('threshold+20', $step['pace_key']);
        $this->assertSame(PaceFormat::fromSeconds($this->threshold() + 20), $step['pace_target']);
        $this->assertSame(3, $step['zone']);
    }

    public function test_race_pace_comes_from_todays_form(): void
    {
        $vdot = $this->profile->fresh()->vdot();
        $step = $this->work($this->workout(['pace_mode' => 'race', 'race' => '10k']));

        $this->assertSame('race10k', $step['pace_key']);
        $this->assertSame(PaceFormat::fromSeconds(Vdot::raceSeconds($vdot, 10000) / 10), $step['pace_target']);
        $this->assertSame(4, $step['zone']);
    }

    public function test_rest_steps_get_no_pace_and_no_key(): void
    {
        $rest = app(WorkoutPaceResolver::class)->resolve($this->workout(['pace_zone' => 4]), $this->profile)['steps'][1];

        $this->assertNull($rest['pace_target']);
        $this->assertNull($rest['pace_key']);
    }

    public function test_without_form_there_is_no_pace(): void
    {
        $this->profile->update(['threshold_speed' => null]);
        $step = app(WorkoutPaceResolver::class)->resolve($this->workout(['pace_mode' => 'threshold', 'threshold_offset' => -10]), $this->profile->fresh())['steps'][0];

        $this->assertNull($step['pace_target']);
        $this->assertNull($step['pace_key']);
        $this->assertSame(5, $step['zone']);
    }

    public function test_a_scheduled_workout_follows_a_new_threshold(): void
    {
        $w = $this->workout(['pace_mode' => 'threshold', 'threshold_offset' => -10]);
        $this->actingAs($this->user)->postJson(route('workouts.schedule', $w), ['date' => '2026-12-10'])->assertOk();
        app(PaceRefresh::class)->forUser($this->user->id); // merkt sich den Stand

        $this->profile->update(['threshold_speed' => 4.15]); // 4:09
        app(PaceRefresh::class)->forUser($this->user->id);

        $session = TrainingSession::where('user_id', $this->user->id)->whereDate('planned_date', '2026-12-10')->firstOrFail();
        $this->assertSame(PaceFormat::target($this->threshold() - 10), $session->steps[0]['pace_target']);
    }

    public function test_saving_cleans_up_the_tempo_choice(): void
    {
        $this->actingAs($this->user)->postJson(route('workouts.store'), [
            'name' => 'Neu', 'type' => 'interval',
            'blocks' => [
                ['type' => 'active', 'duration_mode' => 'time', 'duration_sec' => 600, 'pace_zone' => 2, 'pace' => '4:00',
                    'pace_mode' => 'threshold', 'threshold_offset' => -500],
                ['type' => 'repeat', 'repetitions' => 3, 'steps' => [
                    ['type' => 'work', 'duration_mode' => 'time', 'duration_sec' => 60, 'pace_zone' => 4, 'pace_mode' => 'race', 'race' => 'mile'],
                    ['type' => 'work', 'duration_mode' => 'time', 'duration_sec' => 60, 'pace_zone' => 2, 'pace_mode' => 'race', 'race' => 'marathon'],
                ]],
            ],
        ])->assertSuccessful();

        $blocks = Workout::where('name', 'Neu')->firstOrFail()->blocks;
        $this->assertArrayNotHasKey('pace', $blocks[0]);
        $this->assertSame(WorkoutPaceResolver::OFFSET_MIN, $blocks[0]['threshold_offset']);
        $this->assertSame(5, $blocks[0]['pace_zone']);
        $this->assertArrayNotHasKey('pace_mode', $blocks[1]['steps'][0]); // unbekanntes Rennen → Zone
        $this->assertSame(4, $blocks[1]['steps'][0]['pace_zone']);
        $this->assertSame(3, $blocks[1]['steps'][1]['pace_zone']);
    }

    public function test_an_old_pace_target_becomes_an_offset_to_the_threshold(): void
    {
        $t = $this->threshold();
        $w = Workout::create([
            'user_id' => $this->user->id, 'name' => 'Alt', 'type' => 'tempo_run',
            'blocks'  => [
                ['type' => 'active', 'duration_mode' => 'time', 'duration_sec' => 1200, 'pace_zone' => 4, 'pace' => PaceFormat::fromSeconds($t - 12)],
                ['type' => 'cooldown', 'duration_mode' => 'time', 'duration_sec' => 600, 'pace_zone' => 1, 'pace' => ''],
            ],
        ]);

        (require database_path('migrations/2026_12_08_150000_workout_pace_becomes_threshold_offset.php'))->up();

        $blocks = $w->fresh()->blocks;
        $this->assertSame('threshold', $blocks[0]['pace_mode']);
        $this->assertSame(-12, $blocks[0]['threshold_offset']);
        $this->assertSame(5, $blocks[0]['pace_zone']);
        $this->assertArrayNotHasKey('pace', $blocks[1]);
        $this->assertSame(1, $blocks[1]['pace_zone']);
    }

    public function test_the_builder_gets_todays_tempi(): void
    {
        $this->actingAs($this->user)->get(route('workouts.create'))
            ->assertInertia(fn ($page) => $page
                ->where('tempo.threshold', $this->threshold())
                ->has('tempo.zones', 5)
                ->has('tempo.races', 4));
    }
}
