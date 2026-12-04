<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\LiveActivity\LiveActivityService;
use App\Services\Plan\TrainingToday;
use App\Services\TelegramBriefing;
use App\Services\WeeklyVolumeService;
use App\Services\Widget\WidgetPayload;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Was heute vorn steht, und was ein Lauf ist — je eine Stelle (02.12.2026,
 * Jans Antworten auf die fünf Fragen). Jeder Fall prüft, dass Heute,
 * Widget, Live Activity und Telegram dasselbe sagen.
 *
 * Heute ist Mittwoch, 02.12.2026.
 */
class TrainingTodayTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-12-02';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::TODAY . ' 09:00:00');
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function athlete(array $profile = []): array
    {
        $user  = User::factory()->onboarded()->create(['name' => 'Jan Test']);
        $event = Event::create(['user_id' => $user->id, 'name' => 'HM', 'event_date' => '2027-04-11', 'race_distance' => 'half_marathon', 'priority' => 'A', 'plan_start_date' => '2026-11-30']);
        $plan  = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);
        $week  = array_fill_keys(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'], ['available' => true, 'duration_min' => 90]);
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.3, 'weekly_availability' => $week] + $profile);

        return [$user->fresh(), $plan];
    }

    private function unit(User $user, TrainingPlan $plan, string $date, string $type, string $status = 'planned', array $extra = []): TrainingSession
    {
        static $order = 0;

        return TrainingSession::create(array_merge([
            'user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $plan->event_id, 'description' => '',
            'planned_date' => $date, 'type' => $type, 'title' => "{$type} {$date}", 'intensity' => 'low',
            'status' => $status, 'sort_order' => ++$order, 'duration_min' => 45, 'distance_km' => $type === 'easy_run' ? 8 : null,
        ], $extra));
    }

    /** Was Heute, Widget, Live Activity und Telegram heute vorn zeigen. */
    private function views(User $user): array
    {
        $props = null;
        $this->actingAs($user)->get('/dashboard')->assertOk()
            ->assertInertia(function ($page) use (&$props) {
                $props = $page->toArray()['props'];
            });
        $widgetToday = collect(app(WidgetPayload::class)->build($user)['days'])->firstWhere('date', self::TODAY);

        return [
            'hero'      => collect($props['today']['hero']['slides'] ?? [])->firstWhere('main', true),
            'upcoming'  => $props['today']['next'],
            'widget'    => collect($widgetToday['items'] ?? [])->firstWhere('lead', true),
            'live'      => app(LiveActivityService::class)->state($user, CarbonImmutable::today()),
            'telegram'  => app(TelegramBriefing::class)->today($user),
        ];
    }

    public function test_a_pause_is_a_rest_day_everywhere(): void
    {
        // Gemeldet am 02.12.2026: Heute zeigte den Lauf-ABC am Freitag nach
        // der Pause, Telegram die Pause, Widget und Live Activity nichts.
        [$user, $plan] = $this->athlete(['training_paused_until' => '2026-12-03', 'training_pause_reason' => 'Weisheitszahn']);
        $this->unit($user, $plan, self::TODAY, 'easy_run', 'skipped');
        $next = $this->unit($user, $plan, '2026-12-04', 'easy_run');

        $v = $this->views($user);
        $title = 'Trainingspause bis 03.12. (Weisheitszahn)';

        $this->assertTrue($v['hero']['pause']);
        $this->assertSame('rest', $v['hero']['type']);
        $this->assertSame($title, $v['hero']['title']);
        $this->assertSame($next->id, $v['upcoming'][0]['id'], 'Die nächste Einheit steht unter „Als Nächstes“.');
        $this->assertSame($title, $v['widget']['title']);
        $this->assertTrue($v['widget']['pause']);
        $this->assertNull($v['live'], 'Ruhetag: keine Live Activity.');
        $this->assertStringContainsString($title, $v['telegram']);
    }

    public function test_after_the_pause_the_session_is_back_on_top(): void
    {
        [$user, $plan] = $this->athlete(['training_paused_until' => '2026-12-01']);
        $run = $this->unit($user, $plan, self::TODAY, 'easy_run');

        $v = $this->views($user);
        $this->assertSame($run->id, $v['hero']['id']);
        $this->assertArrayNotHasKey('pause', $v['hero']);
        $this->assertSame($run->title, $v['widget']['title']);
        $this->assertSame($run->title, $v['live']['title']);
    }

    public function test_run_before_bike_when_both_are_open(): void
    {
        [$user, $plan] = $this->athlete();
        $this->unit($user, $plan, self::TODAY, 'cross_training', 'planned', ['sport_type' => 'VirtualRide', 'title' => 'Zwift locker']);
        $run = $this->unit($user, $plan, self::TODAY, 'easy_run', 'planned', ['title' => 'Lockerer Lauf']);

        $v = $this->views($user);
        $this->assertSame($run->id, $v['hero']['id']);
        $this->assertSame('Lockerer Lauf', $v['widget']['title']);
        $this->assertSame('Lockerer Lauf', $v['live']['title']);
    }

    public function test_the_open_bike_comes_first_once_the_run_is_done(): void
    {
        [$user, $plan] = $this->athlete();
        $this->unit($user, $plan, self::TODAY, 'easy_run', 'completed', ['title' => 'Lockerer Lauf']);
        $bike = $this->unit($user, $plan, self::TODAY, 'cross_training', 'planned', ['sport_type' => 'VirtualRide', 'title' => 'Zwift locker']);

        $v = $this->views($user);
        $this->assertSame($bike->id, $v['hero']['id']);
        $this->assertSame('Zwift locker', $v['widget']['title']);
        $this->assertSame('Zwift locker', $v['live']['title']);
    }

    public function test_bike_before_strength(): void
    {
        [$user, $plan] = $this->athlete();
        $this->unit($user, $plan, self::TODAY, 'strength', 'planned', ['title' => 'Kraft']);
        $bike = $this->unit($user, $plan, self::TODAY, 'cross_training', 'planned', ['sport_type' => 'Ride', 'title' => 'Rad draußen']);

        $v = $this->views($user);
        $this->assertSame($bike->id, $v['hero']['id']);
        $this->assertSame('Rad draußen', $v['widget']['title']);
        $this->assertSame('Rad draußen', $v['live']['title']);
    }

    public function test_nothing_today_shows_the_next_session_on_heute_only(): void
    {
        [$user, $plan] = $this->athlete();
        $this->unit($user, $plan, self::TODAY, 'easy_run', 'skipped');
        $next = $this->unit($user, $plan, '2026-12-04', 'easy_run');

        $v = $this->views($user);
        $this->assertSame($next->id, $v['hero']['id']);
        $this->assertFalse($v['hero']['is_today']);
        $this->assertNull($v['widget']);
        $this->assertNull($v['live']);
        $this->assertStringContainsString('Heute steht nichts im Plan.', $v['telegram']);
    }

    public function test_the_lead_order(): void
    {
        $i = fn ($type, $status, $run = false, $sport = null) => compact('type', 'status', 'run') + ['sport_type' => $sport];

        $this->assertSame('easy_run', TrainingToday::lead([$i('strength', 'planned'), $i('easy_run', 'planned', true)])['type']);
        $this->assertSame('strength', TrainingToday::lead([$i('easy_run', 'completed', true), $i('strength', 'planned')])['type']);
        $this->assertSame('cross_training', TrainingToday::lead([$i('mobility', 'planned'), $i('cross_training', 'planned', false, 'Swim')])['type']);
        $this->assertSame('easy_run', TrainingToday::lead([$i('rest', 'planned'), $i('easy_run', 'completed', true)])['type']);
        $this->assertSame('rest', TrainingToday::lead([$i('rest', 'planned')])['type']);
        $this->assertNull(TrainingToday::lead([]));
    }

    // ── Was ein Lauf ist ──────────────────────────────────────────────

    private function ran(User $user, string $start, float $km, string $type): Activity
    {
        return Activity::create([
            'user_id' => $user->id, 'source' => 'garmin', 'garmin_activity_id' => random_int(1, PHP_INT_MAX >> 8),
            'name' => $type, 'type' => $type, 'distance' => $km * 1000, 'moving_time' => (int) ($km * 330),
            'elapsed_time' => (int) ($km * 340), 'average_speed' => 3.0, 'start_date' => CarbonImmutable::parse($start, 'Europe/Berlin'),
        ]);
    }

    public function test_trail_and_treadmill_count_in_the_volume_the_plan_is_built_from(): void
    {
        [$user] = $this->athlete();
        $this->ran($user, '2026-11-30 07:00', 10, 'Run');
        $this->ran($user, '2026-12-01 07:00', 12, 'TrailRun');
        $this->ran($user, '2026-12-02 07:00', 6, 'VirtualRun');
        $this->ran($user, '2026-12-02 18:00', 30, 'Ride');

        $weeks = app(WeeklyVolumeService::class)->forUser($user->id)['weeks'];
        $this->assertEquals(28.0, end($weeks)['km']);
        $this->assertSame(3, end($weeks)['runs']);
    }

    public function test_pace_calculations_use_road_runs_only(): void
    {
        [$user] = $this->athlete();
        $this->ran($user, '2026-11-30 07:00', 10, 'Run');
        $this->ran($user, '2026-12-01 07:00', 12, 'TrailRun');
        $this->ran($user, '2026-12-02 07:00', 6, 'VirtualRun');

        $this->assertSame(3, $user->activities()->runs()->count());
        $this->assertSame(1, $user->activities()->paceRuns()->count());
        $this->assertTrue(Activity::isRunType('TrailRun'));
        $this->assertFalse(Activity::countsForPace('TrailRun'));
        $this->assertSame(Activity::RUN_TYPES, TrainingSession::RUN_SPORTS);
    }

    public function test_the_frontend_knows_the_same_runs(): void
    {
        // useActivityTypes.js: jede Sportart der Gruppe `run` ist ein Lauf.
        $js = file_get_contents(resource_path('js/Composables/useActivityTypes.js'));
        preg_match_all("/^\s+(\w+):\s+\{[^}]*group:\s*'run'/m", $js, $m);
        $this->assertEqualsCanonicalizing(Activity::RUN_TYPES, $m[1]);
    }
}
