<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Plan\TrainingToday;
use App\Services\TelegramBriefing;
use App\Services\Today\TodayView;
use App\Services\Widget\WidgetPayload;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Aktiver Plan, aber diese Woche steht nichts mehr an (Jan, 02.01.2027:
 * das Widget sagte „Noch kein Plan · In Zone3 ein Ziel eintragen“). Der
 * Plan schreibt seit 08.12.2026 nur die gefragten Wochen, die nächste
 * entsteht am Sonntag um 19:00.
 */
class WeekEmptyTest extends TestCase
{
    use RefreshDatabase;

    /** Samstag. */
    private const TODAY = '2027-01-02';

    protected function setUp(): void
    {
        parent::setUp();
        $this->at(self::TODAY . ' 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function at(string $time): void
    {
        Carbon::setTestNow($time);
        CarbonImmutable::setTestNow($time);
    }

    /** @return array{0: User, 1: TrainingPlan} */
    private function athlete(string $race = '2027-04-11', bool $preview = true): array
    {
        $user  = User::factory()->onboarded()->create(['preview_enabled' => $preview]);
        $event = Event::create([
            'user_id' => $user->id, 'name' => 'HM Hannover', 'event_date' => $race,
            'race_distance' => 'half_marathon', 'priority' => 'A',
        ]);
        $plan = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);

        return [$user, $plan];
    }

    private function plannedOn(TrainingPlan $plan, string $date, array $attrs = []): TrainingSession
    {
        return TrainingSession::create($attrs + [
            'user_id' => $plan->user_id, 'training_plan_id' => $plan->id, 'event_id' => $plan->event_id,
            'planned_date' => $date, 'type' => 'easy_run', 'title' => 'Locker', 'distance_km' => 8,
            'duration_min' => 45, 'intensity' => 'low', 'status' => 'planned',
        ]);
    }

    private function widget(User $user): array
    {
        return app(WidgetPayload::class)->build($user->fresh());
    }

    public function test_the_widget_says_nothing_more_is_planned_this_week(): void
    {
        [$user, $plan] = $this->athlete();
        // Donnerstag gelaufen, danach nichts mehr.
        $this->plannedOn($plan, '2026-12-31', ['status' => 'completed']);

        $payload = $this->widget($user);

        $this->assertSame('Diese Woche nichts mehr geplant', $payload['week_empty']['title']);
        $this->assertSame('Zone3 plant die nächste Woche morgen Abend.', $payload['week_empty']['line']);
        // Fürs Widget (Vorschlag B): Bilanz der Woche und eine kurze Zeile.
        $this->assertSame('1 von 1 erledigt', $payload['week_empty']['summary']);
        $this->assertSame('Neue Woche: morgen Abend', $payload['week_empty']['next']);
        $this->assertSame(self::TODAY, $payload['week_empty']['date']);
        // Ältere App-Builds zeigen ohne Tage „Noch kein Plan“: heute steht als leerer Tag da.
        $this->assertSame([['date' => self::TODAY, 'items' => []]], $payload['days']);
    }

    public function test_the_summary_counts_plan_sessions_and_run_km(): void
    {
        [$user, $plan] = $this->athlete();
        $done = $this->plannedOn($plan, '2026-12-29', ['status' => 'completed']);
        $this->plannedOn($plan, '2026-12-31', ['status' => 'missed']);
        $this->plannedOn($plan, '2027-01-01', ['type' => 'rest', 'title' => 'Ruhetag', 'distance_km' => null, 'duration_min' => null]);
        \App\Models\Activity::create([
            'user_id' => $user->id, 'name' => 'Lauf', 'type' => 'Run', 'start_date' => '2026-12-29 08:00:00',
            'distance' => 10000, 'moving_time' => 3300, 'elapsed_time' => 3300, 'source' => 'garmin', 'garmin_activity_id' => 99001,
        ]);

        $this->assertSame('1 von 2 erledigt · 10 km', app(TrainingToday::class)->weekEmpty($user->fresh())['summary']);
    }

    public function test_a_session_later_this_week_is_not_an_empty_week(): void
    {
        [$user, $plan] = $this->athlete();
        $this->plannedOn($plan, '2027-01-03');

        $payload = $this->widget($user);

        $this->assertNull($payload['week_empty']);
        $this->assertSame('2027-01-03', $payload['days'][0]['date']);
    }

    public function test_a_rest_day_alone_still_means_nothing_planned(): void
    {
        [$user, $plan] = $this->athlete();
        $this->plannedOn($plan, '2027-01-03', ['type' => 'rest', 'title' => 'Ruhetag', 'distance_km' => null, 'duration_min' => null]);

        $this->assertSame('Diese Woche nichts mehr geplant', $this->widget($user)['week_empty']['title']);
    }

    public function test_without_a_plan_nothing_changes(): void
    {
        $user = User::factory()->onboarded()->create();

        $payload = $this->widget($user);

        $this->assertNull($payload['week_empty']);
        $this->assertSame([], $payload['days']);
    }

    public function test_the_line_names_when_the_next_week_comes(): void
    {
        [$user] = $this->athlete();
        $today = app(TrainingToday::class);

        $this->at('2026-12-30 10:00:00'); // Mittwoch
        $this->assertSame('Zone3 plant die nächste Woche am Sonntag.', $today->weekEmpty($user->fresh())['line']);

        $this->at('2027-01-03 12:00:00'); // Sonntag vor 19 Uhr
        $this->assertSame('Zone3 plant die nächste Woche heute Abend.', $today->weekEmpty($user->fresh())['line']);

        // Sonntag nach 19 Uhr: die Woche hätte schon entstehen müssen, kein Versprechen mehr.
        $this->at('2027-01-03 20:00:00');
        $this->assertNull($today->weekEmpty($user->fresh())['line']);
    }

    public function test_no_promise_when_next_week_is_already_planned(): void
    {
        [$user, $plan] = $this->athlete();
        $this->plannedOn($plan, '2027-01-04');

        $empty = app(TrainingToday::class)->weekEmpty($user->fresh());
        $this->assertSame('Diese Woche nichts mehr geplant', $empty['title']);
        $this->assertNull($empty['line']);
        $this->assertNull($empty['next']);
    }

    public function test_an_open_goal_rolls_on_and_keeps_the_promise(): void
    {
        [$user, $plan] = $this->athlete('2027-01-03');
        $plan->event->update(['goal_type' => 'open', 'open_focus' => 'maintain']);

        $this->assertSame('Zone3 plant die nächste Woche morgen Abend.', app(TrainingToday::class)->weekEmpty($user->fresh())['line']);
    }

    public function test_the_page_carries_the_sentence(): void
    {
        [$user] = $this->athlete();

        $this->actingAs($user)->get('/dashboard')->assertOk()
            ->assertInertia(fn ($page) => $page->where('today.week_empty.title', 'Diese Woche nichts mehr geplant')->etc());
    }

    public function test_no_promise_when_the_race_is_over(): void
    {
        [$user] = $this->athlete('2026-12-27');

        $this->assertNull(app(TrainingToday::class)->weekEmpty($user)['line']);
    }

    public function test_a_pause_is_not_an_empty_week(): void
    {
        [$user] = $this->athlete();
        $user->runnerProfile()->updateOrCreate([], [
            'training_paused_from' => '2027-01-01', 'training_paused_until' => '2027-01-05',
        ]);

        $this->assertNull(app(TrainingToday::class)->weekEmpty($user->fresh()));
    }

    public function test_today_and_telegram_say_the_same(): void
    {
        [$user] = $this->athlete();

        $today = app(TodayView::class)->for($user->fresh());
        $this->assertSame('Diese Woche nichts mehr geplant', $today['week_empty']['title']);

        $text = app(TelegramBriefing::class)->today($user->fresh());
        $this->assertStringContainsString('Diese Woche ist nichts mehr geplant. Zone3 plant die nächste Woche morgen Abend.', $text);
    }

    public function test_the_widget_reads_summary_and_next(): void
    {
        $feed = file_get_contents(base_path('ios/App/Zone3Widget/Feed.swift'));
        $this->assertStringContainsString('let summary: String?', $feed);
        $this->assertStringContainsString('let next: String?', $feed);
        $this->assertStringContainsString('let styled: Bool?', $feed);
        $this->assertStringContainsString('let date: String?', $feed);
        $this->assertStringContainsString('"Nichts mehr geplant"', file_get_contents(base_path('ios/App/Zone3Widget/TodayViews.swift')));
    }

    public function test_without_preview_the_widget_keeps_the_old_look(): void
    {
        [$user] = $this->athlete(preview: false);

        $empty = $this->widget($user)['week_empty'];

        $this->assertFalse($empty['styled']);
        $this->assertNull($empty['summary']);
        $this->assertNull($empty['next']);
        // Heute und Telegram sagen es trotzdem.
        $this->assertSame('Zone3 plant die nächste Woche morgen Abend.', $empty['line']);
    }
}
