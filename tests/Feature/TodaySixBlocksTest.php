<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\GarminConnection;
use App\Models\GarminDailyMetric;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Models\WeeklyReview;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * „Heute“ zeigt, was jetzt zu tun ist (04.12.2026, Design-Prüfung, Befund
 * „Heute hat 14 Blöcke“): Aufmacher, Körper, Coach und Woche, Als Nächstes,
 * Zuletzt. Form, Locker/Hart, Tempo und der Verlauf der Erholung stehen in
 * der Statistik und werden nur dort gerechnet.
 *
 * Heute ist Mittwoch, 02.12.2026.
 */
class TodaySixBlocksTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-12-02';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::TODAY . ' 09:00:00');
        CarbonImmutable::setTestNow(self::TODAY . ' 09:00:00');
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function athlete(): array
    {
        $user = User::factory()->onboarded()->create(['name' => 'Jan Test']);
        $week = array_fill_keys(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'], ['available' => true, 'duration_min' => 90]);
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.3, 'weekly_availability' => $week]);
        $event = Event::create(['user_id' => $user->id, 'name' => 'HM Hannover', 'event_date' => '2027-04-11', 'race_distance' => 'half_marathon', 'priority' => 'A', 'plan_start_date' => '2026-11-30']);
        $plan  = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);

        return [$user->fresh(), $plan];
    }

    private function unit(User $user, TrainingPlan $plan, string $date, string $type, string $title): TrainingSession
    {
        static $order = 0;

        return TrainingSession::create([
            'user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $plan->event_id, 'description' => '',
            'planned_date' => $date, 'type' => $type, 'title' => $title, 'intensity' => 'low',
            'status' => 'planned', 'sort_order' => ++$order, 'duration_min' => 45, 'distance_km' => $type === 'easy_run' ? 8 : null,
        ]);
    }

    private function watch(User $user): void
    {
        GarminConnection::create([
            'user_id' => $user->id, 'garmin_user_id' => 'g-1', 'access_token' => 'a', 'refresh_token' => 'r',
            'access_token_expires_at' => now()->addHours(20), 'permissions' => [GarminConnection::HEALTH], 'ai_consent_at' => now(),
        ]);
    }

    private function props(User $user, string $url = '/dashboard'): array
    {
        $props = null;
        $this->actingAs($user)->get($url)->assertOk()
            ->assertInertia(function ($page) use (&$props) {
                $props = $page->toArray()['props'];
            });

        return $props;
    }

    /** Was in die Statistik gezogen ist, rechnet die Dashboard-Route nicht mehr. */
    public function test_the_dashboard_no_longer_carries_the_statistics_modules(): void
    {
        [$user] = $this->athlete();
        $props  = $this->props($user);

        foreach ([
            'trainingLoad', 'intensityDistribution', 'racePredictions', 'thresholdPace', 'thresholdDisplay',
            'thresholdPaceHistory', 'paceZones', 'recentActivities', 'recoveryActivities', 'events',
            'garminMetrics', 'wellbeingToday', 'readiness', 'dashboardLayout',
        ] as $gone) {
            $this->assertArrayNotHasKey($gone, $props, "{$gone} gehört nicht mehr auf Heute.");
        }

        $this->assertSame(['readiness', 'wellbeing', 'metrics'], array_keys($props['body']));
    }

    public function test_the_layout_routes_are_gone(): void
    {
        $this->assertFalse(Route::has('dashboard.layout'));
        $this->assertFalse(Route::has('dashboard.layout.reset'));
        $this->assertFileDoesNotExist(app_path('Services/DashboardLayout.php'));
        // Die Seite ordnet nichts mehr selbst an.
        $page = File::get(resource_path('js/Pages/Dashboard.vue'));
        $this->assertStringNotContainsString('dashboardLayout', $page);
        $this->assertStringNotContainsString('Übersicht anpassen', File::get(resource_path('js/Pages/More.vue')));
    }

    /** Ohne Uhr und ohne Eintrag: nichts zu zeigen, die Seite fragt nach der Tagesform. */
    public function test_the_body_is_empty_without_a_watch_and_without_a_checkin(): void
    {
        [$user] = $this->athlete();
        $body   = $this->props($user)['body'];

        $this->assertNull($body['metrics']);
        $this->assertNull($body['wellbeing']);
        $this->assertNull($body['readiness']);
    }

    public function test_the_body_carries_todays_checkin_and_the_watch(): void
    {
        [$user] = $this->athlete();
        $this->watch($user);
        GarminDailyMetric::create(['user_id' => $user->id, 'date' => '2026-12-01', 'source' => 'garmin', 'hrv' => 61.0, 'resting_hr' => 47]);
        GarminDailyMetric::create(['user_id' => $user->id, 'date' => self::TODAY, 'source' => 'garmin', 'hrv' => 58.0, 'resting_hr' => 48, 'sleep_hours' => 7.4]);
        $user->wellbeingEntries()->create(['date' => self::TODAY, 'energy_level' => 7, 'mood' => 6, 'sleep_quality' => 8, 'muscle_soreness' => 3, 'stress_level' => 4]);

        $body = $this->props($user->fresh())['body'];

        $this->assertSame('Garmin', $body['metrics']['source']);
        $this->assertCount(2, $body['metrics']['series']);
        $this->assertEquals(58, $body['metrics']['latest']['hrv']);
        $this->assertSame(7, $body['wellbeing']['energy_level']);
        $this->assertNotNull($body['readiness'], 'Mit Werten der Uhr von heute gibt es eine Readiness.');
    }

    /** Jede Einheit von heute ist eine Folie im Aufmacher — „Als Nächstes“ beginnt morgen. */
    public function test_next_starts_tomorrow(): void
    {
        [$user, $plan] = $this->athlete();
        $run   = $this->unit($user, $plan, self::TODAY, 'easy_run', 'Locker');
        $kraft = $this->unit($user, $plan, self::TODAY, 'strength', 'Laufkraft');
        $this->unit($user, $plan, '2026-12-03', 'tempo_run', 'Schwelle');

        $today = $this->props($user)['today'];

        $this->assertEqualsCanonicalizing([$run->id, $kraft->id], array_column($today['hero']['slides'], 'id'));
        $this->assertSame(['Schwelle'], array_column($today['next'], 'title'));
    }

    /**
     * Der Wochenrückblick steht von Sonntagabend bis Montagabend im
     * Coach-Block, danach nur noch unter „Was der Coach sich merkt“.
     */
    public function test_the_weekly_review_is_fresh_until_monday_evening(): void
    {
        [$user] = $this->athlete();
        // Woche vom 23. bis 29.11., geschrieben am Sonntag, 29.11., 21:30.
        WeeklyReview::create(['user_id' => $user->id, 'week_start' => '2026-11-23', 'content' => 'Gute Woche.']);

        foreach ([
            '2026-11-29 21:45:00' => true,   // Sonntagabend
            '2026-11-30 08:00:00' => true,   // Montagmorgen
            '2026-11-30 23:59:00' => true,   // Montag, letzte Minute
            '2026-12-01 00:00:00' => false,  // Dienstag
            '2026-12-02 09:00:00' => false,
        ] as $now => $fresh) {
            Carbon::setTestNow($now);
            CarbonImmutable::setTestNow($now);
            $review = WeeklyReview::freshFor($user);
            $this->assertSame($fresh, $review !== null, $now);
        }

        Carbon::setTestNow('2026-11-30 08:00:00');
        CarbonImmutable::setTestNow('2026-11-30 08:00:00');
        $props = $this->props($user);
        $this->assertSame('Gute Woche.', $props['weeklyReview']['content']);
        $this->assertSame('2026-11-23', $props['weeklyReview']['week_start']);

        Carbon::setTestNow('2026-12-01 08:00:00');
        CarbonImmutable::setTestNow('2026-12-01 08:00:00');
        $this->assertNull($this->props($user)['weeklyReview']);
    }

    /** Ein älterer Rückblick taucht nicht wieder auf, nur weil es keinen neueren gibt. */
    public function test_only_the_newest_review_counts(): void
    {
        [$user] = $this->athlete();
        WeeklyReview::create(['user_id' => $user->id, 'week_start' => '2026-11-16', 'content' => 'Alt.']);
        WeeklyReview::create(['user_id' => $user->id, 'week_start' => '2026-11-23', 'content' => 'Neu.']);

        Carbon::setTestNow('2026-11-30 10:00:00');
        $this->assertSame('Neu.', WeeklyReview::freshFor($user)['content']);
    }

    /** Die Statistik rechnet nur den Reiter, der gezeigt wird. */
    public function test_statistics_has_three_tabs_and_computes_only_the_one_shown(): void
    {
        [$user] = $this->athlete();
        $this->watch($user);
        GarminDailyMetric::create(['user_id' => $user->id, 'date' => self::TODAY, 'source' => 'garmin', 'hrv' => 58.0]);
        $user = $user->fresh();

        $umfang = $this->props($user, '/statistics');
        $this->assertSame('umfang', $umfang['tab']);
        $this->assertSame(['umfang', 'form', 'erholung'], array_column($umfang['tabs'], 'value'));
        $this->assertArrayNotHasKey('form', $umfang);

        $form = $this->props($user, '/statistics?tab=form');
        $this->assertSame('form', $form['tab']);
        $this->assertSame(['load', 'intensity', 'tempo'], array_keys($form['form']));
        $this->assertSame('4:18', $form['form']['tempo']['measured']);
        $this->assertNull($form['recovery']);

        $recovery = $this->props($user, '/statistics?tab=erholung');
        $this->assertSame('erholung', $recovery['tab']);
        $this->assertNull($recovery['form']);
        $this->assertEquals(58, $recovery['recovery']['metrics']['latest']['hrv']);
    }

    /** Ohne Uhr gibt es den Reiter „Erholung“ nicht; wer ihn trotzdem aufruft, landet beim Umfang. */
    public function test_recovery_tab_needs_a_watch(): void
    {
        [$user] = $this->athlete();

        $props = $this->props($user, '/statistics?tab=erholung');
        $this->assertSame('umfang', $props['tab']);
        $this->assertSame(['umfang', 'form'], array_column($props['tabs'], 'value'));

        $this->assertSame('umfang', $this->props($user, '/statistics?tab=quatsch')['tab']);
    }
}
