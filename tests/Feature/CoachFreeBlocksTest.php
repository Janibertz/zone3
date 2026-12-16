<?php

namespace Tests\Feature;

use App\Jobs\CoachReplyJob;
use App\Models\AppSetting;
use App\Models\CoachMessage;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\SessionRecommendation;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\AI\CoachChatService;
use App\Services\Coach\CoachBlocks;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Eigener Ablauf im Coach-Chat (15.12.2026, Sören wollte 3 × 8 min Schwelle
 * mit 2 min Pause; gespeichert wurden 2 × 12 min mit 3 min unter dem Titel
 * „3×8“). Jan: Blöcke im Builder-Format, genanntes Tempo fest, Grenzen
 * 20 Blöcke / 90 min Belastung / 4 h.
 */
class CoachFreeBlocksTest extends TestCase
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

    /**
     * So schickt es das echte Modell (Evals 43–46, 16.12.2026): jedes Feld
     * gefüllt, ein Baustein und die alten Zahlen neben den Blöcken, die
     * Wiederholung als work mit repetitions und steps, Nullen und leere Texte.
     */
    private static function asTheModelSendsIt(int $sessionId, array $blocks): array
    {
        $pad = fn (array $b) => $b + ['duration_min' => 0, 'distance_m' => 0, 'tempo' => 'easy', 'threshold_offset' => 0, 'pace' => '', 'open' => false];

        return [
            'op' => 'set', 'session_id' => $sessionId, 'date' => '2026-12-16', 'to_date' => '', 'sport' => 'run',
            'type' => 'tempo_run', 'workout' => 'schwelle_bloecke', 'bike_workout' => 'easy', 'duration_min' => 55,
            'distance_km' => 11, 'distance_m' => 0, 'title' => '3 × 8 min Schwelle', 'description' => 'Gleichmäßig.',
            'easy_pace' => '', 'hard_pace' => '', 'open_warmup' => false, 'open_cooldown' => false, 'part' => 'am',
            'exercises' => [], 'reason' => 'Auf Wunsch.',
            'blocks' => array_map(fn ($b) => isset($b['steps'])
                ? $pad(['type' => 'work', 'repetitions' => $b['repetitions'], 'steps' => array_map($pad, $b['steps'])])
                : $pad($b + ['repetitions' => 0, 'steps' => []]), $blocks),
        ];
    }

    public function test_the_blocks_work_the_way_the_real_model_sends_them(): void
    {
        [$user, $tempo] = $this->athlete();
        $this->script = [
            [['plan_change', ['mode' => 'apply', 'steps' => [self::asTheModelSendsIt($tempo->id, self::soeren())]]]],
            'Steht.',
        ];

        $this->ask($user, '3×8 min Schwelle bei 4:12 bis 4:17, 2 min Pause');

        $result = $this->toolResult(1);
        $this->assertTrue($result['ok'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));
        $s = $tempo->fresh();
        $this->assertNull($s->workout_variant);
        $this->assertCount(1, self::work($s));
        $this->assertSame(3, self::work($s)[0]['repetitions']);
        $this->assertEquals(8, self::work($s)[0]['duration_min']);
        $this->assertEquals(2, self::rest($s)[0]['duration_min']);
        $this->assertSame('4:12–4:17', self::work($s)[0]['pace_target']);
    }

    public function test_four_hundreds_with_open_ends_the_way_the_real_model_sends_them(): void
    {
        [$user, $tempo] = $this->athlete();
        $blocks = [
            ['type' => 'warmup', 'open' => true],
            ['repetitions' => 8, 'steps' => [['type' => 'work', 'distance_m' => 400, 'tempo' => 'interval'], ['type' => 'rest', 'distance_m' => 200]]],
            ['type' => 'cooldown', 'open' => true],
        ];
        $step = self::asTheModelSendsIt($tempo->id, $blocks);
        $step['type'] = 'interval';
        $step['blocks'][0]['open'] = true;
        $step['blocks'][2]['open'] = true;
        $this->script = [[['plan_change', ['mode' => 'apply', 'steps' => [$step]]]], 'Steht.'];

        $this->ask($user, '8×400 m mit 200 m Trabpause, Ein- und Auslaufen per Lap-Taste');

        $this->assertTrue($this->toolResult(1)['ok'] ?? false, json_encode($this->toolResult(1), JSON_UNESCAPED_UNICODE));
        $s = $tempo->fresh();
        $this->assertSame(8, self::work($s)[0]['repetitions']);
        $this->assertSame(400, self::work($s)[0]['distance_m']);
        $this->assertTrue($s->steps[0]['open'] ?? false);
        $this->assertSame('interval', $s->type);
    }

    public function test_three_blocks_of_eight_minutes_with_two_minutes_rest_are_saved_as_said(): void
    {
        [$user, $tempo] = $this->athlete();
        $this->script = [
            [['plan_change', ['mode' => 'apply', 'steps' => [[
                'op' => 'set', 'session_id' => $tempo->id, 'sport' => 'run', 'type' => 'tempo_run',
                'title' => 'Schwelle 3×8 Minuten', 'blocks' => self::soeren(),
            ]]]]],
            'Steht: drei Blöcke à 8 Minuten, dazwischen 2 Minuten traben.',
        ];

        $reply = $this->ask($user, 'Bau mir für morgen 3×8 min Schwelle bei 4:12 bis 4:17, 2 min Pause');

        $s = $tempo->fresh();
        $work = self::work($s);
        $this->assertCount(1, $work);
        $this->assertSame(3, (int) $work[0]['repetitions']);
        $this->assertEquals(8, $work[0]['duration_min']);
        $this->assertSame('4:12–4:17', $work[0]['pace_target']);
        $this->assertArrayNotHasKey('pace_key', $work[0], 'Ein genanntes Tempo bleibt fest (Jan, 15.12.2026).');
        $rest = self::rest($s);
        $this->assertEquals(2, $rest[0]['duration_min']);
        $this->assertSame('Schwelle 3×8 Minuten', $s->title);
        $this->assertNull($s->workout_variant);
        $this->assertNotNull($s->pinned_at);
        $this->assertSame(55, (int) $s->duration_min, '15 + 3 × (8 + 2) + 10');

        // Der Coach sieht in der Antwort den eingetragenen Ablauf mit Tempo.
        $result = $this->toolResult(1);
        $this->assertStringContainsString('3× ', json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertStringContainsString('4:12–4:17', json_encode($result, JSON_UNESCAPED_UNICODE));
        $this->assertSame('plan_change', $reply->actions[0]['type']);

        // Das Werkzeug kennt blocks, die Anweisung den eigenen Ablauf.
        $plan = collect(json_decode(json_encode($this->requests[0]['tools']), true))->firstWhere('function.name', 'plan_change');
        $this->assertArrayHasKey('blocks', $plan['function']['parameters']['properties']['steps']['items']['properties']);
        $this->assertStringContainsString('EIGENER ABLAUF', $this->requests[0]['messages'][0]['content']);
    }

    public function test_without_a_named_pace_the_threshold_follows_the_form(): void
    {
        [$user, $tempo] = $this->athlete();
        $this->script = [[['plan_change', ['mode' => 'apply', 'steps' => [[
            'op' => 'set', 'session_id' => $tempo->id, 'sport' => 'run', 'blocks' => self::soeren(null),
        ]]]]], 'Steht.'];

        $this->ask($user, '3×8 min Schwelle, 2 min Pause');

        $work = self::work($tempo->fresh())[0];
        $this->assertArrayHasKey('pace_key', $work);
        $this->assertSame('3 × 8 min Schwelle', $tempo->fresh()->title);
    }

    public function test_eight_times_four_hundred_metres_with_two_hundred_metres_jog(): void
    {
        [$user, $tempo] = $this->athlete();
        $this->script = [[['plan_change', ['mode' => 'apply', 'steps' => [[
            'op' => 'set', 'session_id' => $tempo->id, 'sport' => 'run',
            'blocks' => [
                ['type' => 'warmup', 'duration_min' => 15],
                ['type' => 'repeat', 'repetitions' => 8, 'steps' => [
                    ['type' => 'work', 'distance_m' => 400, 'tempo' => 'interval'],
                    ['type' => 'rest', 'distance_m' => 200],
                ]],
                ['type' => 'cooldown', 'duration_min' => 10],
            ],
        ]]]]], 'Steht.'];

        $this->ask($user, '8×400 m mit 200 m Traben');

        $s = $tempo->fresh();
        $work = self::work($s)[0];
        $this->assertSame(8, (int) $work['repetitions']);
        $this->assertEquals(400, $work['distance_m']);
        $this->assertEquals(200, self::rest($s)[0]['distance_m']);
        $this->assertSame('interval', $s->type, 'Zone 5 macht ein Intervall');
        $this->assertSame('8 × 400 m', $s->title);
    }

    public function test_too_much_is_rejected_and_nothing_changes(): void
    {
        [$user, $tempo] = $this->athlete();
        $blocks = [['type' => 'repeat', 'repetitions' => 12, 'steps' => [['type' => 'work', 'duration_min' => 10], ['type' => 'rest', 'duration_min' => 1]]]];
        $this->script = [[['plan_change', ['mode' => 'apply', 'steps' => [[
            'op' => 'set', 'session_id' => $tempo->id, 'sport' => 'run', 'blocks' => $blocks,
        ]]]]], 'Das geht leider nicht.'];

        $this->ask($user, '12×10 min Schwelle');

        $this->assertFalse($this->toolResult(1)['ok']);
        $this->assertStringContainsString('90', json_encode($this->toolResult(1), JSON_UNESCAPED_UNICODE));
        $this->assertSame('Tempolauf', $tempo->fresh()->title);
        $this->assertNull($tempo->fresh()->steps);
    }

    public function test_with_blocks_a_workout_next_to_them_does_not_count(): void
    {
        // Bis 16.12.2026 abgelehnt — das echte Modell schickt aber immer einen
        // Baustein mit, und der Ablauf kam nie an (Evals 43–46).
        [$user, $tempo] = $this->athlete();
        $this->script = [[['plan_change', ['mode' => 'apply', 'steps' => [[
            'op' => 'set', 'session_id' => $tempo->id, 'sport' => 'run', 'workout' => 'schwelle_bloecke', 'blocks' => self::soeren(),
        ]]]]], 'Steht.'];

        $this->ask($user, '3×8 min');

        $this->assertTrue($this->toolResult(1)['ok']);
        $this->assertNull($tempo->fresh()->workout_variant);
        $this->assertSame(3, self::work($tempo->fresh())[0]['repetitions']);
    }

    public function test_a_title_that_promises_other_numbers_than_the_catalog_gives_is_replaced(): void
    {
        [$user, $tempo] = $this->athlete();
        // Sörens Fall vor dem Umbau: Baustein mit Titel „3×8“.
        $this->script = [[['plan_change', ['mode' => 'apply', 'steps' => [[
            'op' => 'set', 'session_id' => $tempo->id, 'sport' => 'run', 'type' => 'tempo_run',
            'workout' => 'schwelle_bloecke', 'title' => 'Schwelle 3×8 Minuten',
        ]]]]], 'Steht.'];

        $this->ask($user, 'Schwelle in Blöcken bitte');

        $s = $tempo->fresh();
        $this->assertTrue(CoachBlocks::titleFits($s->title, $s->steps), "Titel „{$s->title}“ passt nicht zum Ablauf.");
        $this->assertStringNotContainsString('3×8', $s->title);
    }

    public function test_a_title_change_keeps_the_own_blocks(): void
    {
        [$user, $tempo] = $this->athlete();
        $this->script = [
            [['plan_change', ['mode' => 'apply', 'steps' => [['op' => 'set', 'session_id' => $tempo->id, 'sport' => 'run', 'blocks' => self::soeren()]]]]],
            'Steht.',
        ];
        $this->ask($user, '3×8 min bei 4:12-4:17, 2 min Pause');
        $steps = $tempo->fresh()->steps;

        $this->script = [
            [['plan_change', ['mode' => 'apply', 'steps' => [['op' => 'set', 'session_id' => $tempo->id, 'sport' => 'run', 'title' => 'Sörens Schwelle']]]]],
            'Umbenannt.',
        ];
        $this->ask($user, 'Nenn sie Sörens Schwelle');

        $this->assertSame('Sörens Schwelle', $tempo->fresh()->title);
        $this->assertEquals($steps, $tempo->fresh()->steps);
    }

    public function test_a_proposal_with_blocks_is_built_on_accept(): void
    {
        [$user, $tempo] = $this->athlete();
        $this->script = [[['plan_change', ['mode' => 'propose', 'steps' => [[
            'op' => 'set', 'session_id' => $tempo->id, 'sport' => 'run', 'blocks' => self::soeren(), 'reason' => 'Kürzere Blöcke halten das Tempo sauberer.',
        ]]]]], 'Mein Vorschlag steht unten.'];

        $this->ask($user, 'Die 2×12 waren zu lang, was meinst du?');

        $this->assertNull($tempo->fresh()->steps, 'Ein Vorschlag ändert nichts');
        $rec = SessionRecommendation::firstOrFail();
        $this->assertNotEmpty($rec->after['blocks']);
        $this->assertCount(4, $rec->previewSteps(), 'Einlaufen, Block, Pause, Auslaufen');

        $rec->accept();
        $s = $tempo->fresh();
        $this->assertSame(3, (int) self::work($s)[0]['repetitions']);
        $this->assertSame('4:12–4:17', self::work($s)[0]['pace_target']);
    }

    public function test_title_check_reads_repetitions_and_length(): void
    {
        $steps = [['type' => 'work', 'repetitions' => 3, 'duration_min' => 8], ['type' => 'rest', 'repetitions' => 3, 'duration_min' => 2]];
        $this->assertTrue(CoachBlocks::titleFits('3×8 min Schwelle', $steps));
        $this->assertTrue(CoachBlocks::titleFits('Schwelle 3 x 8 Minuten', $steps));
        $this->assertFalse(CoachBlocks::titleFits('2×12 Schwelle', $steps));
        $this->assertTrue(CoachBlocks::titleFits('Tempolauf', $steps));
        $this->assertTrue(CoachBlocks::titleFits('8×400 m', [['type' => 'work', 'repetitions' => 8, 'distance_m' => 400]]));
    }
}
