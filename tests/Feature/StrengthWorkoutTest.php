<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Models\Workout;
use App\Services\Garmin\GarminStrengthBuilder;
use App\Services\Garmin\GarminWorkoutBuilder;
use App\Services\Strength\StrengthCatalog;
use App\Services\Strength\StrengthWorkoutResolver;
use App\Services\Workouts\WorkoutSessions;
use App\Services\Workouts\WorkoutTemplates;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Eigene Kraft-Workouts, Paket 3 (Jan, 08.12.2026): Kraft, Rumpf, Mobilität;
 * Übungen aus dem ganzen Katalog, Pause je Übung, Satz für Satz; einplanen
 * ersetzt nur Kraft, Rumpf, Mobilität oder einen Ruhetag, nie einen Lauf.
 */
class StrengthWorkoutTest extends TestCase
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
        app(StrengthCatalog::class)->forget();

        $this->user = User::factory()->onboarded()->create();
        RunnerProfile::create(['user_id' => $this->user->id, 'threshold_speed' => 4.35, 'strength_equipment' => []]);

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
            ['key' => 'goblet_squat', 'sets' => 3, 'mode' => 'reps', 'reps' => 10, 'per_side' => false, 'weight_kg' => '12,5', 'rest' => 60],
            ['key' => 'side_plank', 'sets' => 2, 'mode' => 'time', 'seconds' => 30, 'per_side' => true, 'rest' => 30],
        ];
    }

    private function workout(string $type = 'strength', ?array $blocks = null): Workout
    {
        return Workout::create([
            'user_id' => $this->user->id, 'name' => 'Läuferkraft', 'type' => $type,
            'blocks'  => $blocks ?? $this->blocks(),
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

    public function test_a_strength_workout_is_stored_and_cleaned(): void
    {
        $blocks = $this->blocks();
        $blocks[0]['sets'] = 40;                 // → 10
        $blocks[] = ['key' => 'gibt_es_nicht'];  // fällt weg
        $blocks[] = ['key' => 'plank', 'sets' => 3, 'mode' => 'time', 'seconds' => 45];  // ohne Pause → Vorgabe der Art

        $this->actingAs($this->user)->postJson(route('workouts.store'), [
            'name' => 'Rumpf', 'type' => 'core', 'blocks' => $blocks,
        ])->assertSuccessful();

        $w = Workout::where('user_id', $this->user->id)->firstOrFail();
        $this->assertSame('core', $w->type);
        $this->assertCount(3, $w->blocks);
        $this->assertSame(10, $w->blocks[0]['sets']);
        $this->assertSame(12.5, $w->blocks[0]['weight_kg']);
        $this->assertSame(30, $w->blocks[2]['rest']);
        $this->assertNull($w->blocks[2]['reps']);
        $this->assertSame(0, (int) $w->distance_m);
        $this->assertGreaterThan(0, (int) $w->estimated_duration_min);
    }

    public function test_a_strength_workout_without_exercises_is_rejected(): void
    {
        $this->actingAs($this->user)->postJson(route('workouts.store'), [
            'name' => 'Leer', 'type' => 'strength', 'blocks' => [['key' => 'nope']],
        ])->assertStatus(422)->assertJsonValidationErrors('blocks');
    }

    public function test_every_exercise_from_repdb_is_pickable_not_only_the_active_ones(): void
    {
        $catalog = app(StrengthWorkoutResolver::class)->catalog();
        $this->assertGreaterThan(700, count($catalog));
        $this->assertTrue($catalog[0]['runner'], 'Die für Läufer ausgewählten stehen vorn.');

        $inactive = collect($catalog)->firstWhere('runner', false);
        $this->actingAs($this->user)->postJson(route('workouts.store'), [
            'name' => 'Selten', 'type' => 'strength', 'blocks' => [['key' => $inactive['key'], 'sets' => 2, 'mode' => 'reps', 'reps' => 8]],
        ])->assertSuccessful();

        $this->actingAs($this->user)->getJson(route('workouts.exercises'))->assertOk()->assertJsonCount(count($catalog), 'exercises');
        $this->actingAs($this->user)->getJson(route('workouts.exercise', 'goblet_squat'))->assertOk()->assertJsonPath('exercise.name', 'Goblet Squat');
        $this->actingAs($this->user)->getJson(route('workouts.exercise', 'nope'))->assertNotFound();
    }

    public function test_duration_counts_work_rest_and_changes(): void
    {
        $blocks = app(StrengthWorkoutResolver::class)->normalizeBlocks($this->blocks(), 'strength');
        // Goblet: 3 × 30 s + 3 × 60 s Pause + 20 s = 290
        // Seitstütz: 2 × 60 s (je Seite) + 1 × 30 s Pause (letzter Satz ohne) + 20 s = 170
        $this->assertSame(460, StrengthWorkoutResolver::durationSec($blocks));
        $this->assertSame(8, StrengthWorkoutResolver::durationMin($blocks));
    }

    public function test_scheduled_strength_workout_fills_the_session_with_rest_per_exercise(): void
    {
        $this->actingAs($this->user)->postJson(route('workouts.schedule', $this->workout()), ['date' => '2026-12-10'])
            ->assertSuccessful()->assertJson(['strength' => true]);

        $s = TrainingSession::where('user_id', $this->user->id)->whereDate('planned_date', '2026-12-10')->firstOrFail();
        $this->assertSame('strength', $s->type);
        $this->assertNull($s->steps);
        $this->assertNull($s->distance_km);
        $this->assertNotNull($s->workout_id);
        $this->assertNotNull($s->pinned_at);
        $this->assertSame('goblet_squat', $s->exercises[0]['key']);
        $this->assertSame('10', $s->exercises[0]['reps']);
        $this->assertSame('12,5 kg', $s->exercises[0]['load']);
        $this->assertSame(60, $s->exercises[0]['rest']);
        $this->assertSame('30 s je Seite', $s->exercises[1]['reps']);
        $this->assertSame(30, $s->exercises[1]['rest']);
        $this->assertSame(8, (int) $s->duration_min);
    }

    public function test_strength_replaces_only_strength_or_rest_never_a_run(): void
    {
        $w = $this->workout();
        $this->planned('2026-12-10');
        $core = $this->planned('2026-12-11', 'core', ['title' => 'Rumpf', 'exercises' => [['key' => 'plank', 'name' => 'Unterarmstütz', 'sets' => 3, 'reps' => '45 s']]]);
        $run = $this->planned('2026-12-11', 'easy_run', ['sort_order' => 1]);

        $day = $this->actingAs($this->user)->getJson(route('workouts.day', ['date' => '2026-12-10', 'workout' => $w->id]))->json();
        $this->assertTrue($day['strength']);
        $this->assertNull($day['instead'], 'Neben einem Lauf kommt Kraft zusätzlich.');
        $this->assertFalse($day['sessions'][0]['replaceable']);

        $day = $this->actingAs($this->user)->getJson(route('workouts.day', ['date' => '2026-12-11', 'workout' => $w->id]))->json();
        $this->assertSame($core->id, $day['instead'], 'Rumpf am Tag ist vorausgewählt.');

        $this->actingAs($this->user)->postJson(route('workouts.schedule', $w), ['date' => '2026-12-11', 'instead' => $run->id])
            ->assertStatus(422);
        $this->assertSame('planned', $run->fresh()->status);

        $this->actingAs($this->user)->postJson(route('workouts.schedule', $w), ['date' => '2026-12-11', 'instead' => $core->id])
            ->assertSuccessful();
        $planned = TrainingSession::where('user_id', $this->user->id)->whereDate('planned_date', '2026-12-11')->where('status', 'planned')->pluck('type')->sort()->values()->all();
        $this->assertSame(['easy_run', 'strength'], $planned);
    }

    public function test_swap_on_today_hides_strength_next_to_a_run(): void
    {
        $this->workout();
        $run = $this->planned('2026-12-08');
        $data = $this->actingAs($this->user)->getJson(route('workouts.shared', ['session' => $run->id]))->json();
        $this->assertStringNotContainsString('Läuferkraft', json_encode($data['mine'], JSON_UNESCAPED_UNICODE));

        $rest = $this->planned('2026-12-09', 'rest', ['title' => 'Ruhetag']);
        $data = $this->actingAs($this->user)->getJson(route('workouts.shared', ['session' => $rest->id]))->json();
        $this->assertStringContainsString('Läuferkraft', json_encode($data['mine'], JSON_UNESCAPED_UNICODE));

        $this->actingAs($this->user)->post(route('workouts.apply-to-session', [$run, Workout::first()]))->assertSessionHas('error');
        $this->assertSame('easy_run', $run->fresh()->type);
    }

    public function test_garmin_gets_the_rest_per_exercise_and_no_zero_rest_step(): void
    {
        $blocks = $this->blocks();
        $blocks[1]['rest'] = 0;
        $s = $this->planned('2026-12-10', 'strength', ['title' => 'Kraft']);
        app(WorkoutSessions::class)->fill($s, $this->workout('strength', $blocks), $this->user);
        $s->save();

        $this->assertTrue(GarminWorkoutBuilder::supports($s));
        $payload = app(GarminStrengthBuilder::class)->forSession($s->fresh());
        $steps = $payload['segments'][0]['steps'];
        $this->assertSame(60.0, $steps[0]['steps'][1]['durationValue']);
        $this->assertCount(1, $steps[1]['steps'], 'Ohne Pause kein Pausenschritt.');
        $this->assertSame(60.0, $steps[1]['steps'][0]['durationValue'], '30 s je Seite = 60 s');
    }

    public function test_a_swapped_exercise_keeps_its_rest_and_unlinks_the_workout(): void
    {
        $this->actingAs($this->user)->postJson(route('workouts.schedule', $this->workout()), ['date' => '2026-12-10'])->assertSuccessful();
        $s = TrainingSession::where('user_id', $this->user->id)->whereDate('planned_date', '2026-12-10')->firstOrFail();

        $this->actingAs($this->user)->postJson(route('training-sessions.exercises.swap', $s), ['index' => 0, 'key' => 'squat'])->assertOk();

        $fresh = $s->fresh();
        $this->assertSame('squat', $fresh->exercises[0]['key']);
        $this->assertSame(60, $fresh->exercises[0]['rest']);
        $this->assertNull($fresh->workout_id, 'Andere Übung = nicht mehr das Workout.');
    }

    public function test_changing_the_workout_refills_the_session_and_keeps_the_link(): void
    {
        $w = $this->workout();
        $this->actingAs($this->user)->postJson(route('workouts.schedule', $w), ['date' => '2026-12-10'])->assertSuccessful();
        $s = TrainingSession::where('user_id', $this->user->id)->whereDate('planned_date', '2026-12-10')->firstOrFail();

        $blocks = $this->blocks();
        $blocks[0]['key'] = 'squat';
        $this->actingAs($this->user)->putJson(route('workouts.update', $w), ['name' => 'Läuferkraft', 'type' => 'strength', 'blocks' => $blocks])->assertSuccessful();
        $this->actingAs($this->user)->postJson(route('workouts.refill', $w), ['sessions' => [$s->id]])->assertSuccessful();

        $fresh = $s->fresh();
        $this->assertSame('squat', $fresh->exercises[0]['key']);
        $this->assertSame($w->id, $fresh->workout_id);
    }

    public function test_every_strength_template_survives_the_real_save(): void
    {
        $templates = app(WorkoutTemplates::class)->strengthFor($this->user->runnerProfile);
        $this->assertCount(6, $templates);

        foreach ($templates as $t) {
            $this->assertSame(count(WorkoutTemplates::strength()[array_search($t['key'], array_column(WorkoutTemplates::strength(), 'key'))]['items']), count($t['blocks']), $t['key']);
            $this->actingAs($this->user)->postJson(route('workouts.store'), [
                'name' => $t['name'], 'type' => $t['type'], 'blocks' => $t['blocks'],
            ])->assertSuccessful();
            $w = Workout::where('user_id', $this->user->id)->where('name', $t['name'])->firstOrFail();
            $this->assertSame(count($t['blocks']), count($w->blocks), $t['key']);
            $this->assertGreaterThan(0, (int) $w->estimated_duration_min, $t['key']);
        }

        // Ohne Hantel/Kettlebell: Kniebeuge statt Goblet Squat; mit: Goblet Squat.
        $this->assertSame('squat', $templates[0]['blocks'][0]['key']);
        $this->user->runnerProfile->update(['strength_equipment' => ['dumbbells']]);
        $this->assertSame('goblet_squat', app(WorkoutTemplates::class)->strengthFor($this->user->runnerProfile->fresh())[0]['blocks'][0]['key']);
    }

    public function test_the_builder_offers_strength_templates(): void
    {
        $this->actingAs($this->user)->get(route('workouts.create'))
            ->assertInertia(fn ($page) => $page
                ->component('Workouts/Builder')
                ->has('strengthTemplates', 6)
                ->where('strengthRest.core', 30)
                ->has('muscleLabels')
                ->has('exerciseGroups'));
    }

    public function test_the_list_shows_exercises_instead_of_distance(): void
    {
        $this->workout();
        $res = $this->actingAs($this->user)->getJson(route('workouts.list'))->json();
        $w = collect($res['workouts'] ?? $res)->firstWhere('name', 'Läuferkraft');
        $this->assertSame(2, $w['exercise_count']);
        $this->assertSame(5, $w['set_count']);
    }
}
