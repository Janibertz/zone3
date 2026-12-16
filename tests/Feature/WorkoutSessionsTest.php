<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Models\Workout;
use App\Services\Run\PaceRefresh;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Eine Einheit merkt sich ihr Workout, und Einplanen geht „statt“ oder
 * „zusätzlich“ (Jan, 08.12.2026).
 */
class WorkoutSessionsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private TrainingPlan $plan;
    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-08 08:00:00');
        Queue::fake();

        $this->user = User::factory()->onboarded()->create();
        RunnerProfile::create(['user_id' => $this->user->id, 'threshold_speed' => 4.35]);

        $this->event = Event::create([
            'user_id' => $this->user->id, 'name' => 'HM', 'event_date' => '2027-04-11',
            'race_distance' => 'half_marathon', 'priority' => 'A',
        ]);
        $this->plan = TrainingPlan::create(['user_id' => $this->user->id, 'event_id' => $this->event->id, 'sessions' => [], 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function workout(array $attrs = []): Workout
    {
        return Workout::create($attrs + [
            'user_id' => $this->user->id, 'name' => '4 × 3 min', 'type' => 'interval',
            'blocks'  => [
                ['type' => 'warmup', 'duration_mode' => 'time', 'duration_sec' => 600, 'pace_zone' => 2],
                ['type' => 'repeat', 'repetitions' => 4, 'steps' => [
                    ['type' => 'work', 'duration_mode' => 'time', 'duration_sec' => 180, 'pace_mode' => 'threshold', 'threshold_offset' => -10, 'pace_zone' => 5],
                    ['type' => 'rest', 'duration_mode' => 'time', 'duration_sec' => 120, 'pace_zone' => 1],
                ]],
            ],
        ]);
    }

    private function planned(string $date, string $type = 'easy_run', array $attrs = []): TrainingSession
    {
        return TrainingSession::create($attrs + [
            'user_id' => $this->user->id, 'training_plan_id' => $this->plan->id, 'event_id' => $this->event->id,
            'planned_date' => $date, 'type' => $type, 'title' => 'Locker', 'intensity' => 'low',
            'status' => 'planned', 'sort_order' => 0,
        ]);
    }

    private function schedule(Workout $w, string $date, ?int $instead = null)
    {
        return $this->actingAs($this->user)->postJson(route('workouts.schedule', $w), array_filter(['date' => $date, 'instead' => $instead]));
    }

    public function test_scheduling_remembers_the_workout(): void
    {
        $w = $this->workout();
        $this->schedule($w, '2026-12-10')->assertOk();

        $s = TrainingSession::where('title', '4 × 3 min')->firstOrFail();
        $this->assertSame($w->id, $s->workout_id);
        $this->assertSame('high', $s->intensity);
        $this->assertNull($s->training_plan_id);
    }

    public function test_instead_replaces_the_planned_run_and_keeps_its_place(): void
    {
        $run = $this->planned('2026-12-10', 'easy_run', ['workout_variant' => 'locker']);
        $w   = $this->workout();

        $this->schedule($w, '2026-12-10', $run->id)->assertOk();

        $run->refresh();
        $this->assertSame(1, TrainingSession::whereDate('planned_date', '2026-12-10')->count());
        $this->assertSame('4 × 3 min', $run->title);
        $this->assertSame('interval', $run->type);
        $this->assertSame($this->plan->id, $run->training_plan_id);
        $this->assertSame($w->id, $run->workout_id);
        $this->assertNull($run->workout_variant);
        $this->assertNotNull($run->pinned_at);
    }

    public function test_a_race_or_another_day_cannot_be_replaced(): void
    {
        $race = $this->planned('2026-12-10', 'race_prep', ['title' => '10 km']);
        $run  = $this->planned('2026-12-11');
        $w    = $this->workout();

        $this->schedule($w, '2026-12-10', $race->id)->assertStatus(422);
        $this->schedule($w, '2026-12-10', $run->id)->assertStatus(422);
        $this->assertSame('race_prep', $race->fresh()->type);
        $this->assertSame('Locker', $run->fresh()->title);
    }

    public function test_a_rest_day_makes_room_for_the_workout(): void
    {
        $rest = $this->planned('2026-12-12', 'rest', ['title' => 'Ruhetag', 'intensity' => 'rest']);

        $this->actingAs($this->user)->getJson(route('workouts.day', ['date' => '2026-12-12']))
            ->assertOk()->assertJsonPath('instead', $rest->id);

        $this->schedule($this->workout(), '2026-12-12', $rest->id)->assertOk();

        $this->assertSame(1, TrainingSession::whereDate('planned_date', '2026-12-12')->count());
        $this->assertSame('interval', $rest->fresh()->type);
    }

    public function test_the_day_suggests_replacing_the_run(): void
    {
        $this->planned('2026-12-10', 'strength', ['title' => 'Kraft', 'sort_order' => 1]);
        $run = $this->planned('2026-12-10');

        $this->actingAs($this->user)->getJson(route('workouts.day', ['date' => '2026-12-10']))
            ->assertOk()
            ->assertJsonCount(2, 'sessions')
            ->assertJsonPath('instead', $run->id);

        $this->actingAs($this->user)->getJson(route('workouts.day', ['date' => '2026-12-12']))
            ->assertOk()->assertJsonCount(0, 'sessions')->assertJsonPath('instead', null);
    }

    public function test_saving_the_workout_lists_its_scheduled_sessions(): void
    {
        $w = $this->workout();
        $this->schedule($w, '2026-12-10')->assertOk();
        $this->schedule($w, '2026-12-15')->assertOk();
        // Vergangen und erledigt zählt nicht.
        TrainingSession::where('workout_id', $w->id)->whereDate('planned_date', '2026-12-15')->update(['status' => 'completed']);

        $this->actingAs($this->user)->putJson(route('workouts.update', $w), [
            'name' => '5 × 3 min', 'type' => 'interval', 'blocks' => $w->blocks,
        ])->assertOk()
            ->assertJsonCount(1, 'scheduled')
            ->assertJsonPath('scheduled.0.date', '2026-12-10');
    }

    public function test_refill_changes_only_the_selected_sessions(): void
    {
        $w = $this->workout();
        $this->schedule($w, '2026-12-10')->assertOk();
        $run = $this->planned('2026-12-12');
        $this->schedule($w, '2026-12-12', $run->id)->assertOk();

        $blocks = $w->blocks;
        $blocks[1]['repetitions'] = 6;
        $this->actingAs($this->user)->putJson(route('workouts.update', $w), [
            'name' => '6 × 3 min', 'type' => 'interval', 'blocks' => $blocks,
        ])->assertOk();

        $this->actingAs($this->user)->postJson(route('workouts.refill', $w), ['sessions' => [$run->id]])
            ->assertOk()->assertJsonPath('updated', 1);

        $run->refresh();
        $this->assertSame('6 × 3 min', $run->title);
        $this->assertSame(6, $run->steps[1]['repetitions']);
        $this->assertSame($this->plan->id, $run->training_plan_id);
        $this->assertSame('2026-12-12', $run->planned_date->toDateString());

        $other = TrainingSession::whereDate('planned_date', '2026-12-10')->firstOrFail();
        $this->assertSame('4 × 3 min', $other->title);
    }

    public function test_another_athletes_sessions_never_change(): void
    {
        $w = $this->workout(['is_public' => true, 'coach_approved_at' => now()]);
        $other = User::factory()->onboarded()->create();
        $theirs = TrainingSession::create([
            'user_id' => $other->id, 'planned_date' => '2026-12-10', 'type' => 'easy_run', 'title' => 'Locker',
            'intensity' => 'low', 'status' => 'planned', 'sort_order' => 0,
        ]);
        $this->actingAs($other)->postJson(route('workouts.apply-to-session', [$theirs, $w]))->assertRedirect();
        $this->assertSame($w->id, $theirs->fresh()->workout_id);

        $this->actingAs($this->user)->postJson(route('workouts.refill', $w), ['sessions' => [$theirs->id]])
            ->assertOk()->assertJsonPath('updated', 0);
    }

    public function test_the_plan_page_path_remembers_the_workout_too(): void
    {
        $run = $this->planned('2026-12-10');
        $w   = $this->workout();

        $this->actingAs($this->user)->patchJson(route('training-sessions.apply-workout', $run), ['workout_id' => $w->id])->assertOk();

        $this->assertSame($w->id, $run->fresh()->workout_id);
    }

    public function test_a_coach_change_releases_the_session_but_new_paces_do_not(): void
    {
        $w = $this->workout();
        $this->schedule($w, '2026-12-10')->assertOk();
        $s = TrainingSession::where('workout_id', $w->id)->firstOrFail();

        // Neue Schwelle: dieselbe Einheit, andere Tempi.
        app(PaceRefresh::class)->forUser($this->user->id);
        RunnerProfile::where('user_id', $this->user->id)->update(['threshold_speed' => 4.1]);
        app(PaceRefresh::class)->forUser($this->user->id);
        $this->assertSame($w->id, $s->fresh()->workout_id);
        $this->assertNotSame($s->steps[1]['pace_target'], $s->fresh()->steps[1]['pace_target']);

        // Der Coach macht etwas anderes daraus.
        $s->fresh()->update(['title' => 'Locker 40 min', 'type' => 'easy_run']);
        $this->assertNull($s->fresh()->workout_id);
    }

    public function test_deleting_the_workout_keeps_the_session(): void
    {
        $w = $this->workout();
        $this->schedule($w, '2026-12-10')->assertOk();
        $this->actingAs($this->user)->deleteJson(route('workouts.destroy', $w))->assertOk();

        $s = TrainingSession::whereDate('planned_date', '2026-12-10')->firstOrFail();
        $this->assertNull($s->workout_id);
        $this->assertSame('4 × 3 min', $s->title);
    }
}
