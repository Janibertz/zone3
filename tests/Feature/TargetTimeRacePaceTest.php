<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Plan\ManualReplan;
use App\Services\PlanContextBuilder;
use App\Services\Run\PaceKeys;
use App\Services\Run\PaceRefresh;
use App\Services\Run\RunWorkouts;
use App\Services\TrainingPaceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Eine neue Zielzeit zieht das Renntempo der geplanten Läufe nach, ohne
 * Modell und ohne Neubau (Jan, 08.12.2026).
 */
class TargetTimeRacePaceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Event $event;
    private TrainingPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-08 10:00');

        $this->user = User::factory()->onboarded()->create();
        RunnerProfile::create(['user_id' => $this->user->id, 'threshold_speed' => 5.0]);

        $this->event = Event::create([
            'user_id' => $this->user->id, 'name' => 'Zielrennen', 'event_date' => '2027-02-07',
            'race_distance' => 'half_marathon', 'priority' => 'A',
            'target_time_hours' => 1, 'target_time_minutes' => 40,
        ]);

        $this->plan = TrainingPlan::create(['user_id' => $this->user->id, 'event_id' => $this->event->id, 'sessions' => []]);
        $this->plan->forceFill(['is_active' => true])->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function table(): array
    {
        $profile = RunnerProfile::where('user_id', $this->user->id)->first();

        return app(TrainingPaceService::class)->forEvent($this->event->fresh(), $profile->vdotInfo()['value']);
    }

    /** Ein langer Lauf mit Renntempo, gebaut wie im Plan. */
    private function longRun(string $date, ?TrainingPlan $plan = null, string $status = 'planned'): TrainingSession
    {
        $table = $this->table();
        $built = app(RunWorkouts::class)->forSlot(
            ['type' => 'long_run', 'date' => $date, 'distance_km' => 16, 'workout' => 'lang_renntempo'],
            ['type' => 'long_run', 'race_km' => 4, 'race_pace' => PlanContextBuilder::racePaceOn($this->event, $date, $table)],
            $table,
        );

        return TrainingSession::create([
            'user_id' => $this->user->id, 'training_plan_id' => ($plan ?? $this->plan)->id, 'event_id' => $this->event->id,
            'planned_date' => $date, 'type' => 'long_run', 'title' => 'Langer Lauf', 'workout_variant' => $built['workout'],
            'steps' => $built['steps'], 'duration_min' => $built['duration_min'], 'distance_km' => $built['distance_km'],
            'pace_target' => $built['pace_target'], 'intensity' => 'medium', 'status' => $status,
        ]);
    }

    private static function step(TrainingSession $s, string $key): ?array
    {
        foreach ($s->fresh()->steps as $step) {
            if (($step['pace_key'] ?? null) === $key) {
                return $step;
            }
        }

        return null;
    }

    public function test_the_ramp_keeps_a_race_key(): void
    {
        $this->assertNotNull(PlanContextBuilder::racePaceOn($this->event, '2026-12-13', $this->table()), 'Form langsamer als das Ziel: es gibt eine Rampe');

        $session = $this->longRun('2026-12-13');

        $this->assertNotNull(self::step($session, PaceKeys::RACE));
        $this->assertNull(self::step($session, 'target_pace'));
    }

    public function test_a_new_target_moves_only_the_race_pace_without_a_model(): void
    {
        Queue::fake();
        $session = $this->longRun('2026-12-13');
        $easy    = self::step($session, 'long');
        $before  = self::step($session, PaceKeys::RACE);

        $this->actingAs($this->user)->patch(route('events.update', $this->event), [
            'name' => 'Zielrennen', 'event_date' => '2027-02-07', 'race_distance' => 'half_marathon',
            'priority' => 'A', 'target_time_hours' => 1, 'target_time_minutes' => 35,
        ])->assertRedirect();

        $after = self::step($session, PaceKeys::RACE);
        $this->assertSame(PlanContextBuilder::racePaceOn($this->event->fresh(), '2026-12-13', $this->table()), $after['pace_target']);
        $this->assertNotSame($before['pace_target'], $after['pace_target']);
        $this->assertSame($before['distance_m'], $after['distance_m']);
        $this->assertSame($easy, self::step($session, 'long'), 'Der lockere Teil bleibt');

        Queue::assertNothingPushed();
        Http::assertNothingSent();
        $this->assertSame(0, ManualReplan::used($this->user->id));
    }

    public function test_a_target_slower_than_the_form_uses_the_target_itself(): void
    {
        $session = $this->longRun('2026-12-13');

        $this->event->update(['target_time_hours' => 2, 'target_time_minutes' => 15]);

        $step = self::step($session, 'target_pace');
        $this->assertNotNull($step);
        $this->assertNull(self::step($session, PaceKeys::RACE));
        $this->assertSame($this->table()['target_pace'], $step['pace_target']);

        // Und zurück: wieder ein schnelleres Ziel, wieder die Rampe.
        $this->event->update(['target_time_hours' => 1, 'target_time_minutes' => 40]);
        $this->assertNotNull(self::step($session, PaceKeys::RACE));
    }

    public function test_past_done_and_other_plans_stay(): void
    {
        $old = TrainingPlan::create(['user_id' => $this->user->id, 'event_id' => $this->event->id, 'sessions' => []]);
        $old->forceFill(['is_active' => false])->save();

        $past     = $this->longRun('2026-12-06');
        $done     = $this->longRun('2026-12-13', status: 'completed');
        $inactive = $this->longRun('2026-12-20', $old);

        $snapshot = fn () => [$past->fresh()->steps, $done->fresh()->steps, $inactive->fresh()->steps];
        $before   = $snapshot();

        $this->event->update(['target_time_minutes' => 35]);

        $this->assertSame($before, $snapshot());
    }

    public function test_a_new_threshold_leaves_the_ramp_alone(): void
    {
        $session = $this->longRun('2026-12-13');
        $before  = self::step($session, PaceKeys::RACE);

        $s = $session->fresh();
        $s->setRelation('user', $this->user->fresh());
        RunnerProfile::where('user_id', $this->user->id)->update(['threshold_speed' => 4.7]);
        $s->user->load('runnerProfile');
        app(PaceRefresh::class)->repace($s);

        $race = collect($s->steps)->firstWhere('pace_key', PaceKeys::RACE);
        $this->assertSame($before['pace_target'], $race['pace_target']);
    }
}
