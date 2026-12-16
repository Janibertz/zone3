<?php

namespace Tests\Feature;

use App\Jobs\CoachReplyJob;
use App\Models\AppSetting;
use App\Models\CoachChange;
use App\Models\CoachMessage;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Models\Workout;
use App\Services\AI\CoachChatService;
use App\Services\Workouts\WorkoutFromSession;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Abläufe wiederverwenden (16.12.2026, Jan: „1. beides 2. nur auf Wunsch
 * 3. ja aber diese müssen durch admin freigegeben werden“): eine Laufeinheit
 * als Workout speichern, der Coach plant gespeicherte Workouts ein, geteilte
 * fremde nur nach Freigabe im Admin.
 */
class WorkoutReuseTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-12-15';

    private array $requests = [];
    private array $script = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::TODAY . ' 18:00:00');
        config(['services.openai.api_key' => 'test', 'services.openai.coach_tools' => 'v2']);
        AppSetting::set('coach_engine', 'chat');

        Http::fake(['api.openai.com/v1/chat/completions' => function (Request $r) {
            $this->requests[] = $r->data();
            $next = array_shift($this->script) ?? 'Alles klar.';
            $message = is_string($next)
                ? ['role' => 'assistant', 'content' => $next]
                : ['role' => 'assistant', 'content' => null, 'tool_calls' => array_map(fn ($c, $i) => [
                    'id' => 'call_' . count($this->requests) . "_{$i}", 'type' => 'function',
                    'function' => ['name' => $c[0], 'arguments' => json_encode($c[1])],
                ], $next, array_keys($next))];

            return Http::response([
                'choices' => [['message' => $message, 'finish_reason' => is_string($next) ? 'stop' : 'tool_calls']],
                'usage'   => ['prompt_tokens' => 50, 'completion_tokens' => 20, 'total_tokens' => 70],
            ]);
        }]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Ein Athlet mit Schwelle 4:15 und einem Tempolauf morgen. */
    private function athlete(): array
    {
        $user  = User::factory()->onboarded()->create();
        $event = Event::create(['user_id' => $user->id, 'name' => 'HM', 'event_date' => '2027-04-11', 'race_distance' => 'half_marathon', 'priority' => 'A']);
        $plan  = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.25]);

        $tempo = TrainingSession::create([
            'user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $event->id, 'description' => '',
            'planned_date' => '2026-12-16', 'type' => 'tempo_run', 'title' => 'Tempolauf', 'intensity' => 'high',
            'status' => 'planned', 'sort_order' => 1, 'duration_min' => 55, 'distance_km' => 11,
        ]);

        return [$user->fresh(), $tempo];
    }

    private function ask(User $user, string $text): CoachMessage
    {
        $q = CoachMessage::create(['user_id' => $user->id, 'role' => 'user', 'content' => $text, 'channel' => 'web']);
        (new CoachReplyJob($q->id))->handle(app(CoachChatService::class));

        return CoachMessage::where('reply_to_id', $q->id)->firstOrFail();
    }

    private function toolResult(int $request): array
    {
        $tool = collect($this->requests[$request]['messages'])->where('role', 'tool')->last();

        return json_decode($tool['content'], true) ?? ['raw' => $tool['content']];
    }

    private static function soeren(?string $pace = '4:12-4:17'): array
    {
        $work = ['type' => 'work', 'duration_min' => 8] + ($pace ? ['pace' => $pace] : ['tempo' => 'threshold']);

        return [
            ['type' => 'warmup', 'duration_min' => 15],
            ['type' => 'repeat', 'repetitions' => 3, 'steps' => [$work, ['type' => 'rest', 'duration_min' => 2]]],
            ['type' => 'cooldown', 'duration_min' => 10],
        ];
    }

    private static function work(TrainingSession $s): array
    {
        return array_values(array_filter($s->steps, fn ($x) => ($x['type'] ?? null) === 'work'));
    }

    private static function rest(TrainingSession $s): array
    {
        return array_values(array_filter($s->steps, fn ($x) => ($x['type'] ?? null) === 'rest'));
    }

    /** Sörens Ablauf über den Coach eintragen und die Einheit zurückgeben. */
    private function withOwnBlocks(User $user, TrainingSession $tempo, array $blocks): TrainingSession
    {
        $this->script = [[['plan_change', ['mode' => 'apply', 'steps' => [[
            'op' => 'set', 'session_id' => $tempo->id, 'sport' => 'run', 'title' => 'Schwelle', 'blocks' => $blocks,
        ]]]]], 'Steht.'];
        $this->ask($user, 'Bau mir das');
        $this->requests = [];

        return $tempo->fresh();
    }

    private function sharedWorkout(bool $approved): Workout
    {
        $owner = User::factory()->onboarded()->create();

        return Workout::create([
            'user_id' => $owner->id, 'name' => 'Lenas 6×1000', 'type' => 'interval', 'description' => '',
            'is_public' => true, 'published_at' => now(), 'coach_approved_at' => $approved ? now() : null,
            'blocks' => [
                ['type' => 'warmup', 'duration_mode' => 'time', 'duration_sec' => 600, 'pace_mode' => 'zone', 'pace_zone' => 1],
                ['type' => 'repeat', 'repetitions' => 6, 'steps' => [
                    ['type' => 'active', 'duration_mode' => 'distance', 'distance_m' => 1000, 'pace_mode' => 'zone', 'pace_zone' => 5],
                    ['type' => 'rest', 'duration_mode' => 'time', 'duration_sec' => 120, 'pace_mode' => 'zone', 'pace_zone' => 1],
                ]],
                ['type' => 'cooldown', 'duration_mode' => 'time', 'duration_sec' => 600, 'pace_mode' => 'zone', 'pace_zone' => 1],
            ],
        ]);
    }

    private static function shape(array $steps): array
    {
        return array_map(fn ($s) => [
            $s['type'] ?? null, $s['repetitions'] ?? 1, isset($s['distance_m']) ? (int) $s['distance_m'] : null,
            isset($s['distance_m']) ? null : round((float) ($s['duration_min'] ?? 0), 2), (bool) ($s['open'] ?? false),
        ], $steps);
    }

    public function test_a_session_with_own_blocks_becomes_a_workout_with_the_same_shape(): void
    {
        [$user, $tempo] = $this->athlete();
        $session = $this->withOwnBlocks($user, $tempo, [
            ['type' => 'warmup', 'open' => true],
            ['type' => 'repeat', 'repetitions' => 3, 'steps' => [['type' => 'work', 'duration_min' => 8, 'tempo' => 'threshold', 'threshold_offset' => -5], ['type' => 'rest', 'duration_min' => 2]]],
            ['type' => 'work', 'distance_m' => 2000, 'tempo' => '10k'],
            ['type' => 'cooldown', 'duration_min' => 10],
        ]);

        $workout = app(WorkoutFromSession::class)->save($session, $user, 'Sörens 3×8');

        $this->assertSame('Sörens 3×8', $workout->name);
        $this->assertSame($user->id, $workout->user_id);
        $this->assertFalse((bool) $workout->is_public);
        $blocks = $workout->blocks;
        $this->assertTrue((bool) $blocks[0]['lap_button']);
        $this->assertSame('repeat', $blocks[1]['type']);
        $this->assertSame(3, (int) $blocks[1]['repetitions']);
        $this->assertSame('threshold', $blocks[1]['steps'][0]['pace_mode']);
        $this->assertSame(-5, (int) $blocks[1]['steps'][0]['threshold_offset']);
        $this->assertSame('race', $blocks[2]['pace_mode']);
        $this->assertSame('10k', $blocks[2]['race']);

        // Wieder eingeplant gibt es denselben Ablauf mit denselben Tempi.
        $other = TrainingSession::create([
            'user_id' => $user->id, 'description' => '', 'planned_date' => '2026-12-18', 'type' => 'easy_run',
            'title' => 'Locker', 'intensity' => 'low', 'status' => 'planned', 'duration_min' => 40,
        ]);
        app(\App\Services\Workouts\WorkoutSessions::class)->fill($other, $workout, $user)->save();
        $this->assertSame(self::shape($session->steps), self::shape($other->fresh()->steps));
        $this->assertSame(
            array_column($session->steps, 'pace_target'),
            array_column($other->fresh()->steps, 'pace_target'),
        );
        // Die Einheit selbst bleibt, wie sie war.
        $this->assertNull($session->fresh()->workout_id);
    }

    public function test_a_fixed_pace_becomes_a_distance_to_the_threshold(): void
    {
        [$user, $tempo] = $this->athlete();
        $session = $this->withOwnBlocks($user, $tempo, [
            ['type' => 'warmup', 'duration_min' => 15],
            ['type' => 'repeat', 'repetitions' => 3, 'steps' => [['type' => 'work', 'duration_min' => 8, 'pace' => '4:12-4:17'], ['type' => 'rest', 'duration_min' => 2]]],
            ['type' => 'cooldown', 'duration_min' => 10],
        ]);

        $workout = app(WorkoutFromSession::class)->save($session, $user);
        $work = $workout->blocks[1]['steps'][0];

        $this->assertSame('threshold', $work['pace_mode']);
        // Mitte 4:14,5 gegen Schwelle 4:15: rund eine Sekunde schneller.
        $this->assertLessThanOrEqual(0, (int) $work['threshold_offset']);
        $this->assertGreaterThanOrEqual(-2, (int) $work['threshold_offset']);
    }

    public function test_the_route_saves_only_own_runs_with_a_main_part(): void
    {
        [$user, $tempo] = $this->athlete();
        $session = $this->withOwnBlocks($user, $tempo, [
            ['type' => 'warmup', 'duration_min' => 10],
            ['type' => 'work', 'duration_min' => 20, 'tempo' => 'threshold'],
            ['type' => 'cooldown', 'duration_min' => 10],
        ]);

        $this->actingAs($user)->postJson(route('workouts.from-session', $session->id))
            ->assertOk()->assertJsonPath('workout.name', $session->title);
        $this->assertSame(1, Workout::where('user_id', $user->id)->count());

        $stranger = User::factory()->onboarded()->create();
        $this->actingAs($stranger)->postJson(route('workouts.from-session', $session->id))->assertForbidden();

        $rest = TrainingSession::create([
            'user_id' => $user->id, 'description' => '', 'planned_date' => '2026-12-19', 'type' => 'rest',
            'title' => 'Ruhetag', 'intensity' => 'low', 'status' => 'planned',
        ]);
        $this->actingAs($user)->postJson(route('workouts.from-session', $rest->id))->assertStatus(422);
    }

    public function test_the_coach_saves_a_workout_only_through_the_tool(): void
    {
        [$user, $tempo] = $this->athlete();
        $session = $this->withOwnBlocks($user, $tempo, [
            ['type' => 'warmup', 'duration_min' => 10],
            ['type' => 'work', 'duration_min' => 20, 'tempo' => 'threshold'],
            ['type' => 'cooldown', 'duration_min' => 10],
        ]);
        $this->script = [[['save_workout', ['session_id' => $session->id, 'name' => 'Mein Schwellenblock']]], 'Gespeichert.'];

        $reply = $this->ask($user, 'Speicher das als Workout');

        $this->assertTrue($this->toolResult(1)['ok']);
        $this->assertSame(1, Workout::where('user_id', $user->id)->where('name', 'Mein Schwellenblock')->count());
        $this->assertSame('workout_saved', collect($reply->actions)->firstWhere('type', 'workout_saved')['type'] ?? null);
    }

    public function test_the_coach_plans_an_own_workout_and_undo_restores_the_session(): void
    {
        [$user, $tempo] = $this->athlete();
        $workout = $this->sharedWorkout(false);
        $workout->update(['user_id' => $user->id, 'is_public' => false]);
        $before = $tempo->fresh()->only(['title', 'type', 'duration_min']);

        $this->script = [[['plan_change', ['mode' => 'apply', 'steps' => [['op' => 'set', 'session_id' => $tempo->id, 'workout_id' => $workout->id, 'workout' => 'schwelle_bloecke', 'duration_min' => 55]]]]], 'Steht.'];
        $this->ask($user, 'Plan mir morgen mein 6×1000 ein');

        $this->assertTrue($this->toolResult(1)['ok'] ?? false, json_encode($this->toolResult(1), JSON_UNESCAPED_UNICODE));
        $s = $tempo->fresh();
        $this->assertSame($workout->id, $s->workout_id);
        $this->assertSame('Lenas 6×1000', $s->title);
        $this->assertNotNull($s->pinned_at);
        $this->assertSame(6, collect($s->steps)->firstWhere('type', 'work')['repetitions']);

        CoachChange::where('user_id', $user->id)->latest('id')->firstOrFail()->undo();
        $this->assertSame($before, $tempo->fresh()->only(['title', 'type', 'duration_min']));
    }

    public function test_a_shared_workout_needs_the_admin_approval_for_the_coach(): void
    {
        [$user, $tempo] = $this->athlete();
        $open = $this->sharedWorkout(false);

        $this->script = [[['get_workouts', ['sport' => 'run']]], [['plan_change', ['mode' => 'apply', 'steps' => [['op' => 'set', 'session_id' => $tempo->id, 'workout_id' => $open->id]]]]], 'Geht nicht.'];
        $this->ask($user, 'Nimm Lenas 6×1000');

        $this->assertSame([], $this->toolResult(1)['workouts']);
        $this->assertFalse($this->toolResult(2)['ok'] ?? true);
        $this->assertNull($tempo->fresh()->workout_id);

        $open->update(['coach_approved_at' => now()]);
        $this->requests = [];
        $this->script = [[['get_workouts', ['sport' => 'run']]], [['plan_change', ['mode' => 'apply', 'steps' => [['op' => 'set', 'session_id' => $tempo->id, 'workout_id' => $open->id]]]]], 'Steht.'];
        $this->ask($user, 'Nimm Lenas 6×1000');

        $this->assertSame($open->id, $this->toolResult(1)['workouts'][0]['id']);
        $this->assertSame($open->id, $tempo->fresh()->workout_id);
    }

    public function test_a_bike_workout_does_not_replace_a_tempo_run(): void
    {
        [$user, $tempo] = $this->athlete();
        $bike = Workout::create([
            'user_id' => $user->id, 'name' => 'Sweet Spot', 'type' => 'bike', 'description' => '',
            'blocks' => [['type' => 'active', 'duration_mode' => 'time', 'duration_sec' => 1800, 'power_mode' => 'zone', 'power_zone' => 'sweetspot']],
        ]);

        $this->script = [[['plan_change', ['mode' => 'apply', 'steps' => [['op' => 'set', 'session_id' => $tempo->id, 'workout_id' => $bike->id]]]]], 'Geht nicht.'];
        $this->ask($user, 'Statt Tempo mein Sweet Spot');

        $this->assertFalse($this->toolResult(1)['ok'] ?? true);
        $this->assertSame('tempo_run', $tempo->fresh()->type);
    }

    public function test_approval_falls_away_when_the_owner_changes_or_unshares(): void
    {
        $workout = $this->sharedWorkout(true);
        $workout->update(['description' => 'Neu']);
        $this->assertNull($workout->fresh()->coach_approved_at);

        $other = $this->sharedWorkout(true);
        $other->update(['is_public' => false]);
        $this->assertNull($other->fresh()->coach_approved_at);

        // Nur benutzt (Zähler), bleibt die Freigabe.
        $used = $this->sharedWorkout(true);
        $used->update(['times_used' => 3]);
        $this->assertNotNull($used->fresh()->coach_approved_at);
    }

    public function test_the_admin_approves_only_shared_workouts(): void
    {
        $admin = User::factory()->onboarded()->create(['is_admin' => true]);
        $workout = $this->sharedWorkout(false);

        $this->actingAs($admin)->post(route('admin.workouts.coach', $workout))->assertRedirect();
        $this->assertNotNull($workout->fresh()->coach_approved_at);

        $workout->fresh()->update(['blocks' => array_slice($workout->blocks, 0, 2)]);
        $this->assertNull($workout->fresh()->coach_approved_at);

        $private = $this->sharedWorkout(false);
        $private->update(['is_public' => false]);
        $this->actingAs($admin)->post(route('admin.workouts.coach', $private))->assertRedirect();
        $this->assertNull($private->fresh()->coach_approved_at);
    }
}
