<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Models\Workout;
use App\Services\Coros\CorosWorkoutBuilder;
use App\Services\Garmin\GarminSwimBuilder;
use App\Services\Garmin\GarminWorkoutBuilder;
use App\Services\Suunto\SuuntoGuideBuilder;
use App\Services\Swim\SwimWorkoutResolver;
use App\Services\Watch\AppleWorkoutWriter;
use App\Services\Workouts\WorkoutTemplates;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Eigene Schwimm-Workouts, Paket 4 (Jan, 08.12.2026): Meter, Lage/Art/Material
 * je Abschnitt, Tempo-Stufen aus dem Schwellentempo je 100 m (Profil, sonst
 * eigene Schwimmeinheiten), Bahn 25/50 m, Einplanen wie Rad, nur Garmin auf
 * die Uhr.
 */
class SwimWorkoutTest extends TestCase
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
        RunnerProfile::create(['user_id' => $this->user->id, 'threshold_speed' => 4.35, 'swim_css_sec' => 110]);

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
            ['type' => 'warmup', 'label' => 'Einschwimmen', 'distance_m' => 200, 'intensity' => 'easy'],
            ['type' => 'active', 'repetitions' => 4, 'distance_m' => 100, 'rest_sec' => 20, 'intensity' => 'threshold', 'stroke' => 'free'],
            ['type' => 'active', 'distance_m' => 200, 'drill' => 'kick', 'intensity' => 'easy', 'equipment' => ['kickboard']],
            ['type' => 'cooldown', 'label' => 'Ausschwimmen', 'distance_m' => 100, 'intensity' => 'easy', 'stroke' => 'back'],
        ];
    }

    private function workout(array $attrs = []): Workout
    {
        return Workout::create($attrs + [
            'user_id' => $this->user->id, 'name' => 'Schwelle 4 × 100', 'type' => Workout::TYPE_SWIM,
            'pool_length_m' => 25, 'blocks' => SwimWorkoutResolver::normalizeBlocks($this->blocks()),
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

    public function test_a_swim_workout_is_stored_and_cleaned(): void
    {
        $blocks = $this->blocks();
        $blocks[1]['distance_m'] = 110;     // auf Bahnlängen → 100
        $blocks[1]['rest_sec'] = 22;        // 5-s-Schritte → 20
        $blocks[2]['equipment'][] = 'jetpack';
        $blocks[] = ['type' => 'nonsense', 'stroke' => 'dog', 'distance_m' => 10];

        $this->actingAs($this->user)->postJson(route('workouts.store'), [
            'name' => 'Schwelle', 'type' => 'swim', 'pool_length_m' => 50, 'blocks' => $blocks,
        ])->assertSuccessful();

        $w = Workout::where('user_id', $this->user->id)->firstOrFail();
        $this->assertSame('swim', $w->type);
        $this->assertSame(50, (int) $w->pool_length_m);
        $this->assertCount(5, $w->blocks);
        $this->assertSame(100, $w->blocks[1]['distance_m']);
        $this->assertSame(20, $w->blocks[1]['rest_sec']);
        $this->assertSame(['kickboard'], $w->blocks[2]['equipment']);
        // Unbekanntes wird zur Vorgabe, die Strecke nie kürzer als eine Bahn.
        $this->assertSame('active', $w->blocks[4]['type']);
        $this->assertSame('free', $w->blocks[4]['stroke']);
        $this->assertSame(50, $w->blocks[4]['distance_m']);
    }

    public function test_steps_carry_meters_and_paces_from_the_threshold(): void
    {
        $r = app(SwimWorkoutResolver::class)->resolve($this->workout(), $this->user->fresh());

        $this->assertSame(900, $r['distance_m']);   // 200 + 4 × 100 + 200 + 100
        $work = $r['steps'][1];
        $this->assertSame('work', $work['type']);
        $this->assertSame(100, $work['distance_m']);
        $this->assertSame(4, $work['repetitions']);
        $this->assertSame('1:50', $work['pace_100m']);          // Schwelle = CSS
        $this->assertSame(4, $work['zone']);
        $this->assertSame(25, $work['pool_m']);
        $this->assertTrue($work['swim']);

        $rest = $r['steps'][2];
        $this->assertSame('rest', $rest['type']);
        $this->assertSame(4, $rest['repetitions']);

        // Beine haben kein Tempo, aber eine längere Schätzung.
        $kick = $r['steps'][3];
        $this->assertNull($kick['pace_100m']);
        $this->assertSame('2:05', SwimWorkoutResolver::clock(110 + 15));
        $this->assertSame('2:05', $r['steps'][0]['pace_100m']);   // locker = CSS + 15
        $this->assertSame('1:50', $r['pace_100m']);
    }

    public function test_threshold_comes_from_profile_then_own_swims_then_nothing(): void
    {
        $this->assertSame(['sec' => 110, 'source' => 'profile'], SwimWorkoutResolver::css($this->user->fresh()));

        $this->user->runnerProfile->update(['swim_css_sec' => null]);
        $this->assertSame(['sec' => null, 'source' => null], SwimWorkoutResolver::css($this->user->fresh()));
        $r = app(SwimWorkoutResolver::class)->resolve($this->workout(), $this->user->fresh());
        $this->assertNull($r['steps'][1]['pace_100m']);
        $this->assertGreaterThan(0, $r['duration_min']);

        // Eigene Schwimmeinheiten: Median − 8 s.
        foreach ([[1000, 1200], [1500, 1800], [800, 960]] as $i => [$m, $sec]) {
            \App\Models\Activity::create([
                'user_id' => $this->user->id, 'name' => 'Schwimmen', 'type' => 'Swim', 'sport_type' => 'Swim',
                'source' => 'garmin', 'garmin_activity_id' => 9000 + $i,
                'start_date' => now()->subDays($i + 1), 'distance' => $m, 'moving_time' => $sec, 'elapsed_time' => $sec,
            ]);
        }
        $css = SwimWorkoutResolver::css($this->user->fresh());
        $this->assertSame('swims', $css['source']);
        $this->assertSame(112, $css['sec']);
    }

    public function test_the_css_test_formula(): void
    {
        $this->assertSame(100, SwimWorkoutResolver::cssFromTest(560, 360));
        $this->assertNull(SwimWorkoutResolver::cssFromTest(300, 360));
        $this->assertNull(SwimWorkoutResolver::cssFromTest(400, 380));   // 10 s/100 m ist kein Tempo
    }

    public function test_profile_saves_the_threshold_and_updates_planned_swims(): void
    {
        $this->actingAs($this->user)->postJson(route('workouts.schedule', $this->workout()), ['date' => '2026-12-10'])->assertSuccessful();

        $this->actingAs($this->user)->postJson(route('profile.swim'), ['test_400' => 560, 'test_200' => 360])
            ->assertSuccessful()->assertJsonPath('swimTempo.css', 100)->assertJsonPath('updated', 1);

        $this->assertSame(100, (int) $this->user->runnerProfile->fresh()->swim_css_sec);
        $s = TrainingSession::where('user_id', $this->user->id)->whereDate('planned_date', '2026-12-10')->firstOrFail();
        $this->assertSame('1:40', $s->steps[1]['pace_100m']);
        $this->assertNotNull($s->workout_id);

        $this->actingAs($this->user)->postJson(route('profile.swim'), ['test_400' => 300, 'test_200' => 360])->assertStatus(422);
        $this->actingAs($this->user)->postJson(route('profile.swim'), ['css_sec' => null])->assertSuccessful();
        $this->assertNull($this->user->runnerProfile->fresh()->swim_css_sec);
    }

    public function test_scheduled_swim_is_a_swim_without_running_kilometres_and_goes_only_to_garmin(): void
    {
        $this->actingAs($this->user)->postJson(route('workouts.schedule', $this->workout()), ['date' => '2026-12-10'])
            ->assertSuccessful()->assertJson(['swim' => true]);

        $s = TrainingSession::where('user_id', $this->user->id)->whereDate('planned_date', '2026-12-10')->firstOrFail();
        $this->assertSame('cross_training', $s->type);
        $this->assertSame('Swim', $s->sport_type);

        // Widget und Live Activity: „Schwimmen“, Dauer, kein km und kein /km.
        $item = collect(app(\App\Services\Widget\WidgetPayload::class)->itemsOn($this->user->fresh(), \Carbon\CarbonImmutable::parse('2026-12-10')))
            ->firstWhere('id', $s->id);
        $this->assertSame('Schwimmen', $item['label']);
        $this->assertNull($item['km']);
        $this->assertNull($item['pace']);
        $this->assertSame((int) $s->duration_min, $item['min']);
        $this->assertNull($s->distance_km);
        $this->assertNotNull($s->workout_id);
        $this->assertNotNull($s->pinned_at);
        $this->assertFalse($s->isRun());
        $this->assertFalse($s->hasBikeSteps());

        $this->assertTrue(GarminWorkoutBuilder::supports($s));
        $this->assertFalse(AppleWorkoutWriter::supports($s));
        $this->assertFalse(CorosWorkoutBuilder::supports($s));
        $this->assertFalse(SuuntoGuideBuilder::supports($s));
    }

    public function test_swim_without_sections_does_not_go_to_garmin(): void
    {
        $s = $this->planned('2026-12-10', 'cross_training', ['sport_type' => 'Swim', 'title' => 'Schwimmen 1.000 m']);

        $this->assertFalse(GarminSwimBuilder::supports($s));
        $this->assertFalse(GarminWorkoutBuilder::supports($s));
    }

    public function test_garmin_gets_a_lap_swim_with_pool_strokes_drills_and_rests(): void
    {
        $this->actingAs($this->user)->postJson(route('workouts.schedule', $this->workout()), ['date' => '2026-12-10'])->assertSuccessful();
        $s = TrainingSession::where('user_id', $this->user->id)->whereDate('planned_date', '2026-12-10')->firstOrFail();

        $p = app(GarminWorkoutBuilder::class)->forSession($s);

        $this->assertSame('LAP_SWIMMING', $p['sport']);
        $this->assertSame(25.0, $p['poolLength']);
        $this->assertSame('METER', $p['poolLengthUnit']);
        $steps = $p['segments'][0]['steps'];
        $this->assertCount(4, $steps);

        $this->assertSame('WARMUP', $steps[0]['intensity']);
        $this->assertSame('DISTANCE', $steps[0]['durationType']);
        $this->assertSame(200.0, $steps[0]['durationValue']);
        $this->assertSame('FREESTYLE', $steps[0]['strokeType']);

        $repeat = $steps[1];
        $this->assertSame('WorkoutRepeatStep', $repeat['type']);
        $this->assertSame(4, $repeat['repeatValue']);
        $this->assertSame(100.0, $repeat['steps'][0]['durationValue']);
        $this->assertSame('INTERVAL', $repeat['steps'][0]['intensity']);
        $this->assertStringContainsString('1:50 /100 m', $repeat['steps'][0]['description']);
        $this->assertSame('REST', $repeat['steps'][1]['intensity']);
        $this->assertSame('FIXED_REST', $repeat['steps'][1]['durationType']);
        $this->assertSame(20.0, $repeat['steps'][1]['durationValue']);

        $this->assertSame('KICK', $steps[2]['drillType']);
        $this->assertSame('SWIM_KICKBOARD', $steps[2]['equipmentType']);
        $this->assertSame('BACKSTROKE', $steps[3]['strokeType']);
        $this->assertSame('COOLDOWN', $steps[3]['intensity']);

        // Schrittnummern laufen durch.
        $this->assertSame([1, 2, 3, 4, 5, 6], [
            $steps[0]['stepOrder'], $repeat['stepOrder'], $repeat['steps'][0]['stepOrder'],
            $repeat['steps'][1]['stepOrder'], $steps[2]['stepOrder'], $steps[3]['stepOrder'],
        ]);
    }

    public function test_swim_replaces_only_an_easy_run_and_comes_additionally_by_default(): void
    {
        $w    = $this->workout();
        $easy = $this->planned('2026-12-10');
        $tempo = $this->planned('2026-12-11', 'tempo_run', ['title' => 'Schwelle']);

        $day = $this->actingAs($this->user)->getJson(route('workouts.day', ['date' => '2026-12-10', 'workout' => $w->id]))->json();
        $this->assertTrue($day['swim']);
        $this->assertNull($day['instead']);
        $this->assertTrue($day['sessions'][0]['replaceable']);

        $this->actingAs($this->user)->postJson(route('workouts.schedule', $w), ['date' => '2026-12-11', 'instead' => $tempo->id])
            ->assertStatus(422);
        $this->assertSame('tempo_run', $tempo->fresh()->type);

        $this->actingAs($this->user)->postJson(route('workouts.schedule', $w), ['date' => '2026-12-10', 'instead' => $easy->id])
            ->assertSuccessful();
        $left = TrainingSession::where('user_id', $this->user->id)->whereDate('planned_date', '2026-12-10')->where('status', 'planned')->get();
        $this->assertCount(1, $left);
        $this->assertSame('Swim', $left->first()->sport_type);
    }

    public function test_swap_on_today_hides_swim_unless_the_session_is_easy(): void
    {
        $this->workout();
        $tempo = $this->planned('2026-12-08', 'tempo_run', ['title' => 'Schwelle']);

        $data = $this->actingAs($this->user)->getJson(route('workouts.shared', ['session' => $tempo->id]))->json();
        $this->assertStringNotContainsString('Schwelle 4 × 100', json_encode($data['mine'], JSON_UNESCAPED_UNICODE));

        $tempo->update(['type' => 'easy_run']);
        $data = $this->actingAs($this->user)->getJson(route('workouts.shared', ['session' => $tempo->id]))->json();
        $this->assertStringContainsString('Schwelle 4 × 100', json_encode($data['mine'], JSON_UNESCAPED_UNICODE));
    }

    public function test_every_swim_template_survives_the_real_save(): void
    {
        foreach (WorkoutTemplates::swimming() as $t) {
            $this->actingAs($this->user)->postJson(route('workouts.store'), [
                'name' => $t['name'], 'type' => $t['type'], 'pool_length_m' => $t['pool_length_m'], 'blocks' => $t['blocks'],
            ])->assertSuccessful();

            $w = Workout::where('user_id', $this->user->id)->where('name', $t['name'])->firstOrFail();
            $r = app(SwimWorkoutResolver::class)->resolve($w, $this->user->fresh());
            $this->assertNotEmpty($r['steps'], $t['key']);
            $this->assertGreaterThan(0, $r['distance_m'], $t['key']);
        }
        $this->assertCount(6, WorkoutTemplates::swimming());
    }

    public function test_the_builder_offers_swim_templates_and_tempo(): void
    {
        $this->actingAs($this->user)->get(route('workouts.create'))
            ->assertInertia(fn ($page) => $page
                ->component('Workouts/Builder')
                ->has('swimTemplates', 6)
                ->has('swimBlank', 2)
                ->where('swimTempo.css', 110)
                ->has('swimOptions.intensities.threshold'));
    }
}
