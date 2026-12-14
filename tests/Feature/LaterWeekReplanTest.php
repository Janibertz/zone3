<?php

namespace Tests\Feature;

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
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Jan, 14.12.2026: Weihnachten unter „Spätere Wochen“ gesperrt, im Plan
 * standen am 25. und 26.12. weiter Läufe. Eine Woche, die schon im Plan
 * steht, rechnet nach dem Speichern sofort neu — nur sie. Eine Woche, die
 * noch nicht geplant ist, entsteht weiter am Sonntag davor.
 */
class LaterWeekReplanTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Event $event;
    private TrainingPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        // Ein Montag: das gewöhnliche Fenster reicht bis Sonntag, 20.12.
        Carbon::setTestNow('2026-12-14 10:00');
        CarbonImmutable::setTestNow('2026-12-14 10:00');

        $this->user = User::factory()->onboarded()->create();

        $days = [];
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
            $days[$day] = ['available' => true, 'duration_min' => 90];
        }
        RunnerProfile::create(['user_id' => $this->user->id, 'threshold_speed' => 5.0, 'weekly_availability' => $days]);

        $this->event = Event::create([
            'user_id' => $this->user->id, 'name' => 'Zielrennen', 'event_date' => '2027-04-11',
            'race_distance' => 'half_marathon', 'priority' => 'A',
            'target_time_hours' => 1, 'target_time_minutes' => 45,
            'plan_start_date' => '2026-11-30',
        ]);

        $this->plan = TrainingPlan::create(['user_id' => $this->user->id, 'event_id' => $this->event->id, 'sessions' => []]);
        $this->plan->forceFill(['is_active' => true])->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** Bis 27.12. mit genau dem füllen, was das Gerüst ohne Ausnahmen vorsieht. */
    private function fillThrough(string $through): void
    {
        $skeleton = app(PlanContextBuilder::class)
            ->build($this->user->fresh(), $this->event, [], CarbonImmutable::parse($through))->skeleton;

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
                    // Absichtlich auch erhaltene Tage: der Lauf darf außerhalb
                    // der Woche trotzdem nichts anlegen.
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
        $this->mock(WebPushService::class, fn ($m) => $m->shouldReceive('sendToUser')->never());
    }

    private function runWeek(string $monday): void
    {
        (new RegeneratePlanJob($this->user->id, RegeneratePlanJob::REASON_AVAILABILITY, $monday))->handle(
            app(TrainingPlanGenerator::class), app(WebPushService::class), app(PlanContextBuilder::class),
        );
    }

    private function christmas(): array
    {
        return [
            ['date' => '2026-12-25', 'available' => false],
            ['date' => '2026-12-26', 'available' => false],
        ];
    }

    private function onDay(string $date)
    {
        return TrainingSession::where('user_id', $this->user->id)->whereDate('planned_date', $date)->get();
    }

    // ── Speichern ────────────────────────────────────────────────────────

    public function test_a_planned_week_starts_a_run_for_that_week(): void
    {
        Queue::fake();
        $this->fillThrough('2026-12-27');

        $this->actingAs($this->user)->postJson(route('week-availability.store'), [
            'week' => '2026-12-21', 'days' => $this->christmas(),
        ])->assertOk()->assertJson(['replanning' => true, 'planned_on' => null]);

        Queue::assertPushed(RegeneratePlanJob::class, fn ($job) => $job->week === '2026-12-21'
            && $job->reason === RegeneratePlanJob::REASON_AVAILABILITY);
        // Keine Vormerkung für den ganzen Plan, aber die Planseite zeigt den Lauf.
        $this->assertFalse((bool) $this->plan->refresh()->needs_plan_update);
        $this->assertTrue(RegeneratePlanJob::isUpdating($this->user->id));
    }

    public function test_a_week_not_yet_planned_waits_for_its_sunday(): void
    {
        Queue::fake();
        $this->fillThrough('2026-12-20');

        $this->actingAs($this->user)->postJson(route('week-availability.store'), [
            'week' => '2026-12-21', 'days' => $this->christmas(),
        ])->assertOk()->assertJson(['replanning' => false, 'planned_on' => '2026-12-20']);

        Queue::assertNothingPushed();
    }

    // ── Der Lauf ─────────────────────────────────────────────────────────

    public function test_only_the_week_is_rewritten(): void
    {
        $this->fillThrough('2026-12-27');
        $this->plan->update(['availability_overrides' => [
            '2026-12-25' => ['available' => false, 'duration_min' => 0],
            '2026-12-26' => ['available' => false, 'duration_min' => 0],
        ]]);
        $before = TrainingSession::where('user_id', $this->user->id)
            ->whereDate('planned_date', '<=', '2026-12-20')->orderBy('id')->get(['id', 'title'])->toArray();
        $calls = 0;
        $this->fakeGenerator($calls);

        $this->runWeek('2026-12-21');

        $this->assertSame(1, $calls);
        $this->assertSame(['rest'], $this->onDay('2026-12-25')->pluck('type')->all());
        $this->assertSame(['rest'], $this->onDay('2026-12-26')->pluck('type')->all());
        // Die laufende Woche bleibt Zeile für Zeile, wie sie war.
        $this->assertSame($before, TrainingSession::where('user_id', $this->user->id)
            ->whereDate('planned_date', '<=', '2026-12-20')->orderBy('id')->get(['id', 'title'])->toArray());
        // Nichts hinter der Woche.
        $this->assertFalse(TrainingSession::where('user_id', $this->user->id)->whereDate('planned_date', '>', '2026-12-27')->exists());
        // Die Ausnahmen ziehen in den neuen Plan, die Vormerkung bleibt aus.
        $active = TrainingPlan::where('user_id', $this->user->id)->where('is_active', true)->first();
        $this->assertFalse($active->availability_overrides['2026-12-25']['available']);
        $this->assertFalse((bool) $active->needs_plan_update);
        $this->assertSame(0, ManualReplan::used($this->user->id));
    }

    public function test_a_week_that_fits_costs_nothing(): void
    {
        $this->fillThrough('2026-12-27');
        $calls = 0;
        $this->fakeGenerator($calls);

        $this->runWeek('2026-12-21');

        $this->assertSame(0, $calls);
        $this->assertSame('unchanged', RegeneratePlanJob::outcome($this->user->id));
    }

    public function test_an_other_request_stays_marked(): void
    {
        $this->fillThrough('2026-12-27');
        $this->plan->update(['needs_plan_update' => true, 'availability_overrides' => [
            '2026-12-25' => ['available' => false, 'duration_min' => 0],
        ]]);
        $this->fakeGenerator();

        $this->runWeek('2026-12-21');

        $active = TrainingPlan::where('user_id', $this->user->id)->where('is_active', true)->first();
        $this->assertTrue((bool) $active->needs_plan_update);
    }
}
