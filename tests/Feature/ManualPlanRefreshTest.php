<?php

namespace Tests\Feature;

use App\Jobs\GenerateEventTrainingPlanJob;
use App\Jobs\RegeneratePlanJob;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\AI\TrainingPlanGenerator;
use App\Services\Plan\ManualReplan;
use App\Services\PlanContext;
use App\Services\PlanContextBuilder;
use App\Services\WebPushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * „Plan aktualisieren“ von Hand (Jan, 08.12.2026): bei laufendem Plan nur
 * die Tage neu, die nicht mehr passen — passt alles, kein Modellaufruf. Und
 * höchstens drei Neuberechnungen mit Modell am Tag, Admins ausgenommen.
 */
class ManualPlanRefreshTest extends TestCase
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

        $days = [];
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
            $days[$day] = ['available' => true, 'duration_min' => 90];
        }
        RunnerProfile::create(['user_id' => $this->user->id, 'threshold_speed' => 5.0, 'weekly_availability' => $days]);

        $this->event = Event::create([
            'user_id' => $this->user->id, 'name' => 'Zielrennen', 'event_date' => '2027-02-07',
            'race_distance' => 'half_marathon', 'priority' => 'A',
            'target_time_hours' => 1, 'target_time_minutes' => 45,
        ]);

        $this->plan = TrainingPlan::create(['user_id' => $this->user->id, 'event_id' => $this->event->id, 'sessions' => []]);
        $this->plan->forceFill(['is_active' => true])->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Den Plan mit genau dem füllen, was das Gerüst vorsieht. */
    private function fillFromSkeleton(): array
    {
        $skeleton = app(PlanContextBuilder::class)->build($this->user->fresh(), $this->event)->skeleton;

        foreach ($skeleton['days'] as $date => $day) {
            $types = (! $day['available'] || ! empty($day['rest'])) ? ['rest'] : array_column($day['slots'] ?? [], 'type');
            foreach ($types as $i => $type) {
                TrainingSession::create([
                    'user_id' => $this->user->id, 'training_plan_id' => $this->plan->id, 'event_id' => $this->event->id,
                    'planned_date' => $date, 'type' => $type, 'title' => "Original {$type}",
                    'description' => 'Ursprünglicher Inhalt',
                    'distance_km' => $type === 'rest' ? null : ($day['slots'][$i]['target_km'] ?? null),
                    'intensity' => $type === 'rest' ? 'rest' : 'medium', 'status' => 'planned',
                ]);
            }
        }

        return $skeleton;
    }

    private function fakeGenerator(int &$calls = 0): void
    {
        $this->mock(TrainingPlanGenerator::class, function ($m) use (&$calls) {
            $m->shouldReceive('withCoach')->andReturnSelf();
            $m->shouldReceive('forUser')->andReturnSelf();
            $m->shouldReceive('generateEventTrainingPlan')->andReturnUsing(function (PlanContext $c) use (&$calls) {
                $calls++;
                $out = [];
                foreach ($c->skeleton['days'] as $date => $day) {
                    if ($day['finalized'] || ! empty($day['kept'])) {
                        continue;
                    }
                    $types = ($day['available'] && empty($day['rest']) && ! empty($day['slots']))
                        ? array_column($day['slots'], 'type') : ['rest'];
                    foreach ($types as $type) {
                        $rest = $type === 'rest';
                        $out[] = [
                            'date' => $date, 'type' => $type, 'title' => 'NEU', 'description' => 'vom Modell',
                            'distance_km' => $rest ? 0 : ($day['slots'][0]['target_km'] ?? 6),
                            'duration_min' => $rest ? 0 : 35, 'pace_target' => $rest ? null : '6:00',
                            'zone' => $rest ? null : 2, 'intensity' => $rest ? 'rest' : 'low',
                        ];
                    }
                }

                return $out;
            });
        });
        $this->mock(WebPushService::class, fn ($m) => $m->shouldReceive('sendToUser')->andReturnNull());
    }

    private function runManual(): void
    {
        (new RegeneratePlanJob($this->user->id, RegeneratePlanJob::REASON_MANUAL))->handle(
            app(TrainingPlanGenerator::class), app(WebPushService::class), app(PlanContextBuilder::class),
        );
    }

    // ── Welcher Weg ──────────────────────────────────────────────────────

    public function test_the_button_on_a_running_plan_starts_a_partial_run(): void
    {
        Queue::fake();

        $this->actingAs($this->user)->postJson(route('events.plan.generate', $this->event))
            ->assertOk()->assertJson(['generating' => true, 'mode' => 'refresh']);

        Queue::assertPushed(RegeneratePlanJob::class);
        Queue::assertNotPushed(GenerateEventTrainingPlanJob::class);
        $this->assertTrue((bool) $this->plan->refresh()->needs_plan_update);
        $this->assertFalse((bool) $this->event->refresh()->plan_generating);
    }

    public function test_a_new_plan_is_still_built_in_full(): void
    {
        Queue::fake();
        $this->plan->forceFill(['is_active' => false])->save();

        $this->actingAs($this->user)->postJson(route('events.plan.generate', $this->event))->assertOk();

        Queue::assertPushed(GenerateEventTrainingPlanJob::class);
        Queue::assertNotPushed(RegeneratePlanJob::class);
    }

    // ── Was ein Lauf kostet ──────────────────────────────────────────────

    public function test_a_plan_that_fits_costs_nothing_and_says_so(): void
    {
        $this->fillFromSkeleton();
        $this->plan->update(['needs_plan_update' => true]);
        $calls = 0;
        $this->fakeGenerator($calls);

        $this->runManual();

        $this->assertSame(0, $calls);
        $this->assertSame(0, ManualReplan::used($this->user->id));
        $this->actingAs($this->user)->getJson(route('events.plan.generate-status', $this->event))
            ->assertJson(['status' => 'ready', 'outcome' => 'unchanged']);
    }

    public function test_a_changed_day_counts_once(): void
    {
        $skeleton = $this->fillFromSkeleton();
        $gap = collect($skeleton['days'])->filter(fn ($d) => $d['available'] && ! empty($d['slots']))->keys()->first();
        TrainingSession::where('user_id', $this->user->id)->whereDate('planned_date', $gap)->delete();
        $this->plan->update(['needs_plan_update' => true]);
        $calls = 0;
        $this->fakeGenerator($calls);

        $this->runManual();

        $this->assertSame(1, $calls);
        $this->assertSame(1, ManualReplan::used($this->user->id));
        $this->assertSame(1, TrainingSession::where('user_id', $this->user->id)->where('title', 'NEU')->count());
        $this->actingAs($this->user)->getJson(route('events.plan.generate-status', $this->event))
            ->assertJson(['status' => 'ready', 'outcome' => 'changed']);
    }

    public function test_an_automatic_run_does_not_count(): void
    {
        $skeleton = $this->fillFromSkeleton();
        $gap = collect($skeleton['days'])->filter(fn ($d) => $d['available'] && ! empty($d['slots']))->keys()->first();
        TrainingSession::where('user_id', $this->user->id)->whereDate('planned_date', $gap)->delete();
        $this->plan->update(['needs_plan_update' => true]);
        $this->fakeGenerator();

        (new RegeneratePlanJob($this->user->id, RegeneratePlanJob::REASON_WEEKLY))->handle(
            app(TrainingPlanGenerator::class), app(WebPushService::class), app(PlanContextBuilder::class),
        );

        $this->assertSame(0, ManualReplan::used($this->user->id));
    }

    public function test_the_page_waits_while_the_run_is_going(): void
    {
        Queue::fake();
        RegeneratePlanJob::request($this->user->id, RegeneratePlanJob::REASON_MANUAL);

        $this->actingAs($this->user)->getJson(route('events.plan.generate-status', $this->event))
            ->assertJson(['status' => 'generating']);
    }

    // ── Drei am Tag ──────────────────────────────────────────────────────

    private function useUp(int $userId): void
    {
        foreach (range(1, ManualReplan::LIMIT) as $_) {
            ManualReplan::count($userId);
        }
    }

    public function test_the_fourth_run_waits_until_tomorrow(): void
    {
        Queue::fake();
        $this->useUp($this->user->id);

        $this->actingAs($this->user)->postJson(route('events.plan.generate', $this->event))
            ->assertStatus(429)->assertJson(['limit' => true, 'error' => ManualReplan::LIMIT_MESSAGE]);
        Queue::assertNothingPushed();

        $this->actingAs($this->user)->get(route('events.plan.show', $this->event))
            ->assertInertia(fn ($page) => $page->where('plan.manual_left', 0));

        Carbon::setTestNow('2026-12-09 06:00');
        $this->actingAs($this->user)->postJson(route('events.plan.generate', $this->event))->assertOk();
        Queue::assertPushed(RegeneratePlanJob::class);
    }

    public function test_an_admin_has_no_limit(): void
    {
        Queue::fake();
        $this->user->forceFill(['is_admin' => true])->save();
        $this->useUp($this->user->id);

        $this->actingAs($this->user)->postJson(route('events.plan.generate', $this->event))->assertOk();
        Queue::assertPushed(RegeneratePlanJob::class);

        $this->actingAs($this->user)->get(route('events.plan.show', $this->event))
            ->assertInertia(fn ($page) => $page->where('plan.manual_left', null));
    }

    public function test_a_second_press_while_running_starts_nothing_new(): void
    {
        Queue::fake();
        $this->actingAs($this->user)->postJson(route('events.plan.generate', $this->event))->assertOk();
        $this->actingAs($this->user)->postJson(route('events.plan.generate', $this->event))->assertOk()
            ->assertJson(['mode' => 'refresh']);

        Queue::assertPushed(RegeneratePlanJob::class, 1);
    }
}
