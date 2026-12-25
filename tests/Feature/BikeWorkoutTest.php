<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Models\Workout;
use App\Services\Watch\AppleWorkoutWriter;
use App\Services\Bike\BikeWorkoutResolver;
use App\Services\Bike\ZwoWriter;
use App\Services\Garmin\GarminWorkoutBuilder;
use App\Services\Workouts\WorkoutTemplates;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Eigene Rad-Workouts, Paket 2 (Jan, 08.12.2026): % FTP mit Zonen oder
 * eigenem Bereich, Watt nur mit FTP, Trittfrequenz freiwillig, Einplanen
 * „zusätzlich“ vorausgewählt, „statt“ nur für einen lockeren Lauf.
 */
class BikeWorkoutTest extends TestCase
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
        RunnerProfile::create(['user_id' => $this->user->id, 'threshold_speed' => 4.35, 'ftp' => 250]);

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

    /** @return list<array<string, mixed>> */
    private function blocks(): array
    {
        return [
            ['type' => 'warmup', 'label' => 'Einfahren', 'duration_mode' => 'time', 'duration_sec' => 600, 'power_mode' => 'custom', 'power_low' => 50, 'power_high' => 65],
            ['type' => 'repeat', 'label' => 'Intervalle', 'repetitions' => 3, 'steps' => [
                ['type' => 'work', 'label' => 'Sweet Spot', 'duration_mode' => 'time', 'duration_sec' => 720, 'power_mode' => 'zone', 'power_zone' => 'sweetspot', 'cadence' => 90],
                ['type' => 'rest', 'label' => 'Pause', 'duration_mode' => 'time', 'duration_sec' => 300, 'power_mode' => 'zone', 'power_zone' => 'z1'],
            ]],
            ['type' => 'cooldown', 'label' => 'Ausfahren', 'duration_mode' => 'time', 'duration_sec' => 300, 'power_mode' => 'custom', 'power_low' => 65, 'power_high' => 45],
        ];
    }

    private function workout(array $attrs = []): Workout
    {
        return Workout::create($attrs + [
            'user_id' => $this->user->id, 'name' => 'Sweet Spot 3 × 12', 'type' => Workout::TYPE_BIKE,
            'blocks'  => $this->blocks(),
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

    public function test_a_bike_workout_is_stored_and_cleaned(): void
    {
        $blocks = $this->blocks();
        $blocks[0]['power_low'] = 5;          // unter 30 % → 30
        $blocks[1]['steps'][0]['cadence'] = 300; // über 140 → 140
        $blocks[] = ['type' => 'nonsense', 'duration_sec' => 60];

        $this->actingAs($this->user)->postJson(route('workouts.store'), [
            'name' => 'Sweet Spot', 'type' => 'bike', 'blocks' => $blocks,
        ])->assertSuccessful();

        $w = Workout::where('user_id', $this->user->id)->firstOrFail();
        $this->assertSame('bike', $w->type);
        $this->assertCount(3, $w->blocks);
        $this->assertSame(30, $w->blocks[0]['power_low']);
        $this->assertSame(140, $w->blocks[1]['steps'][0]['cadence']);
        $this->assertSame(66, (int) $w->estimated_duration_min);
    }

    public function test_a_block_marked_free_stays_free_through_saving_and_resolving(): void
    {
        $blocks = $this->blocks();
        $blocks[1]['steps'][0]['free'] = true;

        $this->actingAs($this->user)->postJson(route('workouts.store'), [
            'name' => 'Sprints', 'type' => 'bike', 'blocks' => $blocks,
        ])->assertSuccessful();

        $w = Workout::where('user_id', $this->user->id)->firstOrFail();
        $this->assertTrue($w->blocks[1]['steps'][0]['free']);
        $this->assertArrayNotHasKey('free', $w->blocks[1]['steps'][1]);

        $steps = app(BikeWorkoutResolver::class)->resolve($w, 250)['steps'];
        $this->assertTrue($steps[1]['free']);
        $this->assertArrayNotHasKey('free', $steps[2]);
    }

    public function test_a_bike_workout_without_valid_blocks_is_rejected(): void
    {
        $this->actingAs($this->user)->postJson(route('workouts.store'), [
            'name' => 'Leer', 'type' => 'bike', 'blocks' => [['type' => 'nonsense']],
        ])->assertStatus(422);
    }

    public function test_steps_carry_percent_watts_and_load(): void
    {
        $r = app(BikeWorkoutResolver::class)->resolve($this->workout(), 250);

        $this->assertSame(66, $r['duration_min']);
        $work = $r['steps'][1];
        $this->assertSame(3, $work['repetitions']);
        $this->assertEqualsWithDelta(0.88, $work['power_low'], 0.001);
        $this->assertEqualsWithDelta(0.93, $work['power_high'], 0.001);
        $this->assertSame('220–233 W', $work['watts']);
        $this->assertSame(90, $work['cadence']);
        $this->assertSame(4, $work['zone']);
        $this->assertGreaterThan(0.7, $r['if']);
        $this->assertLessThan(0.85, $r['if']);
        $this->assertGreaterThan(50, $r['tss']);

        // Ohne FTP nur Prozent.
        $this->assertNull(app(BikeWorkoutResolver::class)->resolve($this->workout(), null)['steps'][1]['watts']);
    }

    public function test_scheduled_bike_workout_becomes_a_virtual_ride_for_zwift_and_rouvy_not_the_watch(): void
    {
        $this->actingAs($this->user)->postJson(route('workouts.schedule', $this->workout()), ['date' => '2026-12-10'])
            ->assertSuccessful()->assertJson(['garmin' => false]);

        $s = TrainingSession::where('user_id', $this->user->id)->whereDate('planned_date', '2026-12-10')->firstOrFail();
        $this->assertSame('cross_training', $s->type);
        $this->assertSame('VirtualRide', $s->sport_type);
        $this->assertTrue($s->hasBikeSteps());
        $this->assertNotNull($s->workout_id);
        $this->assertNotNull($s->pinned_at);
        $this->assertFalse(AppleWorkoutWriter::supports($s));
        $this->assertFalse(GarminWorkoutBuilder::supports($s));
    }

    public function test_bike_replaces_only_an_easy_run_and_comes_additionally_by_default(): void
    {
        $w     = $this->workout();
        $easy  = $this->planned('2026-12-10');
        $long  = $this->planned('2026-12-13', 'long_run', ['title' => 'Lang']);

        $day = $this->actingAs($this->user)->getJson(route('workouts.day', ['date' => '2026-12-10', 'workout' => $w->id]))->json();
        $this->assertTrue($day['bike']);
        $this->assertNull($day['instead']);
        $this->assertTrue($day['sessions'][0]['replaceable']);

        $day = $this->actingAs($this->user)->getJson(route('workouts.day', ['date' => '2026-12-13', 'workout' => $w->id]))->json();
        $this->assertFalse($day['sessions'][0]['replaceable']);

        $this->actingAs($this->user)->postJson(route('workouts.schedule', $w), ['date' => '2026-12-13', 'instead' => $long->id])
            ->assertStatus(422);
        $this->assertSame('planned', $long->fresh()->status);
        $this->assertSame('long_run', $long->fresh()->type);

        $this->actingAs($this->user)->postJson(route('workouts.schedule', $w), ['date' => '2026-12-10', 'instead' => $easy->id])
            ->assertSuccessful();
        $this->assertSame(1, TrainingSession::where('user_id', $this->user->id)->whereDate('planned_date', '2026-12-10')->where('status', 'planned')->count());
        $this->assertSame('VirtualRide', TrainingSession::where('user_id', $this->user->id)->whereDate('planned_date', '2026-12-10')->where('status', 'planned')->value('sport_type'));
    }

    public function test_swap_on_today_hides_bike_unless_the_session_is_easy(): void
    {
        $this->workout();
        $tempo = $this->planned('2026-12-08', 'tempo_run', ['title' => 'Schwelle']);

        $data = $this->actingAs($this->user)->getJson(route('workouts.shared', ['session' => $tempo->id]))->json();
        $this->assertStringNotContainsString('Sweet Spot', json_encode($data['mine']));

        $tempo->update(['type' => 'easy_run']);
        $data = $this->actingAs($this->user)->getJson(route('workouts.shared', ['session' => $tempo->id]))->json();
        $this->assertStringContainsString('Sweet Spot', json_encode($data['mine']));
    }

    public function test_zwo_writes_cadence_and_alternating_blocks_in_turn(): void
    {
        $steps = [
            ['type' => 'work', 'duration_min' => 2, 'power_low' => 0.9, 'power_high' => 0.9, 'repetitions' => 2],
            ['type' => 'work', 'duration_min' => 1, 'power_low' => 1.06, 'power_high' => 1.06, 'repetitions' => 2],
            ['type' => 'rest', 'duration_min' => 1, 'power_low' => 0.5, 'power_high' => 0.5, 'repetitions' => 2],
            ['type' => 'work', 'duration_min' => 4, 'power_low' => 1.1, 'power_high' => 1.1, 'repetitions' => 3, 'cadence' => 95],
            ['type' => 'rest', 'duration_min' => 4, 'power_low' => 0.5, 'power_high' => 0.5, 'repetitions' => 3],
        ];
        $xml = app(ZwoWriter::class)->write('Test', '', $steps);

        // Over-Under im Wechsel: 0.9, 1.06, 0.5, 0.9, 1.06, 0.5
        preg_match_all('/Power="([\d.]+)"/', $xml, $m);
        $this->assertSame(['0.90', '1.06', '0.50', '0.90', '1.06', '0.50'], array_slice($m[1], 0, 6));
        $this->assertStringContainsString('<IntervalsT Repeat="3"', $xml);
        $this->assertStringContainsString('Cadence="95"', $xml);
    }

    public function test_a_new_ftp_updates_the_watts_but_keeps_the_workout(): void
    {
        $this->actingAs($this->user)->postJson(route('workouts.schedule', $this->workout()), ['date' => '2026-12-10'])->assertSuccessful();

        BikeWorkoutResolver::refreshWatts($this->user->fresh(), 300);

        $s = TrainingSession::where('user_id', $this->user->id)->whereDate('planned_date', '2026-12-10')->firstOrFail();
        $this->assertSame('264–279 W', $s->steps[1]['watts']);
        $this->assertNotNull($s->workout_id);
    }

    public function test_every_bike_template_survives_the_real_save(): void
    {
        foreach (WorkoutTemplates::cycling() as $t) {
            $this->actingAs($this->user)->postJson(route('workouts.store'), [
                'name' => $t['name'], 'type' => $t['type'], 'blocks' => $t['blocks'],
            ])->assertSuccessful();

            $w = Workout::where('user_id', $this->user->id)->where('name', $t['name'])->firstOrFail();
            $r = app(BikeWorkoutResolver::class)->resolve($w, 250);
            $this->assertNotEmpty($r['steps'], $t['key']);
            $this->assertGreaterThan(0, $r['tss'], $t['key']);
        }
        $this->assertCount(36, WorkoutTemplates::cycling());
        $this->assertCount(36, array_unique(array_column(WorkoutTemplates::cycling(), 'key')));
        $this->assertCount(36, array_unique(array_column(WorkoutTemplates::cycling(), 'name')));
    }

    public function test_the_builder_offers_bike_templates_and_the_ftp(): void
    {
        $this->actingAs($this->user)->get(route('workouts.create'))
            ->assertInertia(fn ($page) => $page
                ->component('Workouts/Builder')
                ->has('bikeTemplates', 36)
                ->has('bikeBlank', 2)
                ->where('ftp', 250)
                ->has('powerZones.sweetspot'));
    }
}
