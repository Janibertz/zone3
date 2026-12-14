<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\CoachCheckin;
use App\Models\CoachMessage;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\SessionRecommendation;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Coach\CheckinText;
use App\Services\Coach\CoachCheckins;
use App\Services\Coach\CoachPatterns;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Stufe 5 des neuen Coaches (14.12.2026): er meldet sich von selbst. Der Code
 * entscheidet wann (drei Tage still, zwei Tage vor einem Rennen, harte Einheit
 * verpasst), das Modell schreibt nur den Text, und der Plan bleibt, wie er ist.
 */
class CoachStageFiveTest extends TestCase
{
    use RefreshDatabase;

    /** Ein Donnerstag. */
    private const TODAY = '2026-12-03';

    private array $openai   = [];
    private array $telegram = [];
    private array $script   = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::TODAY . ' 10:07:00');
        config([
            'services.openai.api_key'     => 'test',
            'services.telegram.bot_token' => 'test-token',
        ]);

        Http::fake([
            'api.openai.com/v1/chat/completions' => function (Request $r) {
                $this->openai[] = $r->data();

                return Http::response([
                    'choices' => [['message' => ['role' => 'assistant', 'content' => array_shift($this->script) ?? 'Hey Testa, bei dir war es ein paar Tage ruhig. Alles okay bei dir?'], 'finish_reason' => 'stop']],
                    'usage'   => ['prompt_tokens' => 50, 'completion_tokens' => 20, 'total_tokens' => 70],
                ]);
            },
            'api.telegram.org/*' => function (Request $r) {
                $this->telegram[] = $r->data();

                return Http::response(['ok' => true, 'result' => ['message_id' => 1]]);
            },
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function athlete(array $user = []): User
    {
        $user = User::factory()->onboarded()->create(array_merge([
            'name' => 'Testa Läuferin', 'ai_coach_consent_at' => now(), 'telegram_chat_id' => (string) random_int(1000, 999999),
        ], $user));
        RunnerProfile::create([
            'user_id' => $user->id, 'threshold_speed' => 4.5,
            'weekly_availability' => collect(CoachPatterns::DAY_KEYS)->mapWithKeys(fn ($k) => [$k => ['available' => true, 'duration_min' => 60]])->all(),
        ]);

        return $user->fresh();
    }

    private function plan(User $user, string $raceDate = '2027-04-11'): TrainingPlan
    {
        $event = Event::create([
            'user_id' => $user->id, 'name' => 'Halbmarathon Hannover', 'event_date' => $raceDate,
            'race_distance' => 'half_marathon', 'target_time_hours' => 1, 'target_time_minutes' => 45, 'priority' => 'A',
        ]);

        return TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);
    }

    private function addSession(User $user, ?TrainingPlan $plan, string $date, string $type, string $status = 'planned', array $attrs = []): TrainingSession
    {
        return TrainingSession::create(array_merge([
            'user_id' => $user->id, 'training_plan_id' => $plan?->id, 'planned_date' => $date, 'type' => $type,
            'title' => match ($type) { 'interval' => 'Intervalle 5 × 1000 m', 'long_run' => 'Langer Lauf', default => 'Locker' },
            'distance_km' => 8, 'duration_min' => 45, 'status' => $status, 'intensity' => $type === 'easy_run' ? 'low' : 'high',
        ], $attrs));
    }

    private function workout(User $user, string $date, string $type = 'Run', int $seconds = 2700): Activity
    {
        return Activity::create([
            'user_id' => $user->id, 'garmin_activity_id' => random_int(1, 9999999), 'source' => 'garmin',
            'name' => 'Lauf', 'type' => $type, 'start_date' => "{$date} 18:00:00",
            'distance' => 8000, 'moving_time' => $seconds, 'elapsed_time' => $seconds, 'average_speed' => 2.9,
        ]);
    }

    /** Mo bis Mi verpasst, zuletzt am Samstag gelaufen. */
    private function quietAthlete(array $user = []): User
    {
        $user = $this->athlete($user);
        $plan = $this->plan($user);
        foreach (['2026-11-30', '2026-12-01', '2026-12-02'] as $d) {
            $this->addSession($user, $plan, $d, 'easy_run', TrainingSession::STATUS_MISSED);
        }
        $this->addSession($user, $plan, '2026-12-05', 'easy_run');
        $this->workout($user, '2026-11-28');

        return $user;
    }

    private function checkins(): CoachCheckins
    {
        return app(CoachCheckins::class);
    }

    // ── a) Drei Tage still ──────────────────────────────────────────────

    public function test_three_quiet_days_despite_the_plan_bring_one_question(): void
    {
        $user = $this->quietAthlete();
        $before = TrainingSession::orderBy('id')->get(['id', 'status', 'type', 'planned_date'])->toArray();

        $row = $this->checkins()->runFor($user);

        $this->assertNotNull($row);
        $this->assertSame('quiet', $row->kind);
        $this->assertSame('2026-11-28', $row->ref);
        $this->assertSame(CoachCheckin::STATUS_SENT, $row->status);
        $message = CoachMessage::find($row->coach_message_id);
        $this->assertSame('assistant', $message->role);
        $this->assertNull($message->actions);
        $this->assertCount(1, $this->telegram);
        $this->assertStringContainsString('ruhig', $this->telegram[0]['text']);
        $this->assertSame('coach_checkin', \App\Models\AiLog::latest('id')->value('call_type'));
        $this->assertSame($before, TrainingSession::orderBy('id')->get(['id', 'status', 'type', 'planned_date'])->toArray(), 'Der Coach ändert nichts.');

        // Dieselbe Stille fragt er nur einmal.
        Carbon::setTestNow('2026-12-04 10:07:00');
        $this->assertNull($this->checkins()->next($user->fresh()));
    }

    public function test_a_run_in_the_three_days_or_a_reason_means_no_question(): void
    {
        $user = $this->quietAthlete();
        $this->workout($user, '2026-12-01');
        $this->assertNull($this->checkins()->next($user));

        $walker = $this->quietAthlete();
        $this->workout($walker, '2026-12-01', 'Walk');
        $this->assertSame('quiet', $this->checkins()->next($walker)['kind'], 'Ein Spaziergang ist kein Training.');

        $skipped = $this->quietAthlete();
        TrainingSession::where('user_id', $skipped->id)->whereDate('planned_date', '2026-12-01')->update(['status' => 'skipped', 'skip_reason' => 'Arbeit']);
        TrainingSession::where('user_id', $skipped->id)->whereDate('planned_date', '2026-12-02')->update(['status' => 'skipped']);
        $this->assertNull($this->checkins()->next($skipped), 'Wer ausgelassen hat, hat es Zone3 schon gesagt.');

        $paused = $this->quietAthlete();
        $paused->runnerProfile->update(['training_paused_from' => '2026-11-30', 'training_paused_until' => '2026-12-02', 'training_pause_reason' => 'Urlaub']);
        $this->assertNull($this->checkins()->next($paused->fresh()));
    }

    public function test_one_missed_session_is_not_enough(): void
    {
        $user = $this->athlete();
        $plan = $this->plan($user);
        $this->addSession($user, $plan, '2026-12-01', 'easy_run', TrainingSession::STATUS_MISSED);
        $this->addSession($user, $plan, '2026-12-02', 'rest', 'planned');

        $this->assertNull($this->checkins()->next($user));
    }

    // ── Grenzen ─────────────────────────────────────────────────────────

    public function test_limits_switch_quiet_hours_pause_and_reach(): void
    {
        $user = $this->quietAthlete();
        $c = $this->checkins();

        $this->assertNull($c->blockedBecause($user));
        $this->assertSame('quiet_hours', $c->blockedBecause($user, CarbonImmutable::parse(self::TODAY . ' 21:15')));
        $this->assertSame('quiet_hours', $c->blockedBecause($user, CarbonImmutable::parse(self::TODAY . ' 07:30')));

        $user->update(['notify_coach_checkins' => false]);
        $this->assertSame('switched_off', $c->blockedBecause($user->fresh()));
        $user->update(['notify_coach_checkins' => true]);

        $user->update(['telegram_chat_id' => null, 'push_notifications_enabled' => false]);
        $this->assertSame('unreachable', $c->blockedBecause($user->fresh()));
        $user->update(['telegram_chat_id' => '4711']);

        $user->runnerProfile->update(['training_paused_from' => self::TODAY, 'training_paused_until' => '2026-12-10']);
        $this->assertSame('paused', $c->blockedBecause($user->fresh()));
        $user->runnerProfile->update(['training_paused_from' => null, 'training_paused_until' => null]);

        CoachCheckin::create(['user_id' => $user->id, 'kind' => 'race', 'ref' => '1', 'status' => 'sent', 'sent_at' => now()->subHours(2)]);
        $this->assertSame('day_limit', $c->blockedBecause($user->fresh()));

        CoachCheckin::query()->update(['sent_at' => now()->subDays(1)]);
        CoachCheckin::create(['user_id' => $user->id, 'kind' => 'race', 'ref' => '2', 'status' => 'sent', 'sent_at' => now()->subDays(3)]);
        CoachCheckin::create(['user_id' => $user->id, 'kind' => 'race', 'ref' => '3', 'status' => 'sent', 'sent_at' => now()->subDays(5)]);
        $this->assertSame('week_limit', $c->blockedBecause($user->fresh()));

        $this->assertNull($c->runFor($user->fresh()));
        $this->assertSame([], $this->openai, 'Gesperrt heißt: kein Modellaufruf.');
    }

    public function test_the_switch_is_saved_with_the_notification_settings(): void
    {
        $user = $this->athlete();
        $this->assertTrue($user->notify_coach_checkins, 'Standard an.');

        $this->actingAs($user)->patchJson(route('push.settings'), ['notify_coach_checkins' => false])->assertOk();

        $this->assertFalse($user->fresh()->notify_coach_checkins);
    }

    // ── b) Zwei Tage vor dem Rennen ─────────────────────────────────────

    public function test_two_days_before_a_race_the_coach_sends_the_race_plan(): void
    {
        $user = $this->athlete();
        $plan = $this->plan($user, '2026-12-05');
        $this->addSession($user, $plan, '2026-12-04', 'easy_run', 'planned', ['title' => 'Locker mit Steigerungen', 'distance_km' => 5]);
        $this->addSession($user, $plan, '2026-12-05', 'race_prep', 'planned', ['title' => 'Halbmarathon Hannover', 'distance_km' => 21.1]);
        $this->script = ['Testa, Samstag ist Renntag. Morgen nur locker. Lauf die ersten Kilometer bewusst ruhig an. Willst du noch etwas wissen?'];

        $row = $this->checkins()->runFor($user);

        $this->assertSame('race', $row->kind);
        $prompt = $this->openai[0]['messages'][1]['content'];
        $this->assertStringContainsString('Halbmarathon Hannover', $prompt);
        $this->assertStringContainsString('1:45:00', $prompt);
        $this->assertStringContainsString('Locker mit Steigerungen', $prompt);
        $this->assertStringContainsString('Keine Tipps zu Essen', $prompt);
    }

    // ── c) Harte Einheit verpasst ───────────────────────────────────────

    public function test_a_missed_interval_becomes_a_proposal_for_a_later_easy_day(): void
    {
        $user = $this->athlete();
        $plan = $this->plan($user);
        $this->workout($user, '2026-12-01');
        $this->addSession($user, $plan, '2026-12-01', 'easy_run', 'completed');
        $missed = $this->addSession($user, $plan, '2026-12-02', 'interval', TrainingSession::STATUS_MISSED, ['workout_variant' => 'vo2_1000']);
        $this->addSession($user, $plan, '2026-12-03', 'rest', 'planned');
        $easy = $this->addSession($user, $plan, '2026-12-04', 'easy_run', 'planned', ['duration_min' => 50]);
        $this->addSession($user, $plan, '2026-12-05', 'rest', 'planned');
        $this->addSession($user, $plan, '2026-12-06', 'long_run', 'planned', ['distance_km' => 16, 'duration_min' => 100]);
        $this->script = ['Testa, die Intervalle vom Mittwoch sind ausgefallen. Mein Vorschlag: Freitag statt des lockeren Laufs. Du entscheidest.'];

        $row = $this->checkins()->runFor($user);

        $this->assertSame('missed_hard', $row->kind);
        $this->assertSame((string) $missed->id, $row->ref);
        $rec = SessionRecommendation::find($row->recommendation_id);
        $this->assertSame($easy->id, $rec->training_session_id);
        $this->assertSame(SessionRecommendation::SOURCE_COACH, $rec->source);
        $this->assertSame('interval', $rec->after['type']);
        $this->assertSame('vo2_1000', $rec->after['workout_variant']);
        $this->assertSame('easy_run', $easy->fresh()->type, 'Nur ein Vorschlag, nichts geändert.');
        $this->assertNull($easy->fresh()->pinned_at);

        $actions = CoachMessage::find($row->coach_message_id)->actions;
        $this->assertSame('proposal', $actions[0]['type']);
        $this->assertSame($rec->id, $actions[0]['recommendation_id']);
        $this->assertGreaterThanOrEqual(2, count($this->telegram), 'Nachricht und Vorschlag mit Knöpfen.');

        $this->assertTrue($rec->accept());
        $this->assertSame('interval', $easy->fresh()->type);
    }

    public function test_no_proposal_next_to_a_long_run_or_hard_day_or_across_the_week(): void
    {
        $user = $this->athlete();
        $plan = $this->plan($user);
        $this->workout($user, '2026-12-01');
        $this->addSession($user, $plan, '2026-12-02', 'interval', TrainingSession::STATUS_MISSED, ['workout_variant' => 'vo2_1000']);
        $this->addSession($user, $plan, '2026-12-05', 'easy_run', 'planned');
        $this->addSession($user, $plan, '2026-12-06', 'long_run', 'planned');

        $this->assertNull($this->checkins()->missedHard($user, CarbonImmutable::parse(self::TODAY)), 'Samstag liegt neben dem langen Lauf.');

        // Montag: die verpasste Einheit vom Samstag davor wird nicht nachgeholt.
        Carbon::setTestNow('2026-12-07 10:07:00');
        $this->addSession($user, $plan, '2026-12-05', 'tempo_run', TrainingSession::STATUS_MISSED, ['workout_variant' => 'schwelle_bloecke']);
        $this->addSession($user, $plan, '2026-12-09', 'easy_run', 'planned');
        $this->assertNull($this->checkins()->missedHard($user, CarbonImmutable::parse('2026-12-07')));
    }

    // ── Text ────────────────────────────────────────────────────────────

    public function test_a_text_that_claims_a_change_goes_back_once(): void
    {
        $user = $this->quietAthlete();
        $this->script = [
            'Testa, ich habe dir den Plan für morgen angepasst. Alles okay?',
            'Testa, bei dir war es ein paar Tage still. Ist alles okay?',
        ];

        $row = $this->checkins()->runFor($user);

        $this->assertCount(2, $this->openai);
        $this->assertStringContainsString('behauptet eine Änderung', end($this->openai)['messages'][3]['content']);
        $this->assertStringContainsString('still', CoachMessage::find($row->coach_message_id)->content);
    }

    public function test_two_bad_texts_send_nothing_and_count_an_attempt(): void
    {
        $user = $this->quietAthlete();
        $this->script = ['Mach weiter so 💪', 'Mach weiter so 💪'];

        $this->assertNull($this->checkins()->runFor($user));

        $this->assertSame(0, CoachMessage::count());
        $this->assertSame([], $this->telegram);
        $row = CoachCheckin::first();
        $this->assertSame(1, $row->attempts);
        $this->assertSame(CoachCheckin::STATUS_PENDING, $row->status);
    }

    public function test_the_check_catches_numbers_and_missing_questions(): void
    {
        $this->assertContains('endet ohne Frage', CheckinText::problems('quiet', 'Hey Testa, es war ruhig bei dir.'));
        $this->assertNotEmpty(CheckinText::problems('quiet', 'Hey Testa, 3 Tage ohne Lauf. Alles okay?'));
        $this->assertSame([], CheckinText::problems('quiet', 'Hey Testa, bei dir war es still. Alles okay?'));
    }

    public function test_the_command_queues_only_who_is_due(): void
    {
        $due  = $this->quietAthlete();
        $calm = $this->athlete(['email' => 'ruhig@example.org']);

        $this->artisan('coach:check-ins', ['--dry-run' => true])
            ->expectsOutputToContain("{$due->id}: quiet")
            ->expectsOutputToContain('1 Athleten dran.')
            ->assertSuccessful();
    }
}
