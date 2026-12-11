<?php

namespace Tests\Feature;

use App\Models\CoachChange;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Coach\PlanChange;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 11.12.2026, Lea: der Coach änderte Einheiten eines abgeschalteten Plans
 * eines anderen Ziels (im Plan stand weiter das Alte), und „Rückgängig“
 * nach „Plan aktualisieren“ scheiterte am Fremdschlüssel (500).
 */
class CoachGhostSessionsTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-12-11';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::TODAY . ' 06:24:00');
        config(['services.openai.coach_tools' => 'v2']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Trail-Plan aktiv, daneben der abgeschaltete Plan eines früheren Ziels mit Einheiten am selben Wochenende. */
    private function lea(): array
    {
        $user = User::factory()->onboarded()->create();
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.6]);

        $old     = Event::create(['user_id' => $user->id, 'name' => 'Altes Ziel', 'event_date' => '2027-03-01', 'race_distance' => 'half_marathon', 'priority' => 'B']);
        $oldPlan = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $old->id, 'sessions' => [], 'is_active' => false]);
        $trail   = Event::create(['user_id' => $user->id, 'name' => 'Trail', 'event_date' => '2027-04-02', 'race_distance' => 'half_marathon', 'priority' => 'A']);
        $plan    = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $trail->id, 'sessions' => [], 'is_active' => true]);

        $ghost = TrainingSession::create([
            'user_id' => $user->id, 'training_plan_id' => $oldPlan->id, 'event_id' => $old->id,
            'planned_date' => '2026-12-12', 'type' => 'easy_run', 'title' => 'Ruhiger Grundlagenlauf',
            'intensity' => 'low', 'status' => 'planned', 'sort_order' => 0, 'duration_min' => 60, 'distance_km' => 10, 'description' => '',
        ]);
        $long = TrainingSession::create([
            'user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $trail->id,
            'planned_date' => '2026-12-12', 'type' => 'long_run', 'title' => 'Langer Lauf ganz ruhig',
            'intensity' => 'low', 'status' => 'planned', 'sort_order' => 0, 'duration_min' => 120, 'distance_km' => 20.4, 'description' => '',
        ]);

        return [$user->fresh(), $plan, $ghost, $long, $trail];
    }

    public function test_the_coach_cannot_reach_a_session_of_a_switched_off_plan(): void
    {
        [$user, , $ghost] = $this->lea();

        $result = app(PlanChange::class)->run($user, [['op' => 'remove', 'session_id' => $ghost->id]], 'apply');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('gibt es nicht', $result['rejected'][0]);
        $this->assertNotNull($ghost->fresh());
    }

    public function test_a_switched_off_plan_does_not_count_as_a_second_run_and_set_hits_the_real_session(): void
    {
        [$user, , $ghost, $long] = $this->lea();

        $result = app(PlanChange::class)->run($user, [
            ['op' => 'set', 'date' => '2026-12-12', 'sport' => 'run', 'type' => 'easy_run', 'workout' => 'locker', 'duration_min' => 55, 'title' => 'Kurzer lockerer Lauf'],
        ], 'apply');

        $this->assertTrue($result['ok'] ?? false, json_encode($result));
        $this->assertSame('easy_run', $long->fresh()->type);
        $this->assertSame('Ruhiger Grundlagenlauf', $ghost->fresh()->title);
    }

    public function test_undo_after_a_plan_rebuild_is_refused_instead_of_failing(): void
    {
        [$user, $plan, , $long, $trail] = $this->lea();

        $result = app(PlanChange::class)->run($user, [['op' => 'remove', 'session_id' => $long->id]], 'apply');
        $change = CoachChange::findOrFail($result['change_id']);
        $this->assertNull($change->undoBlocker());

        // „Plan aktualisieren“: der alte Plan geht, ein neuer schreibt den Tag neu.
        $plan->delete();
        $new = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $trail->id, 'sessions' => [], 'is_active' => true]);
        TrainingSession::create([
            'user_id' => $user->id, 'training_plan_id' => $new->id, 'event_id' => $trail->id,
            'planned_date' => '2026-12-12', 'type' => 'long_run', 'title' => 'Langer ruhiger Lauf',
            'intensity' => 'low', 'status' => 'planned', 'sort_order' => 0, 'duration_min' => 120, 'description' => '',
        ]);

        $change = $change->fresh();
        $this->assertStringContainsString('neu berechnet', (string) $change->undoBlocker());
        $this->assertFalse($change->undo());
        $this->assertSame(1, TrainingSession::where('user_id', $user->id)->whereDate('planned_date', '2026-12-12')->where('training_plan_id', $new->id)->count());

        $this->actingAs($user)->postJson("/api/coach/changes/{$change->id}/undo")->assertStatus(422);
    }
}
