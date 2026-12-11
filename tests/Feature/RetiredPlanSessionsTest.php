<?php

namespace Tests\Feature;

use App\Jobs\GenerateEventTrainingPlanJob;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\AI\TrainingPlanGenerator;
use App\Services\Plan\RetiredPlanSessions;
use App\Services\PlanContextBuilder;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Jan, 11.12.2026: ein abgeschalteter Plan verliert seine künftigen offenen
 * Einheiten, gepinnte ziehen in den neuen Plan um. Vorher blieben sie
 * unsichtbar stehen, und der Coach änderte sie statt der echten (Lea).
 */
class RetiredPlanSessionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-10-30 08:00'));
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-30 08:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function athlete(): User
    {
        $user = User::factory()->create();
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.25, 'weekly_availability' => [
            'monday'    => ['available' => true, 'duration_min' => 60],
            'tuesday'   => ['available' => true, 'duration_min' => 60],
            'wednesday' => ['available' => true, 'duration_min' => 60],
            'thursday'  => ['available' => false, 'duration_min' => 0],
            'friday'    => ['available' => true, 'duration_min' => 60],
            'saturday'  => ['available' => true, 'duration_min' => 120],
            'sunday'    => ['available' => true, 'duration_min' => 180],
        ]]);

        return $user;
    }

    private function race(User $user, string $name, string $date): Event
    {
        return Event::create([
            'user_id' => $user->id, 'name' => $name, 'event_date' => $date,
            'race_distance' => 'half_marathon', 'priority' => 'A',
        ]);
    }

    private function planned(TrainingPlan $plan, string $date, string $type, array $extra = []): TrainingSession
    {
        return TrainingSession::create(array_merge([
            'user_id' => $plan->user_id, 'training_plan_id' => $plan->id, 'event_id' => $plan->event_id,
            'planned_date' => $date, 'type' => $type, 'title' => 'Alt ' . $type, 'description' => '',
            'intensity' => 'low', 'status' => 'planned', 'sort_order' => 0, 'duration_min' => 45,
        ], $extra));
    }

    private function fakeModel(User $user, Event $event): void
    {
        $context = app(PlanContextBuilder::class)->build($user, $event, []);
        $answer  = [];
        foreach ($context->skeleton['days'] as $date => $day) {
            foreach ($day['slots'] as $slot) {
                $answer[] = [
                    'date' => $date, 'type' => $slot['type'], 'title' => 'Neu',
                    'description' => 'Locker.', 'distance_km' => 0, 'duration_min' => 30,
                    'intensity' => 'low', 'part' => null,
                ];
            }
        }

        $planner = \Mockery::mock(TrainingPlanGenerator::class)->makePartial();
        $planner->shouldReceive('withCoach')->andReturnSelf();
        $planner->shouldReceive('forUser')->andReturnSelf();
        $planner->shouldReceive('generateEventTrainingPlan')->andReturn($answer);
        $this->app->instance(TrainingPlanGenerator::class, $planner);
    }

    public function test_a_new_plan_clears_the_replaced_plan_and_takes_its_pinned_sessions(): void
    {
        $user    = $this->athlete();
        $old     = $this->race($user, 'Altes Ziel', '2027-03-01');
        $oldPlan = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $old->id, 'sessions' => [], 'is_active' => true]);

        $loose   = $this->planned($oldPlan, '2026-11-02', 'easy_run');
        $pinned  = $this->planned($oldPlan, '2026-11-04', 'easy_run', ['pinned_at' => now(), 'title' => 'Wunschlauf']);
        $done    = $this->planned($oldPlan, '2026-10-28', 'easy_run', ['status' => 'completed']);
        $missed  = $this->planned($oldPlan, '2026-10-29', 'easy_run', ['status' => 'missed']);

        $new = $this->race($user, 'Neues Ziel', '2027-04-11');

        // Der Planer kennt die gepinnte Einheit, bevor er plant.
        $context = app(PlanContextBuilder::class)->build($user, $new, []);
        $this->assertContains('2026-11-04', $context->blockedDates());

        $this->fakeModel($user, $new);
        dispatch_sync(new GenerateEventTrainingPlanJob($new->id, $user->id));

        $plan = TrainingPlan::where('event_id', $new->id)->where('is_active', true)->firstOrFail();

        $this->assertNull($loose->fresh());
        $this->assertSame($plan->id, (int) $pinned->fresh()->training_plan_id);
        $this->assertSame($new->id, (int) $pinned->fresh()->event_id);
        $this->assertSame('Wunschlauf', $pinned->fresh()->title);
        $this->assertSame($oldPlan->id, (int) $done->fresh()->training_plan_id);
        $this->assertSame($oldPlan->id, (int) $missed->fresh()->training_plan_id);

        // Kein zweiter Lauf neben der umgezogenen Einheit.
        $runs = TrainingSession::currentFor($user)->whereDate('planned_date', '2026-11-04')->get()
            ->filter(fn ($s) => $s->isRun());
        $this->assertCount(1, $runs);

        // Nichts Künftiges bleibt am abgeschalteten Plan stehen.
        $this->assertFalse(TrainingSession::where('training_plan_id', $oldPlan->id)
            ->where('status', 'planned')->whereDate('planned_date', '>=', '2026-10-30')->exists());
    }

    public function test_a_pinned_session_gives_way_to_the_same_kind_on_its_day_and_stays_without_a_new_plan(): void
    {
        $user    = $this->athlete();
        $old     = $this->race($user, 'Altes Ziel', '2027-03-01');
        $oldPlan = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $old->id, 'sessions' => [], 'is_active' => false]);
        $new     = $this->race($user, 'Neues Ziel', '2027-04-11');
        $plan    = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $new->id, 'sessions' => [], 'is_active' => true]);

        $real     = $this->planned($plan, '2026-11-07', 'long_run');
        $clash    = $this->planned($oldPlan, '2026-11-07', 'easy_run', ['pinned_at' => now()]);
        $strength = $this->planned($oldPlan, '2026-11-07', 'strength', ['pinned_at' => now()]);

        // Ohne neuen Plan bleibt eine gepinnte Einheit, wie sie ist.
        $result = RetiredPlanSessions::settle(collect([$oldPlan->id]), null);
        $this->assertSame(1 + 1, $result['kept']);
        $this->assertNotNull($clash->fresh());

        $result = RetiredPlanSessions::settle(collect([$oldPlan->id]), $plan);

        $this->assertNull($clash->fresh());
        $this->assertSame($plan->id, (int) $strength->fresh()->training_plan_id);
        $this->assertNotNull($real->fresh());
        $this->assertSame(1, $result['deleted']);
        $this->assertSame(1, $result['moved']);
    }

    public function test_a_running_goal_without_race_is_left_to_its_own_handover(): void
    {
        $user = $this->athlete();
        $open = Event::create(array_merge(['user_id' => $user->id, 'name' => 'Fit bleiben'],
            Event::openAttributes('maintain', null, true)));
        TrainingPlan::create(['user_id' => $user->id, 'event_id' => $open->id, 'sessions' => [], 'is_active' => true]);
        $race = $this->race($user, 'Rennen', '2027-04-11');

        $this->assertTrue(RetiredPlanSessions::plansReplacedBy($user->id, $race)->isEmpty());
    }

    public function test_ending_a_plan_takes_its_future_sessions_along_pinned_ones_too(): void
    {
        $user  = $this->athlete();
        $user->forceFill(['onboarding_completed_at' => now()])->save();
        $event = $this->race($user, 'Ziel', '2027-03-01');
        $plan  = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);

        $loose  = $this->planned($plan, '2026-11-02', 'easy_run');
        $pinned = $this->planned($plan, '2026-11-04', 'strength', ['pinned_at' => now()]);
        $done   = $this->planned($plan, '2026-10-28', 'easy_run', ['status' => 'completed']);

        $this->actingAs($user)->postJson(route('events.plan.cancel', $event->id))->assertOk();

        $this->assertFalse($plan->fresh()->is_active);
        $this->assertNull($loose->fresh());
        $this->assertNull($pinned->fresh());
        $this->assertNotNull($done->fresh());
    }
}
