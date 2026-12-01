<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\AppSetting;
use App\Models\CoachMessage;
use App\Models\MemoryEntry;
use App\Models\RunnerProfile;
use App\Models\SessionMove;
use App\Models\SettingProposal;
use App\Models\TrainingSession;
use App\Models\User;
use App\Models\WeeklyReview;
use App\Services\AI\CoachChatService;
use App\Services\Coach\CoachMemory;
use App\Services\Coach\CoachPatterns;
use App\Services\Coach\MemoryCleanup;
use App\Services\Coach\SettingProposals;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Stufe 4 des neuen Coaches (01.12.2026): Lernen. Muster aus den Daten
 * (ohne KI, ohne Strava-only), Einstellungsvorschläge mit Annehmen/Ablehnen
 * ab dem nächsten Montag, Wochenrückblick Sonntagnacht, wöchentliches
 * Aufräumen des Gedächtnisses und das Aufzeichnen von Verschiebungen.
 */
class CoachStageFourTest extends TestCase
{
    use RefreshDatabase;

    /** Ein Dienstag. */
    private const TODAY = '2026-12-01';

    private array $openai   = [];
    private array $telegram = [];
    private array $script   = [];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::TODAY . ' 09:00:00');
        config([
            'services.openai.api_key'     => 'test',
            'services.openai.coach_tools' => 'v2',
            'services.telegram.bot_token' => 'test-token',
        ]);
        AppSetting::set('coach_engine', 'chat');
        AppSetting::set('coach_memory', 'v3');

        Http::fake([
            'api.openai.com/v1/chat/completions' => function (Request $r) {
                $this->openai[] = $r->data();

                return Http::response([
                    'choices' => [['message' => ['role' => 'assistant', 'content' => array_shift($this->script) ?? 'Alles klar.'], 'finish_reason' => 'stop']],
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
        $user = User::factory()->onboarded()->create(array_merge(['name' => 'Testa Läuferin'], $user));
        RunnerProfile::create([
            'user_id' => $user->id, 'threshold_speed' => 4.5,
            'weekly_availability' => collect(CoachPatterns::DAY_KEYS)->mapWithKeys(fn ($k) => [$k => ['available' => true, 'duration_min' => 60]])->all(),
        ]);

        return $user;
    }

    private function plannedOn(User $user, string $date, string $status = 'completed', array $attrs = []): TrainingSession
    {
        return TrainingSession::create(array_merge([
            'user_id' => $user->id, 'planned_date' => $date, 'type' => 'easy_run', 'title' => 'Locker',
            'distance_km' => 8, 'duration_min' => 45, 'status' => $status, 'intensity' => 'low',
        ], $attrs));
    }

    /** Acht Wochen bis gestern: Mo, Mi, Fr, So je eine Einheit; mittwochs fällt sie in vier Wochen aus. */
    private function wednesdaysMissed(User $user): void
    {
        $monday = CarbonImmutable::parse(self::TODAY)->startOfWeek()->subWeeks(8);
        for ($w = 0; $w < 8; $w++) {
            foreach ([0, 2, 4, 6] as $d) {
                $date   = $monday->addWeeks($w)->addDays($d);
                $missed = $d === 2 && $w % 2 === 0;
                $this->plannedOn($user, $date->toDateString(), $missed ? 'skipped' : 'completed');
            }
        }
    }

    private function activity(User $user, string $date, float $km, float $mps, array $attrs = []): Activity
    {
        return Activity::create(array_merge([
            'user_id' => $user->id, 'garmin_activity_id' => random_int(1, 9999999), 'source' => 'garmin',
            'name' => 'Lauf', 'type' => 'Run', 'start_date' => "{$date} 18:00:00",
            'distance' => $km * 1000, 'moving_time' => (int) ($km * 1000 / $mps), 'elapsed_time' => (int) ($km * 1000 / $mps), 'average_speed' => $mps,
        ], $attrs));
    }

    // ── Muster ──────────────────────────────────────────────────────────

    public function test_a_weekday_that_keeps_falling_out_is_a_pattern(): void
    {
        $user = $this->athlete();
        $this->wednesdaysMissed($user);

        $days = app(CoachPatterns::class)->skipDays($user);

        $this->assertCount(1, $days);
        $this->assertSame('wednesday', $days[0]['key']);
        $this->assertSame(4, $days[0]['missed']);
        $this->assertSame(8, $days[0]['total']);
    }

    public function test_illness_a_whole_week_off_or_spread_misses_are_no_weekday_pattern(): void
    {
        $user = $this->athlete();
        $monday = CarbonImmutable::parse(self::TODAY)->startOfWeek()->subWeeks(8);
        for ($w = 0; $w < 8; $w++) {
            foreach ([0, 2, 4, 6] as $d) {
                $date = $monday->addWeeks($w)->addDays($d)->toDateString();
                // Drei Wochen ganz ausgefallen (Pause), dazu Mittwochs zweimal krank.
                $status = $w < 3 || ($d === 2 && in_array($w, [4, 6], true)) ? 'skipped' : 'completed';
                $this->plannedOn($user, $date, $status, $d === 2 && $w >= 4 ? ['skip_reason' => 'krank'] : []);
            }
        }

        $this->assertSame([], app(CoachPatterns::class)->skipDays($user));
    }

    public function test_easy_runs_too_fast_count_only_without_strava_only_rows(): void
    {
        $user = $this->athlete();
        foreach (range(1, 6) as $i) {
            $date = CarbonImmutable::parse(self::TODAY)->subDays($i * 4)->toDateString();
            // 4:50/km — bei einer Schwelle von 4:30 viel zu schnell für locker.
            $a = $this->activity($user, $date, 8, 3.45);
            $this->plannedOn($user, $date, 'completed', ['activity_id' => $a->id]);
        }

        $found = app(CoachPatterns::class)->easyTooFast($user);
        $this->assertSame(6, $found['fast']);
        $this->assertSame('4:50', $found['median']);

        // Kommen dieselben Läufe nur von Strava, gibt es kein Muster.
        Activity::all()->each(fn ($a, $i) => $a->update(['garmin_activity_id' => null, 'source' => 'strava', 'strava_id' => 9000 + $i]));
        $this->assertNull(app(CoachPatterns::class)->easyTooFast($user->fresh()));
    }

    public function test_long_runs_cut_short_are_a_pattern(): void
    {
        $user = $this->athlete();
        foreach ([3, 10, 17, 24] as $i) {
            $date = CarbonImmutable::parse(self::TODAY)->subDays($i)->toDateString();
            $a = $this->activity($user, $date, $i === 24 ? 18 : 13, 2.9);
            $this->plannedOn($user, $date, 'completed', ['type' => 'long_run', 'activity_id' => $a->id, 'planned_snapshot' => ['distance_km' => 18]]);
        }

        $found = app(CoachPatterns::class)->longRunsShort($user);
        $this->assertSame(3, $found['short']);
        $this->assertSame(4, $found['total']);
        $this->assertSame(72, $found['pct']);
    }

    public function test_the_coach_sees_patterns_and_the_last_four_reviews(): void
    {
        $user = $this->athlete();
        $this->wednesdaysMissed($user);
        foreach (range(0, 5) as $w) {
            WeeklyReview::create(['user_id' => $user->id, 'week_start' => CarbonImmutable::parse(self::TODAY)->startOfWeek()->subWeeks($w + 1)->toDateString(), 'content' => "Rückblick {$w}"]);
        }

        $q = CoachMessage::create(['user_id' => $user->id, 'role' => 'user', 'content' => 'Wie lief meine Woche?', 'channel' => 'web']);
        (new \App\Jobs\CoachReplyJob($q->id))->handle(app(CoachChatService::class));

        $system = collect($this->openai[0]['messages'])->pluck('content')->implode("\n");
        $this->assertStringContainsString('MUSTER', $system);
        $this->assertStringContainsString('Mittwochs fällt das Training oft aus: 4 von 8', $system);
        $this->assertStringContainsString('Rückblick 0', $system);
        $this->assertStringContainsString('Rückblick 3', $system);
        $this->assertStringNotContainsString('Rückblick 4', $system);
    }

    // ── Einstellungsvorschläge ──────────────────────────────────────────

    public function test_a_pattern_becomes_one_proposal_a_week_with_telegram_buttons(): void
    {
        $user = $this->athlete(['telegram_chat_id' => 4711]);
        $this->wednesdaysMissed($user);
        $proposals = app(SettingProposals::class);

        $p = $proposals->proposeFor($user);
        $this->assertSame('Mittwoch aus deiner Trainingswoche nehmen?', $p->question);
        $this->assertSame(['day' => 'wednesday'], $p->payload);
        $this->assertSame("sp:accept:{$p->id}", $this->telegram[0]['reply_markup']['inline_keyboard'][0][0]['callback_data']);

        // Kein zweiter in derselben Woche, auch nach einem Nein.
        $this->assertNull($proposals->proposeFor($user));
        $proposals->reject($p);
        Carbon::setTestNow('2026-12-05 09:00:00');
        $this->assertNull($proposals->proposeFor($user));

        // Eine Woche später: der abgelehnte Tag kommt zwölf Wochen nicht wieder.
        Carbon::setTestNow('2026-12-08 09:00:00');
        $this->assertNull($proposals->proposeFor($user));
    }

    public function test_no_proposal_for_the_fixed_appointment_or_a_thin_week(): void
    {
        $user = $this->athlete();
        $this->wednesdaysMissed($user);
        $grid = $user->runnerProfile->weekly_availability;
        $grid['wednesday']['fixed'] = ['type' => 'interval', 'label' => 'Laufclub'];
        $user->runnerProfile->update(['weekly_availability' => $grid]);
        $this->assertNull(app(SettingProposals::class)->proposeFor($user->fresh()));

        $grid['wednesday']['fixed'] = null;
        foreach (['tuesday', 'thursday', 'saturday'] as $k) {
            $grid[$k]['available'] = false;
        }
        $user->runnerProfile->update(['weekly_availability' => $grid]);
        $this->assertNull(app(SettingProposals::class)->proposeFor($user->fresh()), 'vier Tage bleiben mindestens');
    }

    public function test_accepted_it_takes_effect_from_monday(): void
    {
        $user = $this->athlete();
        $this->wednesdaysMissed($user);
        $p = app(SettingProposals::class)->proposeFor($user);

        $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page->where('settingProposal.id', $p->id));
        $this->actingAs($user)->post(route('setting-proposals.accept', $p))->assertRedirect();
        $p->refresh();
        $this->assertSame('2026-12-07', $p->applies_from->toDateString());

        // Mittwoch: noch nichts umgesetzt.
        $this->assertSame(0, app(SettingProposals::class)->apply(CarbonImmutable::parse('2026-12-02')));
        $this->assertTrue($user->runnerProfile->fresh()->weekly_availability['wednesday']['available']);

        // Sonntag vor plan:write-week: umgesetzt.
        $this->assertSame(1, app(SettingProposals::class)->apply(CarbonImmutable::parse('2026-12-06')));
        $grid = $user->runnerProfile->fresh()->weekly_availability;
        $this->assertFalse($grid['wednesday']['available']);
        $this->assertSame(60, $grid['wednesday']['duration_min']);
        $this->assertNull(app(SettingProposals::class)::open($user));
    }

    public function test_accepted_on_a_sunday_waits_for_the_monday_after(): void
    {
        $user = $this->athlete();
        $this->wednesdaysMissed($user);
        $p = app(SettingProposals::class)->proposeFor($user);
        app(SettingProposals::class)->accept($p, CarbonImmutable::parse('2026-12-06'));

        $this->assertSame('2026-12-14', $p->fresh()->applies_from->toDateString());
    }

    public function test_the_telegram_buttons_decide(): void
    {
        $user = $this->athlete(['telegram_chat_id' => 4711]);
        $this->wednesdaysMissed($user);
        $p = app(SettingProposals::class)->proposeFor($user);

        $this->postJson('/telegram/webhook', [
            'update_id' => 991,
            'callback_query' => ['id' => 'cb1', 'data' => "sp:reject:{$p->id}", 'message' => ['message_id' => 5, 'chat' => ['id' => 4711, 'type' => 'private']], 'from' => ['id' => 4711]],
        ], ['X-Telegram-Bot-Api-Secret-Token' => app(\App\Services\TelegramClient::class)->webhookSecret()])->assertOk();

        $this->assertSame(SettingProposal::STATUS_REJECTED, $p->fresh()->status);
    }

    public function test_someone_elses_proposal_is_not_found(): void
    {
        $owner = $this->athlete();
        $this->wednesdaysMissed($owner);
        $p = app(SettingProposals::class)->proposeFor($owner);

        $this->actingAs($this->athlete())->post(route('setting-proposals.accept', $p))->assertNotFound();
        $this->assertTrue($p->fresh()->isOpen());
    }

    // ── Verschiebungen ──────────────────────────────────────────────────

    public function test_moves_are_recorded_with_who_moved(): void
    {
        $user = $this->athlete();
        $s = $this->plannedOn($user, '2026-12-02', 'planned');

        $this->actingAs($user)->patchJson(route('training-sessions.move', $s), ['date' => '2026-12-03'])->assertOk();
        $s->refresh()->update(['planned_date' => '2026-12-04']);

        $moves = SessionMove::orderBy('id')->get();
        $this->assertCount(2, $moves);
        $this->assertSame(['athlet', '2026-12-02', '2026-12-03'], [$moves[0]->source, $moves[0]->from_date->toDateString(), $moves[0]->to_date->toDateString()]);
        $this->assertSame('system', $moves[1]->source);

        // Ein erledigter Lauf, dessen Datum sich ändert, ist keine Verschiebung.
        $done = $this->plannedOn($user, '2026-11-29');
        $done->update(['planned_date' => '2026-11-28']);
        $this->assertSame(2, SessionMove::count());
    }

    // ── Wochenrückblick ─────────────────────────────────────────────────

    public function test_the_review_is_written_on_sunday_night_from_plan_chat_and_patterns_without_strava_only(): void
    {
        Carbon::setTestNow('2026-12-06 21:30:00');
        $user = $this->athlete();
        $a = $this->activity($user, '2026-12-02', 10, 3.0, ['name' => 'Garmin-Lauf']);
        $this->plannedOn($user, '2026-12-02', 'completed', ['activity_id' => $a->id, 'title' => 'Tempo', 'planned_snapshot' => ['title' => 'Tempo', 'distance_km' => 10]]);
        $this->plannedOn($user, '2026-12-04', 'skipped', ['title' => 'Locker', 'skip_reason' => 'keine Zeit']);
        $this->activity($user, '2026-12-05', 7, 3.0, ['name' => 'Nur-Strava-Lauf', 'garmin_activity_id' => null, 'source' => 'strava', 'strava_id' => 123]);
        CoachMessage::create(['user_id' => $user->id, 'role' => 'user', 'content' => 'Freitag war im Büro die Hölle los.', 'channel' => 'web']);
        $this->script = ["Gute Woche.\n\nFreitag fiel aus.\n\nNächste Woche locker anfangen."];

        $this->artisan('ai:weekly-review')->assertSuccessful();

        $review = WeeklyReview::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('2026-11-30', $review->week_start->toDateString());
        $prompt = collect($this->openai[0]['messages'])->pluck('content')->implode("\n");
        $this->assertStringContainsString('Freitag war im Büro die Hölle los.', $prompt);
        $this->assertStringContainsString('ausgelassen (keine Zeit)', $prompt);
        $this->assertStringContainsString('gelaufen 10,0 km von 10,0 km', $prompt);
        $this->assertStringNotContainsString('Nur-Strava-Lauf', $prompt);

        // Montag auf Heute, und auf der Gedächtnis-Seite zu löschen.
        Carbon::setTestNow('2026-12-07 08:00:00');
        $this->actingAs($user)->get('/dashboard')->assertInertia(fn ($page) => $page->where('weeklyReview.week_start', '2026-11-30'));
        $this->actingAs($user)->get(route('more.memory'))->assertInertia(fn ($page) => $page->where('reviews.0.id', $review->id)->where('reviews.0.read', true));
        $this->actingAs($user)->delete(route('more.memory.review.destroy', $review))->assertRedirect();
        $this->assertSame(0, WeeklyReview::count());
    }

    public function test_reviews_go_after_twelve_weeks(): void
    {
        $user = $this->athlete();
        WeeklyReview::create(['user_id' => $user->id, 'week_start' => '2026-09-01', 'content' => 'alt']);
        WeeklyReview::create(['user_id' => $user->id, 'week_start' => '2026-09-14', 'content' => 'neu genug']);

        $this->artisan('coach:prune-memories')->assertSuccessful();

        $this->assertSame(['neu genug'], WeeklyReview::pluck('content')->all());
    }

    // ── Aufräumen ───────────────────────────────────────────────────────

    public function test_the_coach_clears_duplicates_but_never_old_or_athlete_entries(): void
    {
        $user = $this->athlete();
        $old   = CoachMemory::remember($user, 'vorliebe', 'Läuft am liebsten morgens früh vor der Arbeit', 'chat')['entry'];
        $new   = CoachMemory::remember($user, 'vorliebe', 'Morgens vor der Arbeit laufen klappt am besten', 'telegram')['entry'];
        $mine  = CoachMemory::remember($user, 'vorliebe', 'Nie aufs Laufband', 'athlet')['entry'];
        $legacy = MemoryEntry::create(['user_id' => $user->id, 'kind' => 'alt', 'text' => 'Alte Notiz', 'source' => 'alt']);

        $this->script = [json_encode(['remove' => [
            ['id' => $old->id, 'keep' => $new->id, 'why' => 'doppelt'],
            ['id' => $mine->id, 'keep' => null, 'why' => 'veraltet'],
            ['id' => $legacy->id, 'keep' => null, 'why' => 'veraltet'],
        ]])];

        $this->assertSame(1, app(MemoryCleanup::class)->run($user->fresh()));

        $prompt = collect($this->openai[0]['messages'])->pluck('content')->implode("\n");
        $this->assertStringNotContainsString('Nie aufs Laufband', $prompt);
        $this->assertStringNotContainsString('Alte Notiz', $prompt);
        $this->assertSame($new->id, $old->fresh()->replaced_by);
        $this->assertNull($mine->fresh()->replaced_by);
        $this->assertEqualsCanonicalizing([$new->id, $mine->id, $legacy->id], CoachMemory::active($user)->pluck('id')->all());

        // Nichts Neues seitdem: kein zweiter Aufruf.
        $this->assertNull(app(MemoryCleanup::class)->run($user->fresh()));
        $this->assertCount(1, $this->openai);
    }

    public function test_a_broken_answer_changes_nothing(): void
    {
        $user = $this->athlete();
        CoachMemory::remember($user, 'vorliebe', 'Läuft gern im Wald', 'chat');
        CoachMemory::remember($user, 'lebensumstand', 'Zwei Kinder, wenig Zeit am Abend', 'chat');
        $this->script = ['Das sieht gut aus.'];

        $this->assertSame(0, app(MemoryCleanup::class)->run($user->fresh()));
        $this->assertSame(2, CoachMemory::active($user)->count());
    }
}
