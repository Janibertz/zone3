<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Coach\PlanChange;
use App\Services\Run\RunWorkouts;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Wählt der Coach einen Baustein eines anderen Typs (Yasso-800er auf dem
 * Tempo-Tag), wird die Einheit dieser Typ. Vorher baute SessionStructure
 * stillschweigend die Grundform des alten Typs (16.12.2026).
 */
class CoachCatalogTypeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-23 08:00:00');
        config(['services.openai.coach_tools' => 'v2']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_every_variant_has_one_type(): void
    {
        foreach (RunWorkouts::VARIANTS as $type => $variants) {
            foreach ($variants as $v) {
                $this->assertSame($type, RunWorkouts::typeOf($v), $v);
            }
        }
        $this->assertNull(RunWorkouts::typeOf('gibt_es_nicht'));
        $this->assertNull(RunWorkouts::typeOf(null));
    }

    public function test_a_variant_of_another_type_changes_the_session_type(): void
    {
        $user = User::factory()->onboarded()->create();
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.3]);
        $event = Event::create(['user_id' => $user->id, 'name' => 'Marathon', 'event_date' => '2027-04-25', 'race_distance' => 'marathon', 'priority' => 'A']);
        $plan  = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);
        $tempo = TrainingSession::create([
            'user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $event->id,
            'planned_date' => '2026-11-26', 'type' => 'tempo_run', 'title' => 'Schwelle',
            'intensity' => 'high', 'status' => 'planned', 'sort_order' => 0, 'duration_min' => 70, 'description' => '',
        ]);

        $result = app(PlanChange::class)->run($user->fresh(), [
            ['op' => 'set', 'session_id' => $tempo->id, 'sport' => 'run', 'workout' => 'yasso_800'],
        ], 'apply');

        $this->assertTrue($result['ok'], json_encode($result));
        $tempo->refresh();
        $this->assertSame('interval', $tempo->type);
        $this->assertSame('yasso_800', $tempo->workout_variant);
        $work = collect($tempo->steps)->where('type', 'work');
        $this->assertSame(10, (int) $work->first()['repetitions']);
        $this->assertSame(800, (int) $work->first()['distance_m']);
    }
}
