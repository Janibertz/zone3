<?php

namespace Tests\Feature;

use App\Jobs\CalculateThresholdPaceJob;
use App\Models\Activity;
use App\Models\AiLog;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\User;
use App\Models\WellbeingEntry;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Paket 3 der Plattform-Analyse, Etappe 1 (04.12.2026).
 *
 * „Eine Route, die Geld ausgibt, gehört nie hinter GET“ steht seit dem
 * Abriss vom 09.10.2026 in CLAUDE.md — drei Abrufe taten es trotzdem: der
 * Tagesvorschlag, die Rennstrategie und die Rennanalyse schrieben beim
 * ersten GET ihren Text mit einem Modell. Ein Prefetch oder ein Crawler mit
 * Sitzung genügte. Jetzt liest GET nur (und sagt `pending`), geschrieben
 * wird per POST.
 *
 * Dazu: jeder Modellaufruf steht beim Athleten, für den er läuft. Die
 * Schwellenberechnung lief ohne Konto — sie fehlte in seinem KI-Log und in
 * seinem Tagesbudget.
 *
 * Heute ist Freitag, 04.12.2026.
 */
class NoModelBehindGetTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-12-04';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::TODAY . ' 09:00:00');
        CarbonImmutable::setTestNow(self::TODAY . ' 09:00:00');
        config(['services.openai.api_key' => 'test-key']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function fakeModel(string $content): void
    {
        Http::fake(['api.openai.com/*' => Http::response([
            'choices' => [['message' => ['content' => $content], 'finish_reason' => 'stop']],
            'usage'   => ['prompt_tokens' => 100, 'completion_tokens' => 40, 'total_tokens' => 140],
        ], 200)]);
    }

    /** Ohne Plan, mit Tagesform: der Tagesvorschlag käme vom Modell. */
    private function athlete(): User
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.4]);
        WellbeingEntry::create(['user_id' => $user->id, 'date' => self::TODAY, 'energy_level' => 7,
            'sleep_quality' => 7, 'muscle_soreness' => 3, 'stress_level' => 3, 'mood' => 7]);

        return $user->fresh();
    }

    private function race(User $user, int $daysFromNow): Event
    {
        return Event::create([
            'user_id' => $user->id, 'name' => 'Stadtlauf', 'event_date' => now()->addDays($daysFromNow)->toDateString(),
            'race_distance' => '10km', 'priority' => 'A', 'target_time_hours' => 0, 'target_time_minutes' => 50,
        ]);
    }

    // ── Tagesvorschlag ───────────────────────────────────────────────────

    public function test_reading_the_daily_suggestion_never_calls_a_model(): void
    {
        $user = $this->athlete();
        $this->fakeModel('{"type":"easy_run","title":"Locker","description":"Ruhig.","distance_km":6,"duration_min":35,"pace_target":"5:30","zone":2,"intensity":"low"}');

        // GET: nichts gespeichert → „steht noch aus“, kein Aufruf.
        $this->actingAs($user)->getJson(route('ai.recommendation.today'))->assertOk()
            ->assertJsonPath('recommendation', null)
            ->assertJsonPath('pending', true)
            ->assertJsonPath('wellbeing_exists', true);
        Http::assertNothingSent();
        $this->assertSame(0, AiLog::count());

        // POST schreibt ihn — unter dem Konto des Athleten.
        $this->actingAs($user)->postJson(route('ai.recommendation.generate'))->assertOk()
            ->assertJsonPath('recommendation.type', 'easy_run')
            ->assertJsonPath('pending', false);
        Http::assertSentCount(1);
        $this->assertSame($user->id, AiLog::where('call_type', 'recommendation')->value('user_id'));

        // Danach liefert GET den gespeicherten, weiter ohne Aufruf.
        $this->actingAs($user)->getJson(route('ai.recommendation.today'))->assertOk()
            ->assertJsonPath('recommendation.title', 'Locker')
            ->assertJsonPath('pending', false);
        Http::assertSentCount(1);
    }

    public function test_what_needs_no_model_still_comes_with_get(): void
    {
        // Pause, krank, keine Zeit: steht ohne Modell fest und kommt wie bisher.
        $user = $this->athlete();
        $user->runnerProfile->update(['training_paused_until' => '2026-12-10', 'training_pause_reason' => 'Urlaub']);
        Http::fake();

        $this->actingAs($user)->getJson(route('ai.recommendation.today'))->assertOk()
            ->assertJsonPath('recommendation.type', 'rest')
            ->assertJsonPath('pending', false);
        Http::assertNothingSent();
    }

    public function test_without_the_daily_form_nothing_is_pending(): void
    {
        // Ohne Tagesform gibt es keinen Vorschlag — also auch nichts zu holen.
        $user = $this->athlete();
        $user->wellbeingEntries()->delete();
        Http::fake();

        $this->actingAs($user)->getJson(route('ai.recommendation.today'))->assertOk()
            ->assertJsonPath('recommendation', null)
            ->assertJsonPath('pending', false)
            ->assertJsonPath('wellbeing_exists', false);
        Http::assertNothingSent();
    }

    // ── Rennstrategie und Rennanalyse ────────────────────────────────────

    public function test_reading_the_race_strategy_never_calls_a_model(): void
    {
        $user  = $this->athlete();
        $event = $this->race($user, 5);
        $plan  = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);
        $this->fakeModel('Starte kontrolliert und steigere ab Kilometer 7.');

        // GET: Pacing sofort, der Text steht noch aus.
        $this->actingAs($user)->getJson(route('events.plan.strategy', $event))->assertOk()
            ->assertJsonPath('available', true)
            ->assertJsonPath('pace', '5:00')
            ->assertJsonPath('strategy_text', null)
            ->assertJsonPath('pending', true);
        Http::assertNothingSent();

        $this->actingAs($user)->postJson(route('events.plan.strategy.generate', $event))->assertOk()
            ->assertJsonPath('strategy_text', 'Starte kontrolliert und steigere ab Kilometer 7.')
            ->assertJsonPath('pending', false);
        $this->assertSame('Starte kontrolliert und steigere ab Kilometer 7.', $plan->fresh()->race_strategy_text);
        $this->assertSame($user->id, AiLog::where('call_type', 'race_strategy')->value('user_id'));

        $this->actingAs($user)->getJson(route('events.plan.strategy', $event))->assertOk()
            ->assertJsonPath('strategy_text', 'Starte kontrolliert und steigere ab Kilometer 7.')
            ->assertJsonPath('pending', false);
        Http::assertSentCount(1);
    }

    public function test_the_race_strategy_without_a_plan_has_nothing_pending(): void
    {
        $user  = $this->athlete();
        $event = $this->race($user, 5);
        Http::fake();

        $this->actingAs($user)->getJson(route('events.plan.strategy', $event))->assertOk()
            ->assertJsonPath('available', true)
            ->assertJsonPath('pending', false);
        $this->actingAs($user)->postJson(route('events.plan.strategy.generate', $event))->assertOk()
            ->assertJsonPath('strategy_text', null);
        Http::assertNothingSent();
    }

    public function test_reading_the_race_analysis_never_calls_a_model(): void
    {
        $user  = $this->athlete();
        $event = $this->race($user, -2);
        $plan  = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => []]);
        $run   = Activity::create([
            'user_id' => $user->id, 'strava_id' => 7002, 'name' => 'Rennen', 'type' => 'Run',
            'distance' => 10000, 'moving_time' => 2940, 'elapsed_time' => 2940, 'average_speed' => 3.4, 'start_date' => $event->event_date,
        ]);
        $this->fakeModel('Gleichmäßig gelaufen, stark am Ende.');

        $this->actingAs($user)->getJson(route('events.plan.analysis', $event))->assertOk()
            ->assertJsonPath('found', true)
            ->assertJsonPath('analysis_text', null)
            ->assertJsonPath('pending', true)
            ->assertJsonPath('actual_time', '49:00');
        Http::assertNothingSent();

        $this->actingAs($user)->postJson(route('events.plan.analysis.generate', $event))->assertOk()
            ->assertJsonPath('analysis_text', 'Gleichmäßig gelaufen, stark am Ende.')
            ->assertJsonPath('pending', false);
        $this->assertSame($run->id, $plan->fresh()->race_analysis_activity_id);
        $this->assertSame($user->id, AiLog::where('call_type', 'race_analysis')->value('user_id'));

        // Ein Text zu einer anderen Aktivität gilt nicht mehr: GET zeigt ihn
        // nicht und meldet „steht noch aus“, statt selbst neu zu schreiben.
        $shakeout = Activity::create([
            'user_id' => $user->id, 'strava_id' => 7003, 'name' => 'Auslaufen', 'type' => 'Run',
            'distance' => 2000, 'moving_time' => 800, 'elapsed_time' => 800, 'average_speed' => 2.5, 'start_date' => $event->event_date,
        ]);
        $plan->update(['race_analysis_activity_id' => $shakeout->id]);
        $this->actingAs($user)->getJson(route('events.plan.analysis', $event))->assertOk()
            ->assertJsonPath('analysis_text', null)
            ->assertJsonPath('pending', true);
        Http::assertSentCount(1);
    }

    public function test_someone_elses_race_stays_closed_for_both_methods(): void
    {
        $event = $this->race($this->athlete(), 5);
        $other = $this->athlete();
        Http::fake();

        $this->actingAs($other)->getJson(route('events.plan.strategy', $event))->assertForbidden();
        $this->actingAs($other)->postJson(route('events.plan.strategy.generate', $event))->assertForbidden();
        $this->actingAs($other)->postJson(route('events.plan.analysis.generate', $event))->assertForbidden();
        Http::assertNothingSent();
    }

    // ── Aufgeräumt ───────────────────────────────────────────────────────

    // ── „Warum heute?“ (Schritt 6, nur mit Vorschau) ───────────────────────

    public function test_reading_why_today_never_calls_a_model(): void
    {
        $user = $this->athlete();
        $user->forceFill(['preview_enabled' => true])->save();
        $event = $this->race($user, 40);
        $plan  = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => []]);
        $plan->forceFill(['is_active' => true])->save();
        $session = \App\Models\TrainingSession::create(['user_id' => $user->id, 'training_plan_id' => $plan->id,
            'event_id' => $event->id, 'planned_date' => self::TODAY, 'type' => 'easy_run', 'title' => 'Locker',
            'intensity' => 'low', 'status' => 'planned', 'duration_min' => 40]);
        $this->fakeModel('{}');

        $this->actingAs($user->fresh())->getJson(route('training-sessions.why', $session))->assertOk()
            ->assertJsonPath('why.title', 'Warum heute?');
        Http::assertNothingSent();
        $this->assertSame(0, AiLog::count());
    }

    public function test_the_unused_daily_message_route_is_gone(): void
    {
        // `GET /api/ai/daily-message` rief ein Modell und hatte seit dem
        // Redesign vom 28.10.2026 keinen Aufrufer mehr.
        $this->assertFalse(Route::has('ai.daily-message'));
        $this->actingAs($this->athlete())->getJson('/api/ai/daily-message')->assertNotFound();
    }

    // ── Jeder Aufruf steht beim Athleten ─────────────────────────────────

    public function test_the_threshold_calculation_is_logged_under_the_athlete(): void
    {
        $user = $this->athlete();
        foreach ([1, 3, 5, 8] as $i => $daysAgo) {
            Activity::create([
                'user_id' => $user->id, 'strava_id' => 8000 + $i, 'name' => 'Lauf', 'type' => 'Run',
                'distance' => 10000, 'moving_time' => 3000, 'elapsed_time' => 3000, 'average_speed' => 3.33,
                'average_heartrate' => 150, 'start_date' => now()->subDays($daysAgo),
            ]);
        }
        $this->fakeModel('{"threshold_pace":"4:25","range":"4:20-4:30","confidence":"medium","evidence":["Tempolauf"]}');

        (new CalculateThresholdPaceJob($user->id))->handle(app(\App\Services\AI\AthleteProfileService::class), app(\App\Services\WebPushService::class));

        $log = AiLog::where('call_type', 'threshold_pace')->first();
        $this->assertNotNull($log, 'die Schwellenberechnung hat kein Modell gerufen');
        $this->assertSame($user->id, $log->user_id);
    }

    public function test_the_threshold_calculation_respects_the_athletes_budget(): void
    {
        // Mit Konto zählt der Aufruf ins Tagesbudget: ist es voll, läuft er
        // nicht (und der bisherige Wert bleibt).
        $user = $this->athlete();
        $user->update(['ai_daily_budget_eur' => 0.10]);
        AiLog::create(['user_id' => $user->id, 'call_type' => 'coach_chat', 'model' => 'gpt-5.6-terra', 'status' => 'success',
            'prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2, 'cost_eur' => 0.50, 'duration_ms' => 1]);
        Activity::create([
            'user_id' => $user->id, 'strava_id' => 8100, 'name' => 'Lauf', 'type' => 'Run',
            'distance' => 10000, 'moving_time' => 3000, 'elapsed_time' => 3000, 'average_speed' => 3.33, 'start_date' => now()->subDay(),
        ]);
        Http::fake();

        (new CalculateThresholdPaceJob($user->id))->handle(app(\App\Services\AI\AthleteProfileService::class), app(\App\Services\WebPushService::class));

        Http::assertNothingSent();
        $this->assertSame(4.4, (float) $user->runnerProfile->fresh()->threshold_speed);
        $this->assertSame('skipped', AiLog::where('call_type', 'threshold_pace')->value('status'));
    }
}
