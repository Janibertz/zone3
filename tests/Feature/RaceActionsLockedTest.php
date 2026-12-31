<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Models\Workout;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Ein Rennen tauscht man nicht gegen ein Workout und lässt es nur wegen
 * Krankheit oder Verletzung aus (Jan, 31.12.2026). Die Oberfläche blendet
 * die Knöpfe aus, der Server sperrt dieselben Wege.
 */
class RaceActionsLockedTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-31 09:00:00');
        CarbonImmutable::setTestNow('2026-12-31 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function race(): array
    {
        $user  = User::factory()->onboarded()->create();
        $event = Event::create(['user_id' => $user->id, 'name' => 'HM', 'event_date' => '2027-04-11', 'race_distance' => 'half_marathon', 'priority' => 'A']);
        $plan  = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);
        $race  = TrainingSession::create([
            'user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $event->id,
            'planned_date' => '2026-12-31', 'type' => 'race_prep', 'title' => 'Silvesterlauf', 'description' => '',
            'intensity' => 'high', 'status' => 'planned', 'distance_km' => 5, 'duration_min' => 28,
        ]);

        return [$user, $race];
    }

    public function test_a_race_is_not_skipped_without_illness(): void
    {
        [$user, $race] = $this->race();

        $this->actingAs($user)->patchJson(route('training-sessions.skip', $race), ['reason' => 'Keine Zeit'])->assertStatus(422);
        $this->assertSame('planned', $race->fresh()->status);
    }

    public function test_a_race_can_be_skipped_when_ill_or_injured(): void
    {
        foreach (['Krank', 'Verletzt'] as $reason) {
            [$user, $race] = $this->race();

            $this->actingAs($user)->patchJson(route('training-sessions.skip', $race), ['reason' => $reason])->assertOk();
            $this->assertSame('skipped', $race->fresh()->status);
        }
    }

    public function test_a_race_takes_no_workout(): void
    {
        [$user, $race] = $this->race();
        $workout = Workout::create(['user_id' => $user->id, 'name' => 'Schwelle', 'type' => 'run', 'blocks' => []]);

        $this->actingAs($user)->patchJson(route('training-sessions.apply-workout', $race), ['workout_id' => $workout->id])->assertStatus(422);
        $this->actingAs($user)->post(route('workouts.apply-to-session', [$race, $workout]));

        $this->assertSame('Silvesterlauf', $race->fresh()->title);
        $this->assertSame('race_prep', $race->fresh()->type);
    }
}
