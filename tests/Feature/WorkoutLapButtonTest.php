<?php

namespace Tests\Feature;

use App\Models\RunnerProfile;
use App\Models\User;
use App\Models\Workout;
use App\Services\Garmin\GarminWorkoutBuilder;
use App\Services\Run\SessionStructure;
use App\Services\WorkoutPaceResolver;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * „LAP" am Ein- und Auslaufen im Builder (Jan, 08.12.2026: im Workout
 * eingestellt, im Plan und auf der Uhr standen 10 min).
 */
class WorkoutLapButtonTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-08 07:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function workout(bool $lap): Workout
    {
        $user = User::factory()->onboarded()->create();
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.25]);

        return Workout::create([
            'user_id' => $user->id, 'name' => 'Laufclub', 'type' => 'interval',
            'blocks'  => [
                ['type' => 'warmup', 'label' => 'Aufwärmen', 'duration_mode' => 'time', 'duration_sec' => 600, 'pace_zone' => 2, 'lap_button' => $lap],
                ['type' => 'repeat', 'repetitions' => 5, 'steps' => [
                    ['type' => 'work', 'label' => 'Intervall', 'duration_mode' => 'distance', 'distance_m' => 1000, 'pace_zone' => 4],
                    ['type' => 'rest', 'label' => 'Pause', 'duration_mode' => 'time', 'duration_sec' => 120, 'pace_zone' => 1],
                ]],
                ['type' => 'cooldown', 'label' => 'Auslaufen', 'duration_mode' => 'time', 'duration_sec' => 600, 'pace_zone' => 1, 'lap_button' => $lap],
            ],
        ]);
    }

    public function test_lap_ends_become_open_steps_and_do_not_count(): void
    {
        $w = $this->workout(true);
        $r = app(WorkoutPaceResolver::class)->resolve($w, $w->user->runnerProfile);

        $this->assertTrue($r['steps'][0]['open']);
        $this->assertSame('warmup', $r['steps'][0]['type']);
        $this->assertSame(0, $r['steps'][0]['duration_min']);
        $this->assertTrue(end($r['steps'])['open']);
        $this->assertSame(['warmup' => true, 'cooldown' => true], SessionStructure::openEnds($r['steps']));

        $closed = app(WorkoutPaceResolver::class)->resolve($this->workout(false), $w->user->runnerProfile);
        $this->assertEqualsWithDelta($closed['duration_min'] - 20, $r['duration_min'], 1);
        $this->assertLessThan($closed['distance_km'], $r['distance_km']);
    }

    public function test_without_lap_nothing_changes(): void
    {
        $w = $this->workout(false);
        $r = app(WorkoutPaceResolver::class)->resolve($w, $w->user->runnerProfile);

        $this->assertArrayNotHasKey('open', $r['steps'][0]);
        $this->assertSame(10, $r['steps'][0]['duration_min']);
    }

    public function test_the_watch_gets_a_lap_button_step(): void
    {
        $w = $this->workout(true);
        $r = app(WorkoutPaceResolver::class)->resolve($w, $w->user->runnerProfile);

        $payload = app(GarminWorkoutBuilder::class)->build('Laufclub', null, $r['steps']);
        $steps   = $payload['segments'][0]['steps'];

        $this->assertSame('OPEN', $steps[0]['durationType']);
        $this->assertSame('OPEN', end($steps)['durationType']);
    }

    public function test_workout_totals_skip_lap_blocks(): void
    {
        $w = $this->workout(true);

        // nur die Trabpausen nach Zeit, die Intervalle sind Strecken
        $this->assertSame(120 * 5, Workout::computeDurationSec($w->blocks));
        $this->assertSame(5000.0, (float) Workout::computeDistanceM($w->blocks));
    }

    public function test_a_session_scheduled_before_the_fix_gets_open_ends(): void
    {
        $w   = $this->workout(true);
        $old = app(WorkoutPaceResolver::class)->resolve($w, $w->user->runnerProfile, withLapButton: false);

        $session = \App\Models\TrainingSession::create([
            'user_id' => $w->user_id, 'planned_date' => '2026-12-08', 'type' => 'interval', 'title' => 'Laufclub',
            'intensity' => 'high', 'status' => 'planned', 'sort_order' => 0, 'pinned_at' => now(),
            // MySQL speichert JSON mit sortierten Schlüsseln.
            'steps' => array_map(function ($st) { ksort($st); return $st; }, $old['steps']), 'duration_min' => $old['duration_min'], 'distance_km' => $old['distance_km'],
        ]);
        $changed = \App\Models\TrainingSession::create([
            'user_id' => $w->user_id, 'planned_date' => '2026-12-09', 'type' => 'interval', 'title' => 'Laufclub',
            'intensity' => 'high', 'status' => 'planned', 'sort_order' => 0,
            'steps' => array_slice($old['steps'], 1), 'duration_min' => 40,
        ]);

        (require database_path('migrations/2026_12_08_073000_open_lap_ends_in_scheduled_workouts_again.php'))->up();

        $this->assertTrue($session->fresh()->steps[0]['open']);
        $this->assertLessThan($old['duration_min'], $session->fresh()->duration_min);
        $this->assertArrayNotHasKey('open', $changed->fresh()->steps[0]);
    }
}
