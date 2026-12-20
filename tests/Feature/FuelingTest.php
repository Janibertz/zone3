<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Nutrition\Fueling;
use App\Services\TelegramBriefing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Verpflegung aus festen Regeln (Konzept „Verpflegung in Zone3“, Mockup
 * „Zone3 Verpflegung“, Jans Antworten vom 19./20.12.2026). Kein Modell.
 */
class FuelingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-20 08:00', 'Europe/Berlin'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function fueling(): Fueling
    {
        return app(Fueling::class);
    }

    private function plannedSession(User $user, array $attrs = []): TrainingSession
    {
        return TrainingSession::create(array_merge([
            'user_id'      => $user->id,
            'planned_date' => today()->toDateString(),
            'type'         => 'long_run',
            'title'        => 'Langer Lauf',
            'duration_min' => 90,
            'distance_km'  => 15,
            'status'       => 'planned',
            'intensity'    => 'low',
            'description'  => '',
        ], $attrs));
    }

    /** Ein Lauf mit Startpunkt, damit die Vorhersage einen Ort hat. */
    private function withPlace(User $user): void
    {
        Activity::create([
            'user_id'    => $user->id,
            'strava_id'  => 991,
            'name'       => 'Lauf',
            'type'       => 'Run',
            'start_date' => now()->subDay(),
            'distance'   => 8000,
            'moving_time' => 2400,
            'elapsed_time' => 2400,
            'start_lat'  => 52.37,
            'start_lng'  => 9.73,
        ]);
    }

    private function fakeForecast(int $today, int $tomorrow = 10): void
    {
        Http::fake(['api.open-meteo.com/*' => Http::response(['daily' => [
            'time'               => ['2026-12-20', '2026-12-21', '2026-12-22', '2026-12-23', '2026-12-24', '2026-12-25', '2026-12-26'],
            'temperature_2m_max' => [$today, $tomorrow, 9, 9, 9, 9, 9],
        ]])]);
    }

    // ── Regeln ──────────────────────────────────────────────────────────

    public function test_under_75_minutes_nothing_on_a_normal_day(): void
    {
        $this->assertNull($this->fueling()->build('run', 74, 18, today()));
        $this->assertNull($this->fueling()->build('run', 60, null, today()));
    }

    public function test_from_75_minutes_carbs_and_drinking_to_thirst(): void
    {
        $f = $this->fueling()->build('run', 75, 12, today());

        $this->assertSame('carbs', $f['kind']);
        $this->assertSame('30–60 g', $f['carbs']['amount']);
        $this->assertNull($f['carbs']['more']);
        $this->assertSame(['Trinken nach Durst', 'Vorher: 2–3 h kohlenhydratreich'], $f['chips']);
        $this->assertSame('Verpflegung: 30–60 g Kohlenhydrate pro Stunde, ab Minute 45. Trinken nach Durst.', $f['line']);
    }

    public function test_over_150_minutes_60_g_and_eat_afterwards(): void
    {
        $f = $this->fueling()->build('run', 151, null, today());

        $this->assertSame('60 g', $f['carbs']['amount']);
        $this->assertSame('Bis 90 g nur, wenn du das im Training geübt hast.', $f['carbs']['more']);
        $this->assertContains('Danach: innerhalb einer Stunde essen', $f['chips']);

        $this->assertSame('30–60 g', $this->fueling()->build('run', 150, null, today())['carbs']['amount']);
    }

    public function test_a_hot_short_run_gets_the_electrolyte_sentence(): void
    {
        $f = $this->fueling()->build('run', 45, 25, today());

        $this->assertSame('heat_short', $f['kind']);
        $this->assertSame('Heiß heute: nimm etwas zu trinken mit, am besten mit Elektrolyten.', $f['text']);
        $this->assertSame('Unter 75 Minuten keine Kohlenhydrate.', $f['note']);

        $this->assertNull($this->fueling()->build('run', 44, 30, today()));
        $this->assertNull($this->fueling()->build('run', 60, 24, today()));
    }

    public function test_a_hot_long_run_gets_drink_amount_and_carbs(): void
    {
        $f = $this->fueling()->build('run', 100, 28, today()->addDay());

        $this->assertSame('heat', $f['kind']);
        $this->assertSame('Heiß morgen', $f['label']);
        $this->assertSame(28, $f['temp']);
        $this->assertSame('400–800 ml', $f['drink']);
        $this->assertStringContainsString('300–600 mg Natrium', $f['text']);
        $this->assertSame('30–60 g', $f['carbs']['amount']);
        $this->assertSame(['Vorher: 2–3 h kohlenhydratreich'], $f['chips']);
        $this->assertStringStartsWith('Heiß morgen (28°): 400–800 ml pro Stunde', $f['line']);
    }

    public function test_the_trainer_counts_as_hot_without_a_forecast(): void
    {
        $short = $this->fueling()->build('indoor', 60, null, today());
        $this->assertSame('heat_short', $short['kind']);
        $this->assertSame('Auf der Rolle', $short['label']);

        $long = $this->fueling()->build('indoor', 90, null, today());
        $this->assertSame('heat', $long['kind']);
        $this->assertNull($long['temp']);
        $this->assertSame('Ohne Fahrtwind schwitzt du mehr als draußen.', $long['source']);
        $this->assertStringStartsWith('Auf der Rolle: 400–800 ml', $long['line']);
    }

    public function test_swimming_only_eats_before(): void
    {
        $this->assertNull($this->fueling()->build('swim', 60, 30, today()));

        $f = $this->fueling()->build('swim', 80, 30, today());
        $this->assertSame('swim', $f['kind']);
        $this->assertSame('Vorher essen', $f['headline']);
    }

    // ── An einer Einheit ────────────────────────────────────────────────

    public function test_no_fueling_for_strength_rest_race_done_or_past(): void
    {
        $user = User::factory()->create();

        foreach (['strength', 'core', 'mobility', 'rest', 'race_prep'] as $type) {
            $this->assertNull($this->fueling()->forSession($this->plannedSession($user, ['type' => $type])), $type);
        }

        $this->assertNull($this->fueling()->forSession($this->plannedSession($user, ['status' => 'completed'])));
        $this->assertNull($this->fueling()->forSession($this->plannedSession($user, ['status' => 'skipped'])));
        $this->assertNull($this->fueling()->forSession($this->plannedSession($user, [
            'planned_date' => today()->subDay()->toDateString(), 'status' => 'missed',
        ])));
    }

    public function test_a_long_run_gets_carbs_without_any_place(): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create();

        $f = $this->fueling()->forSession($this->plannedSession($user));

        $this->assertSame('carbs', $f['kind']);
    }

    public function test_the_forecast_makes_a_run_hot(): void
    {
        $user = User::factory()->create();
        $this->withPlace($user);
        $this->fakeForecast(today: 27);

        $f = $this->fueling()->forSession($this->plannedSession($user, ['type' => 'easy_run', 'duration_min' => 50]));

        $this->assertSame('heat_short', $f['kind']);
        $this->assertSame(27, $f['temp']);
    }

    public function test_a_failing_forecast_falls_back_to_the_normal_rules(): void
    {
        $user = User::factory()->create();
        $this->withPlace($user);
        Http::fake(['api.open-meteo.com/*' => Http::response('kaputt', 500)]);

        $this->assertNull($this->fueling()->forSession($this->plannedSession($user, ['type' => 'easy_run', 'duration_min' => 50])));
        $this->assertSame('carbs', $this->fueling()->forSession($this->plannedSession($user))['kind']);
    }

    public function test_a_zwift_ride_is_indoor(): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create();

        $f = $this->fueling()->forSession($this->plannedSession($user, [
            'type' => 'cross_training', 'sport_type' => 'VirtualRide', 'title' => 'Rad locker', 'duration_min' => 60,
        ]));

        $this->assertSame('heat_short', $f['kind']);
        $this->assertSame('Auf der Rolle', $f['label']);
    }

    // ── Endpunkt und Telegram ───────────────────────────────────────────

    public function test_the_endpoint_answers_only_the_owner(): void
    {
        Http::preventStrayRequests();
        $user  = User::factory()->create(['onboarding_completed_at' => now()]);
        $other = User::factory()->create(['onboarding_completed_at' => now()]);
        $session = $this->plannedSession($user);

        $this->actingAs($user)->getJson(route('training-sessions.fueling', $session))
            ->assertOk()
            ->assertJsonPath('fueling.kind', 'carbs')
            ->assertJsonPath('fueling.carbs.amount', '30–60 g');

        $this->actingAs($other)->getJson(route('training-sessions.fueling', $session))->assertForbidden();

        $short = $this->plannedSession($user, ['type' => 'easy_run', 'duration_min' => 40]);
        $this->actingAs($user)->getJson(route('training-sessions.fueling', $short))
            ->assertOk()->assertJsonPath('fueling', null);
    }

    public function test_the_telegram_briefing_carries_the_line(): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $this->plannedSession($user);

        $text = app(TelegramBriefing::class)->today($user);

        $this->assertStringContainsString('Verpflegung: 30–60 g Kohlenhydrate pro Stunde, ab Minute 45. Trinken nach Durst.', $text);
    }

    public function test_a_short_run_keeps_the_briefing_as_it_was(): void
    {
        Http::preventStrayRequests();
        $user = User::factory()->create();
        $this->plannedSession($user, ['type' => 'easy_run', 'duration_min' => 40]);

        $this->assertStringNotContainsString('Verpflegung', app(TelegramBriefing::class)->today($user));
    }

    public function test_the_plan_prompt_no_longer_asks_for_fueling(): void
    {
        $source = file_get_contents(app_path('Services/AI/TrainingPlanGenerator.php'));

        $this->assertStringNotContainsString('VERPFLEGUNG: Ab 90 Minuten', $source);
        $this->assertStringNotContainsString('Verpflegung im Rennen ist überschaubar', $source);
        $this->assertStringContainsString('Zur Verpflegung schreibst du nichts', $source);
    }
}
