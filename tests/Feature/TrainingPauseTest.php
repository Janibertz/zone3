<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingSession;
use App\Models\User;
use App\Models\WellbeingEntry;
use App\Services\AI\CoachChatService;
use App\Services\PlanContextBuilder;
use App\Services\ReturnToRunService;
use App\Services\TelegramBriefing;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Krank ist krank, Pause ist Pause.
 *
 * Gemeldet am 25.10.2026: Wellbeing „krank", Notiz „Weisheitszahn-OP" —
 * und die Tagesempfehlung lautete „Sehr lockerer Wiedereinstieg, 3,5 km".
 * Im Coach-Chat „zwei Wochen Laufpause" gesagt, der Coach verstand es und
 * merkte es sich als Notiz; die Empfehlung blieb trotzdem.
 *
 * Drei Ursachen: der Empfehlungs-Prompt sah weder „krank" noch die Notiz,
 * die Wiedereinstiegs-Erkennung meldete am Tag der OP Stufe 1, und eine
 * Notiz wirkt auf nichts. Diese Tests halten fest, dass beides jetzt ohne
 * KI entschieden wird.
 */
class TrainingPauseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-25 08:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function athlete(): User
    {
        $user = User::factory()->create(['onboarding_completed_at' => now(), 'name' => 'Jan Tester']);
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.5]);

        return $user->refresh();
    }

    private function wellbeing(User $user, bool $sick = false, ?string $notes = null): WellbeingEntry
    {
        return WellbeingEntry::create([
            'user_id' => $user->id, 'date' => now()->toDateString(),
            'energy_level' => 5, 'mood' => 5, 'sleep_quality' => 5, 'muscle_soreness' => 3, 'stress_level' => 4,
            'is_sick' => $sick, 'is_injured' => false, 'notes' => $notes,
        ]);
    }

    private function runTool(User $user, string $tool, array $args): array
    {
        $method = new \ReflectionMethod(CoachChatService::class, 'executeCoachTool');

        return $method->invoke(app(CoachChatService::class), $user->fresh(), $tool, $args);
    }

    private function plannedOn(User $user, string $date): int
    {
        // Über den Query Builder, damit planned_date wie unter MySQL nur ein Datum ist.
        return DB::table('training_sessions')->insertGetId([
            'user_id' => $user->id, 'planned_date' => $date, 'type' => 'easy_run', 'title' => 'Lockerer Lauf',
            'description' => '', 'intensity' => 'low', 'status' => 'planned', 'sort_order' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // ── Krank ────────────────────────────────────────────────────────────

    /** Kein Modellaufruf: Http::preventStrayRequests() würde ihn abbrechen. */
    public function test_a_sick_check_in_gets_a_rest_day_without_asking_the_model(): void
    {
        $user = $this->athlete();
        $this->wellbeing($user, sick: true, notes: 'Weisheitszahn-OP');

        $rec = $this->actingAs($user)->getJson(route('ai.recommendation.today'))->assertOk()->json('recommendation');

        $this->assertSame('rest', $rec['type']);
        $this->assertSame(0, $rec['distance_km']);
    }

    /** Auch eine schon gespeicherte Laufempfehlung von heute früh zählt nicht mehr. */
    public function test_a_cached_run_does_not_survive_a_sick_check_in(): void
    {
        $user  = $this->athlete();
        $entry = $this->wellbeing($user, sick: true);
        $user->runnerProfile->update([
            'today_recommendation' => json_encode(['type' => 'easy_run', 'title' => 'Sehr lockerer Wiedereinstieg']),
            'recommendation_date' => now()->toDateString(), 'recommendation_wellbeing_id' => $entry->id,
        ]);

        $this->actingAs($user)->getJson(route('ai.recommendation.today'))
            ->assertJsonPath('recommendation.type', 'rest');
    }

    /** Am Tag der Krankmeldung steigt niemand wieder ein. */
    public function test_no_comeback_step_on_a_sick_day(): void
    {
        $user = $this->athlete();
        foreach ([3, 5, 7, 9] as $i => $daysAgo) {
            $user->activities()->create([
                'strava_id' => 700 + $i, 'name' => 'Lauf', 'type' => 'Run', 'distance' => 8000,
                'moving_time' => 2700, 'elapsed_time' => 2700, 'start_date' => now()->subDays($daysAgo),
            ]);
        }
        $this->wellbeing($user, sick: true);

        $this->assertNull(app(ReturnToRunService::class)->statusFor($user->refresh()));
    }

    // ── Pause aus dem Coach-Chat ─────────────────────────────────────────

    public function test_the_coach_pauses_training_and_skips_the_sessions(): void
    {
        $user   = $this->athlete();
        $inside = $this->plannedOn($user, '2026-10-30');
        $after  = $this->plannedOn($user, '2026-11-09');

        $result = $this->runTool($user, 'pause_training', ['until' => '2026-11-08', 'reason' => 'Weisheitszahn-OP']);

        $this->assertSame('training_paused', $result['action']['type']);
        $this->assertSame('skipped', TrainingSession::find($inside)->status);
        $this->assertSame('planned', TrainingSession::find($after)->status, 'Nach der Pause bleibt der Plan stehen');

        $profile = $user->runnerProfile->fresh();
        $this->assertTrue($profile->isPausedOn('2026-11-08'));
        $this->assertFalse($profile->isPausedOn('2026-11-09'));
    }

    /** Während der Pause gibt es keine Laufempfehlung — auch bei bestem Wellbeing. */
    public function test_a_paused_athlete_gets_rest_even_when_feeling_fine(): void
    {
        $user = $this->athlete();
        $this->runTool($user, 'pause_training', ['until' => '2026-11-08', 'reason' => 'Weisheitszahn-OP']);
        $this->wellbeing($user);

        $rec = $this->actingAs($user)->getJson(route('ai.recommendation.today'))->json('recommendation');

        $this->assertSame('rest', $rec['type']);
        $this->assertStringContainsString('Trainingspause bis 08.11.', $rec['title']);
        $this->assertStringContainsString('Weisheitszahn-OP', $rec['title']);
    }

    /** Die nächste Neuberechnung darf keine Einheiten in die Pause schreiben. */
    public function test_pause_days_are_blocked_for_the_plan(): void
    {
        $user  = $this->athlete();
        $event = Event::create([
            'user_id' => $user->id, 'name' => 'Halbmarathon Hannover', 'event_date' => now()->addDays(120),
            'race_distance' => 'half_marathon', 'priority' => 'A', 'target_time_hours' => 1, 'target_time_minutes' => 29,
        ]);
        $this->runTool($user, 'pause_training', ['until' => '2026-10-27']);

        $context = app(PlanContextBuilder::class)->build($user->refresh(), $event);

        $this->assertFalse($context->availabilityOverrides['2026-10-25']['available']);
        $this->assertFalse($context->availabilityOverrides['2026-10-27']['available']);
        $this->assertArrayNotHasKey('2026-10-28', $context->availabilityOverrides);
    }

    public function test_ending_the_pause_early(): void
    {
        $user = $this->athlete();
        $this->runTool($user, 'pause_training', ['until' => '2026-11-08']);

        $this->runTool($user, 'end_training_pause', []);

        $this->assertFalse($user->runnerProfile->fresh()->isPausedOn());
    }

    // ── Eine Pause hat einen Anfang (04.12.2026) ─────────────────────────

    public function test_a_pause_starts_today_and_an_extension_keeps_the_start(): void
    {
        $user = $this->athlete();
        $this->runTool($user, 'pause_training', ['until' => '2026-10-28', 'reason' => 'Urlaub']);

        $profile = $user->runnerProfile->fresh();
        $this->assertSame('2026-10-25', $profile->training_paused_from->toDateString());
        $this->assertFalse($profile->isPausedOn('2026-10-24'), 'Vor ihrem Anfang läuft keine Pause');
        $this->assertTrue($profile->isPausedOn('2026-10-25'));

        // Zwei Tage später verlängert: der Anfang bleibt.
        Carbon::setTestNow('2026-10-27 08:00:00');
        $this->runTool($user, 'pause_training', ['until' => '2026-11-02', 'reason' => 'Urlaub']);
        $profile = $user->runnerProfile->fresh();
        $this->assertSame('2026-10-25', $profile->training_paused_from->toDateString());
        $this->assertSame('2026-11-02', $profile->training_paused_until->toDateString());

        // Eine neue Pause nach dem Ende der alten beginnt neu.
        Carbon::setTestNow('2026-11-10 08:00:00');
        $this->runTool($user, 'pause_training', ['until' => '2026-11-12']);
        $profile = $user->runnerProfile->fresh();
        $this->assertSame('2026-11-10', $profile->training_paused_from->toDateString());
        $this->assertFalse($profile->isPausedOn('2026-11-02'), 'Die alte Pause ist ersetzt');
    }

    /** Früher beendet: die Pause endete gestern, ihre Tage bleiben als Pause sichtbar. */
    public function test_a_pause_ended_early_keeps_the_days_it_lasted(): void
    {
        $user = $this->athlete();
        $this->runTool($user, 'pause_training', ['until' => '2026-11-08', 'reason' => 'Erkältung']);

        Carbon::setTestNow('2026-10-28 08:00:00');
        $result = $this->runTool($user, 'end_training_pause', []);
        $this->assertSame('training_resumed', $result['action']['type']);

        $profile = $user->runnerProfile->fresh();
        $this->assertFalse($profile->isPausedOn());
        $this->assertTrue($profile->isPausedOn('2026-10-27'));
        $this->assertSame(['2026-10-25', '2026-10-27', 'Erkältung'], [
            $profile->pauseSpan()['from']->toDateString(), $profile->pauseSpan()['until']->toDateString(), $profile->pauseSpan()['reason'],
        ]);

        // Ein zweites Beenden findet keine Pause mehr.
        $again = $this->runTool($user, 'end_training_pause', []);
        $this->assertNull($again['action']);
        $this->assertSame('2026-10-27', $user->runnerProfile->fresh()->training_paused_until->toDateString());

        // Der Plan darf ab heute wieder schreiben.
        $event = Event::create([
            'user_id' => $user->id, 'name' => 'Halbmarathon Hannover', 'event_date' => now()->addDays(120),
            'race_distance' => 'half_marathon', 'priority' => 'A',
        ]);
        $context = app(PlanContextBuilder::class)->build($user->refresh(), $event);
        $this->assertArrayNotHasKey('2026-10-28', $context->availabilityOverrides);
    }

    /** Am selben Tag gesetzt und beendet: von der Pause bleibt nichts. */
    public function test_a_pause_ended_on_its_first_day_leaves_nothing(): void
    {
        $user = $this->athlete();
        $this->runTool($user, 'pause_training', ['until' => '2026-11-08', 'reason' => 'Erkältung']);
        $this->runTool($user, 'end_training_pause', []);

        $profile = $user->runnerProfile->fresh();
        $this->assertNull($profile->training_paused_from);
        $this->assertNull($profile->training_paused_until);
        $this->assertNull($profile->training_pause_reason);
        $this->assertNull($profile->pauseSpan());
    }

    /** Eine Zeile von vor dem 04.12.2026 kennt keinen Anfang und verhält sich wie bisher. */
    public function test_a_pause_without_a_start_behaves_as_before(): void
    {
        $user = $this->athlete();
        $user->runnerProfile->update(['training_paused_until' => '2026-10-27']);

        $profile = $user->runnerProfile->fresh();
        $this->assertTrue($profile->isPausedOn());
        $this->assertTrue($profile->isPausedOn('2026-10-01'));
        $this->assertFalse($profile->isPausedOn('2026-10-28'));
        $this->assertSame('2026-10-27', $profile->pauseSpan()['from']->toDateString(), 'Ohne Anfang zeigt nur der letzte Tag „Pause“');
    }

    /** Die Migration findet den Anfang im Bestand: Krankheit, Coach-Nachricht, sonst vorsichtig. */
    public function test_the_migration_finds_the_start_of_existing_pauses(): void
    {
        $ill = $this->athlete();
        $ill->runnerProfile->update(['training_paused_until' => '2026-10-27', 'illness_pause_from' => '2026-10-20', 'illness_pause_until' => '2026-10-27']);

        $told = $this->athlete();
        $told->runnerProfile->update(['training_paused_until' => '2026-11-08']);
        DB::table('coach_messages')->insert([
            ['user_id' => $told->id, 'role' => 'assistant', 'content' => 'Pause gespeichert.', 'actions' => json_encode([['type' => 'training_paused', 'label' => 'Pause']]), 'created_at' => '2026-10-22 10:00:00'],
            ['user_id' => $told->id, 'role' => 'assistant', 'content' => 'Alles klar.', 'actions' => json_encode([['type' => 'memory', 'label' => 'Gemerkt']]), 'created_at' => '2026-10-24 10:00:00'],
        ]);

        $running = $this->athlete();
        $running->runnerProfile->update(['training_paused_until' => '2026-11-08']);

        $past = $this->athlete();
        $past->runnerProfile->update(['training_paused_until' => '2026-09-10']);

        $none = $this->athlete();

        \Illuminate\Support\Facades\Schema::table('runner_profiles', fn ($t) => $t->dropColumn('training_paused_from'));
        (require database_path('migrations/2026_12_04_235000_add_the_start_of_a_training_pause.php'))->up();

        $from = fn (User $u) => $u->runnerProfile->fresh()->training_paused_from?->toDateString();
        $this->assertSame('2026-10-20', $from($ill));
        $this->assertSame('2026-10-22', $from($told));
        $this->assertSame('2026-10-25', $from($running), 'Laufende Pause ohne Hinweis: ab heute');
        $this->assertSame('2026-09-10', $from($past), 'Vergangene Pause ohne Hinweis: nur ihr letzter Tag');
        $this->assertNull($from($none));
    }

    public function test_a_pause_in_the_past_is_refused(): void
    {
        $user = $this->athlete();

        $result = $this->runTool($user, 'pause_training', ['until' => '2026-10-20']);

        $this->assertNull($result['action']);
        $this->assertNull($user->runnerProfile->fresh()->training_paused_until);
    }

    public function test_the_telegram_briefing_names_the_pause(): void
    {
        $user = $this->athlete();
        $this->runTool($user, 'pause_training', ['until' => '2026-11-08', 'reason' => 'Weisheitszahn-OP']);

        $text = app(TelegramBriefing::class)->today($user->refresh(), morning: true);

        $this->assertStringContainsString('Trainingspause bis 08.11. (Weisheitszahn-OP)', $text);
    }
}
