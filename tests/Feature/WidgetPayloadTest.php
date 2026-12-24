<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Event;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Widget\WidgetPayload;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * iOS-Widget (Mockup „Zone3 Widget“, Jan am 11.11.2026): heute, „Als
 * Nächstes“ mit Kraft und Rad, Rennleiste, Wochen-Kilometer — hinter einem
 * Token, weil das Widget keine Session hat.
 */
class WidgetPayloadTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-11-11';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::TODAY . ' 07:00:00');
        CarbonImmutable::setTestNow(self::TODAY . ' 07:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: User, 1: TrainingPlan, 2: Event} */
    private function athlete(array $user = []): array
    {
        $user  = User::factory()->onboarded()->create($user);
        $event = Event::create([
            'user_id' => $user->id, 'name' => 'HM Hannover', 'event_date' => '2027-04-11',
            'race_distance' => 'half_marathon', 'priority' => 'A',
            'target_time_hours' => 1, 'target_time_minutes' => 25,
        ]);
        $plan = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);

        return [$user, $plan, $event];
    }

    private function plannedSession(TrainingPlan $plan, array $attrs = []): TrainingSession
    {
        return TrainingSession::create($attrs + [
            'user_id' => $plan->user_id, 'training_plan_id' => $plan->id, 'event_id' => $plan->event_id,
            'planned_date' => self::TODAY, 'type' => 'tempo_run', 'title' => 'Schwelle 3×10 min',
            'distance_km' => 11.4, 'duration_min' => 58, 'pace_target' => '4:12 min/km', 'zone' => 4,
            'intensity' => 'high', 'status' => 'planned',
            'steps' => [
                ['type' => 'warmup', 'duration_min' => 12, 'zone' => 1],
                ['type' => 'work', 'duration_min' => 10, 'repetitions' => 3, 'zone' => 4, 'pace_target' => '4:12'],
                ['type' => 'rest', 'duration_min' => 2, 'repetitions' => 2, 'zone' => 1],
                ['type' => 'cooldown', 'duration_min' => 10, 'zone' => 1],
            ],
        ]);
    }

    public function test_the_app_gets_one_token_and_the_widget_reads_with_it(): void
    {
        [$user, $plan] = $this->athlete();
        $this->plannedSession($plan);

        $token = $this->actingAs($user)->postJson(route('widget.token'))->assertOk()->json('token');
        $this->assertSame($token, $this->actingAs($user)->postJson(route('widget.token'))->json('token'));
        $this->assertSame(48, strlen($token));

        auth()->logout();
        $this->getJson(route('widget.show', $token))
            ->assertOk()
            ->assertJsonPath('days.0.date', self::TODAY)
            ->assertJsonPath('days.0.items.0.title', 'Schwelle 3×10 min')
            ->assertJsonPath('race.name', 'HM Hannover');

        $this->getJson('/widget/' . Str::random(48) . '.json')->assertNotFound();
        $this->assertArrayNotHasKey('widget_token', $user->fresh()->toArray());
    }

    public function test_today_carries_chip_numbers_and_band(): void
    {
        [$user, $plan] = $this->athlete();
        $this->plannedSession($plan);

        $item = app(WidgetPayload::class)->build($user)['days'][0]['items'][0];

        $this->assertSame('Tempo', $item['label']);
        $this->assertSame('warn', $item['accent']);
        $this->assertSame('street', $item['photo']);
        $this->assertSame('4', $item['zone']);
        $this->assertSame('4:12', $item['pace']);
        $this->assertSame(11.4, $item['km']);
        $this->assertSame(58, $item['min']);
        // Einlaufen, 3 × Belastung mit 2 Pausen dazwischen, Auslaufen.
        $this->assertCount(7, $item['band']);
        $this->assertTrue($item['band'][1]['w']);
        $this->assertSame(4, $item['band'][1]['z']);
    }

    public function test_next_up_holds_strength_and_bike_and_no_skipped_sessions(): void
    {
        [$user, $plan] = $this->athlete();
        $this->plannedSession($plan);
        $this->plannedSession($plan, ['planned_date' => '2026-11-13', 'type' => 'strength', 'title' => 'Beine und Rumpf', 'distance_km' => null, 'duration_min' => 30, 'steps' => null, 'pace_target' => null]);
        $this->plannedSession($plan, ['planned_date' => '2026-11-14', 'type' => 'cross_training', 'sport_type' => 'VirtualRide', 'title' => 'Lockeres Rad', 'distance_km' => 25, 'duration_min' => 60, 'steps' => null, 'pace_target' => null]);
        $this->plannedSession($plan, ['planned_date' => '2026-11-15', 'title' => 'Ausgelassen', 'status' => 'skipped']);

        $days = collect(app(WidgetPayload::class)->build($user)['days']);

        $this->assertSame(['2026-11-11', '2026-11-13', '2026-11-14'], $days->pluck('date')->all());
        $strength = $days[1]['items'][0];
        $this->assertSame('Kraft', $strength['label']);
        $this->assertNull($strength['km']);
        $this->assertFalse($strength['run']);
        $bike = $days[2]['items'][0];
        $this->assertSame('Rad', $bike['label']);
        $this->assertNull($bike['km'], 'Rad zeigt Minuten, keine Kilometer');
        $this->assertNull($bike['pace']);
    }

    public function test_each_session_brings_the_photo_from_the_app(): void
    {
        [$user, $plan] = $this->athlete();
        $this->plannedSession($plan);
        $this->plannedSession($plan, ['planned_date' => '2026-11-12', 'type' => 'interval', 'title' => 'Intervalle']);
        $this->plannedSession($plan, ['planned_date' => '2026-11-13', 'type' => 'strength', 'title' => 'Kraft', 'distance_km' => null, 'steps' => null, 'pace_target' => null]);
        $this->plannedSession($plan, ['planned_date' => '2026-11-14', 'type' => 'cross_training', 'sport_type' => 'VirtualRide', 'title' => 'Rad', 'steps' => null, 'pace_target' => null]);
        $this->plannedSession($plan, ['planned_date' => '2026-11-15', 'type' => 'cross_training', 'sport_type' => 'Swim', 'title' => 'Schwimmen', 'distance_km' => 2, 'steps' => null, 'pace_target' => null]);
        $this->plannedSession($plan, ['planned_date' => '2026-11-16', 'type' => 'rest', 'title' => 'Ruhetag', 'distance_km' => null, 'steps' => null, 'pace_target' => null]);

        $items = collect(app(WidgetPayload::class)->build($user)['days'])->map(fn ($d) => $d['items'][0]);

        $this->assertSame(['street', 'interval', 'strength', 'ride', 'swim', 'rest'], $items->pluck('scene')->all());
        // Ältere App-Builds kennen nur fünf Bilder und lesen weiter `photo`.
        $this->assertSame(['street', 'street', 'legs', 'field', 'field', 'legs'], $items->pluck('photo')->all());
        $this->assertSame('Schwimmen', $items[4]['label']);
    }

    public function test_a_completed_session_shows_what_was_run(): void
    {
        [$user, $plan] = $this->athlete();
        $activity = Activity::create([
            'user_id' => $user->id, 'strava_id' => 123, 'name' => 'Morgenlauf', 'type' => 'Run',
            'start_date' => self::TODAY . ' 06:00:00', 'distance' => 11600, 'moving_time' => 2891,
            'elapsed_time' => 2950, 'average_speed' => 11600 / 2891,
        ]);
        $this->plannedSession($plan, ['status' => 'completed', 'activity_id' => $activity->id]);

        $payload = app(WidgetPayload::class)->build($user);
        $item    = $payload['days'][0]['items'][0];

        $this->assertSame('completed', $item['status']);
        $this->assertSame(11.6, $item['actual']['km']);
        $this->assertSame('4:09', $item['actual']['pace']);
        $this->assertSame(11.6, $payload['week']['run_km']);
        $this->assertSame(11.4, $payload['week']['planned_km']);
    }

    public function test_before_the_plan_starts_the_saved_suggestion_comes_without_a_model_call(): void
    {
        [$user, $plan, $event] = $this->athlete();
        $event->update(['plan_start_date' => '2026-11-30']);
        $user->runnerProfile()->create([
            'recommendation_date'  => self::TODAY,
            'today_recommendation' => json_encode(['type' => 'easy_run', 'title' => 'Lockerer Kältestart', 'distance_km' => 6.4, 'duration_min' => 40]),
        ]);

        $payload = app(WidgetPayload::class)->build($user->fresh());

        $this->assertSame('2026-11-30', $payload['plan_start']);
        $this->assertSame('Lockerer Kältestart', $payload['suggestion']['title']);
        $this->assertSame('suggested', $payload['suggestion']['status']);
    }

    public function test_yesterdays_suggestion_is_not_shown(): void
    {
        [$user] = $this->athlete();
        $user->runnerProfile()->create([
            'recommendation_date'  => '2026-11-10',
            'today_recommendation' => json_encode(['type' => 'easy_run', 'title' => 'Gestern']),
        ]);

        $this->assertNull(app(WidgetPayload::class)->build($user->fresh())['suggestion']);
    }

    // ── „Zone3 mutig“ im Widget (24.12.2026, nur in der Vorschau) ─────────

    public function test_without_the_preview_the_feed_carries_no_colours(): void
    {
        [$user, $plan] = $this->athlete();
        $this->plannedSession($plan);

        $feed = app(WidgetPayload::class)->build($user);

        $this->assertArrayNotHasKey('bold', $feed);
        $this->assertArrayNotHasKey('fill', $feed['days'][0]['items'][0]);
        $this->assertArrayNotHasKey('ink', $feed['days'][0]['items'][0]);
        $this->assertArrayNotHasKey('track', $feed['race']);
    }

    public function test_with_the_preview_each_session_brings_its_colour(): void
    {
        [$user, $plan] = $this->athlete(['preview_enabled' => true]);
        $this->plannedSession($plan);
        $this->plannedSession($plan, ['planned_date' => '2026-11-12', 'type' => 'easy_run', 'title' => 'Locker']);
        $this->plannedSession($plan, ['planned_date' => '2026-11-13', 'type' => 'cross_training', 'sport_type' => 'VirtualRide', 'title' => 'Rad locker', 'distance_km' => null]);
        $this->plannedSession($plan, ['planned_date' => '2026-11-14', 'type' => 'cross_training', 'sport_type' => 'Swim', 'title' => 'Schwimmen', 'distance_km' => null]);
        $this->plannedSession($plan, ['planned_date' => '2026-11-15', 'type' => 'rest', 'title' => 'Ruhetag', 'distance_km' => null, 'duration_min' => null, 'steps' => null]);

        $feed  = app(WidgetPayload::class)->build($user);
        $items = collect($feed['days'])->map(fn ($d) => $d['items'][0])->all();

        $this->assertTrue($feed['bold']);
        $this->assertSame(['#FFC21A', '#0B0B12'], [$items[0]['fill'], $items[0]['ink']]);
        $this->assertSame('#2BD67B', $items[1]['fill']);
        // Auf Lila steht weiße Schrift, wie im Mockup.
        $this->assertSame(['#7B5CFF', '#FFFFFF'], [$items[2]['fill'], $items[2]['ink']]);
        $this->assertSame('#00B4D8', $items[3]['fill']);
        $this->assertSame(['#3A3A46', '#FFFFFF'], [$items[4]['fill'], $items[4]['ink']]);
        // Die alten Felder bleiben, ein älterer App-Build liest sie weiter.
        $this->assertSame('warn', $items[0]['accent']);

        // Phasenstreifen des Rennens: Tage und Zustand je Phase.
        $this->assertNotEmpty($feed['race']['track']);
        $this->assertSame(['d', 's'], array_keys($feed['race']['track'][0]));
        $this->assertContains('current', array_column($feed['race']['track'], 's'));
    }

    public function test_a_completed_session_is_yellow_green_in_the_preview(): void
    {
        [$user, $plan] = $this->athlete(['preview_enabled' => true]);
        $this->plannedSession($plan, ['status' => 'completed']);

        $item = app(WidgetPayload::class)->build($user)['days'][0]['items'][0];

        $this->assertSame(['#C6F432', '#0B0B12'], [$item['fill'], $item['ink']]);
    }

    /** Dieselbe Zuordnung wie `sessionType()` in `useSessionTypes.js`. */
    public function test_the_colours_are_the_ones_of_the_app(): void
    {
        $js = file_get_contents(resource_path('js/Composables/useSessionTypes.js'));

        foreach (['easy_run' => 'easy', 'long_run' => 'long', 'tempo_run' => 'tempo', 'interval' => 'interval',
            'race_prep' => 'race', 'strength' => 'strength', 'cross_training' => 'bike'] as $type => $family) {
            $this->assertSame(1, preg_match("/^    {$family}: \{.*hex: '(#[0-9A-F]{6})'/m", $js, $m), $family);
            $this->assertSame($m[1], WidgetPayload::tone($type)['fill'], $type);
        }
        $this->assertSame(1, preg_match("/^    swim: \{.*hex: '(#[0-9A-F]{6})'/m", $js, $m));
        $this->assertSame($m[1], WidgetPayload::tone('cross_training', 'Swim')['fill']);
        $this->assertSame(WidgetPayload::tone('cross_training')['fill'], WidgetPayload::tone('cross_training', 'Brick')['fill']);
    }

    /** Die neuen Felder liest das Widget als optionale Felder; fehlen sie, bleibt der alte Look. */
    public function test_the_widget_reads_the_new_fields_as_optional(): void
    {
        $swift = file_get_contents(base_path('ios/App/Zone3Widget/Feed.swift'));

        foreach (['let bold: Bool?', 'let fill: String?', 'let ink: String?', 'let track: [Phase]?'] as $field) {
            $this->assertStringContainsString($field, $swift);
        }
    }
}
