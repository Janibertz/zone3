<?php

namespace Tests\Feature;

use App\Jobs\RegeneratePlanJob;
use App\Models\Activity;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\PeriodizationService;
use App\Services\Plan\ManualReplan;
use App\Services\PlanContextBuilder;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Die Stufe der Wochenkurve (Jan, 02.01.2027): Vorsichtig 5, Normal 8,
 * Mutig 10 % je Belastungswoche, je Rennen gespeichert, nur in der Vorschau.
 * Normal ist genau der Stand von vorher.
 */
class VolumeStepTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY    = '2027-01-04';   // ein Montag
    private const RACE_DAY = '2027-05-02';

    private int $seq = 1;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::TODAY.' 10:00');
        CarbonImmutable::setTestNow(self::TODAY.' 10:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function athlete(bool $preview = true): User
    {
        $user = User::factory()->onboarded()->create();
        $user->forceFill(['preview_enabled' => $preview])->save();

        $days = [];
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
            $days[$day] = ['available' => true, 'duration_min' => 120];
        }
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 5.0, 'weekly_availability' => $days]);

        // Sechs Wochen mit je 30 km.
        for ($w = 6; $w >= 1; $w--) {
            foreach ([8, 10, 12] as $i => $km) {
                $date = CarbonImmutable::parse(self::TODAY)->subWeeks($w)->addDays($i * 2)->toDateString();
                Activity::create([
                    'user_id' => $user->id, 'strava_id' => $this->seq++, 'name' => 'Lauf', 'type' => 'Run',
                    'distance' => $km * 1000, 'moving_time' => $km * 330, 'elapsed_time' => $km * 330,
                    'start_date' => "{$date} 07:00:00",
                ]);
            }
        }

        return $user->fresh();
    }

    private function race(User $user, array $extra = []): Event
    {
        return Event::create(array_merge([
            'user_id' => $user->id, 'name' => 'Halbmarathon Hannover', 'event_date' => self::RACE_DAY,
            'race_distance' => 'half_marathon', 'priority' => 'A',
            'target_time_hours' => 1, 'target_time_minutes' => 45,
            'plan_start_date' => self::TODAY,
        ], $extra));
    }

    /** @return list<float> Deckel der ersten drei Wochen aus dem echten Gerüst */
    private function budgets(User $user, Event $event): array
    {
        $skeleton = app(PlanContextBuilder::class)
            ->build($user, $event->fresh(), [], CarbonImmutable::parse(self::TODAY)->addDays(20), persist: false)
            ->skeleton;

        return array_values($skeleton['budgets']);
    }

    public function test_bold_grows_the_second_load_week_by_ten_percent(): void
    {
        $user = $this->athlete();
        $b    = $this->budgets($user, $this->race($user, ['volume_step' => 'bold']));

        $this->assertCount(3, $b);
        $this->assertEqualsWithDelta(1.10, $b[1] / $b[0], 0.0001);
        $this->assertEqualsWithDelta(1.21, $b[2] / $b[0], 0.0001);
    }

    public function test_careful_grows_by_five_percent(): void
    {
        $user = $this->athlete();
        $b    = $this->budgets($user, $this->race($user, ['volume_step' => 'careful']));

        $this->assertEqualsWithDelta(1.05, $b[1] / $b[0], 0.0001);
    }

    public function test_without_preview_the_step_does_nothing(): void
    {
        $user = $this->athlete(preview: false);
        $b    = $this->budgets($user, $this->race($user, ['volume_step' => 'bold']));

        $this->assertEqualsWithDelta(1.08, $b[1] / $b[0], 0.0001);
    }

    public function test_normal_with_preview_is_exactly_todays_plan(): void
    {
        $with    = $this->athlete();
        $without = $this->athlete(preview: false);

        $this->assertSame(
            $this->budgets($without, $this->race($without)),
            $this->budgets($with, $this->race($with, ['volume_step' => 'normal'])),
        );
        $this->assertSame(8.0, PeriodizationService::progressionPct($this->race($with)));
    }

    public function test_the_next_week_ceiling_in_the_volume_follows_the_step(): void
    {
        $user   = $this->athlete();
        $normal = app(PlanContextBuilder::class)->volumeFor($user, $this->race($user), step: 'normal');
        $bold   = app(PlanContextBuilder::class)->volumeFor($user, $this->race($user), step: 'bold');

        $this->assertEqualsWithDelta(1.10 / 1.08, $bold['next_week_max'] / $normal['next_week_max'], 0.01);
    }

    public function test_triathlon_and_fit_bleiben_are_untouched(): void
    {
        $user = $this->athlete();

        $tri = $this->race($user, ['sport' => 'triathlon', 'race_distance' => 'tri_olympic', 'volume_step' => 'bold']);
        $this->assertSame(8.0, PeriodizationService::progressionPct($tri));

        $open = $this->race($user, ['goal_type' => 'open', 'open_focus' => 'maintain', 'volume_step' => 'bold']);
        $this->assertSame(0.0, PeriodizationService::progressionPct($open));
    }

    public function test_a_week_built_on_another_step_is_rewritten_from_next_monday(): void
    {
        $user  = $this->athlete();
        $event = $this->race($user, ['volume_step' => 'bold']);
        $plan  = $this->activePlan($event);

        $context  = app(PlanContextBuilder::class)->build($user, $event->fresh(), [], CarbonImmutable::parse('2027-01-17'), persist: false);
        $skeleton = $context->skeleton;
        foreach ($skeleton['days'] as $date => $day) {
            $types = (! $day['available'] || ! empty($day['rest'])) ? ['rest'] : array_column($day['slots'] ?? [], 'type');
            foreach ($types as $i => $type) {
                TrainingSession::create([
                    'user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $event->id,
                    'planned_date' => $date, 'type' => $type, 'title' => "Original {$type}", 'description' => 'x',
                    'distance_km' => $type === 'rest' ? null : ($day['slots'][$i]['target_km'] ?? null),
                    'intensity' => 'low', 'status' => 'planned',
                ]);
            }
        }
        $sessions = TrainingSession::where('training_plan_id', $plan->id)->get();

        $this->assertSame('bold', $context->volumeMark());
        $split = app(\App\Services\PlanDeltaService::class)->split($skeleton, $sessions, null, 'bold', '2027-01-11');
        $this->assertNotEmpty($split['stale']);
        foreach ($split['stale'] as $date) {
            $this->assertGreaterThanOrEqual('2027-01-11', $date, 'die laufende Woche bleibt');
        }

        // Dieselbe Stufe: nichts wird deswegen neu geschrieben — das Ergebnis
        // ist dasselbe wie ganz ohne Blick auf die Stufe.
        TrainingSession::where('training_plan_id', $plan->id)->update(['volume_step' => 'bold']);
        $fresh   = TrainingSession::where('training_plan_id', $plan->id)->get();
        $same    = app(\App\Services\PlanDeltaService::class)->split($skeleton, $fresh, null, 'bold', '2027-01-11');
        $ignored = app(\App\Services\PlanDeltaService::class)->split($skeleton, $fresh);
        $this->assertSame($ignored['stale'], $same['stale']);
        $this->assertLessThan(count($split['stale']), count($same['stale']));
    }

    public function test_normal_marks_nothing(): void
    {
        $user = $this->athlete();
        $this->assertNull(PeriodizationService::volumeMark($this->race($user)));
        $this->assertNull(PeriodizationService::volumeMark($this->race($user, ['volume_step' => 'normal'])));
        $this->assertSame('careful', PeriodizationService::volumeMark($this->race($user, ['volume_step' => 'careful'])));
        $noPreview = $this->athlete(preview: false);
        $this->assertNull(PeriodizationService::volumeMark($this->race($noPreview, ['volume_step' => 'bold'])));
    }

    // ── Route ────────────────────────────────────────────────────────────────

    private function activePlan(Event $event): TrainingPlan
    {
        $plan = TrainingPlan::create(['user_id' => $event->user_id, 'event_id' => $event->id, 'sessions' => []]);
        $plan->forceFill(['is_active' => true])->save();

        return $plan;
    }

    private function plannedSession(TrainingPlan $plan, string $date): void
    {
        TrainingSession::create([
            'user_id' => $plan->user_id, 'training_plan_id' => $plan->id, 'event_id' => $plan->event_id,
            'planned_date' => $date, 'type' => 'easy_run', 'title' => 'Locker', 'intensity' => 'low',
            'status' => 'planned',
        ]);
    }

    public function test_the_route_refuses_without_preview_and_for_an_open_goal(): void
    {
        Queue::fake();

        $user  = $this->athlete(preview: false);
        $event = $this->race($user);
        $this->activePlan($event);
        $this->actingAs($user)->patchJson(route('events.volume-step', $event), ['step' => 'bold'])->assertStatus(422);
        $this->assertNull($event->fresh()->volume_step);

        $user  = $this->athlete();
        $open  = $this->race($user, ['goal_type' => 'open', 'open_focus' => 'speed']);
        $this->activePlan($open);
        $this->actingAs($user)->patchJson(route('events.volume-step', $open), ['step' => 'bold'])->assertStatus(422);

        $other = $this->race($this->athlete());
        $this->actingAs($user)->patchJson(route('events.volume-step', $other), ['step' => 'bold'])->assertForbidden();

        Queue::assertNothingPushed();
    }

    public function test_a_written_next_week_is_recalculated_alone_and_counts(): void
    {
        Queue::fake();

        $user  = $this->athlete();
        $event = $this->race($user);
        $plan  = $this->activePlan($event);
        $this->plannedSession($plan, '2027-01-12');

        $this->actingAs($user)->patchJson(route('events.volume-step', $event), ['step' => 'bold'])
            ->assertOk()->assertJson(['step' => 'bold', 'replanning' => true]);

        $this->assertSame('bold', $event->fresh()->volume_step);
        Queue::assertPushed(RegeneratePlanJob::class, fn ($job) => $job->userId === $user->id
            && $job->reason === RegeneratePlanJob::REASON_VOLUME_STEP
            && $job->week === '2027-01-11');
    }

    public function test_an_unwritten_next_week_waits_for_sunday(): void
    {
        Queue::fake();

        $user  = $this->athlete();
        $event = $this->race($user);
        $this->activePlan($event);

        $this->actingAs($user)->patchJson(route('events.volume-step', $event), ['step' => 'careful'])
            ->assertOk()->assertJson(['replanning' => false, 'planned_on' => '2027-01-10']);

        $this->assertSame('careful', $event->fresh()->volume_step);
        Queue::assertNothingPushed();
    }

    public function test_after_three_recalculations_the_step_still_applies_from_sunday(): void
    {
        Queue::fake();

        $user  = $this->athlete();
        $event = $this->race($user);
        $plan  = $this->activePlan($event);
        $this->plannedSession($plan, '2027-01-12');
        for ($i = 0; $i < ManualReplan::LIMIT; $i++) {
            ManualReplan::count($user->id);
        }

        $this->actingAs($user)->patchJson(route('events.volume-step', $event), ['step' => 'bold'])
            ->assertOk()->assertJson(['replanning' => false, 'limit' => ManualReplan::LIMIT_MESSAGE]);

        $this->assertSame('bold', $event->fresh()->volume_step);
        Queue::assertNothingPushed();
    }

    public function test_a_new_step_has_its_own_line_in_the_history(): void
    {
        $this->assertSame('Nach deiner neuen Stufe', (new \App\Models\PlanRevision(['triggered_by' => 'volume_step']))->triggerLabel());
    }

}
