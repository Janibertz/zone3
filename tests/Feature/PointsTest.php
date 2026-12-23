<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\PointEntry;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Models\WellbeingEntry;
use App\Services\Points\Points;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Punkte, Paket P1: nur für Plantreue, nur mit Vorschau, nie ein Abzug.
 * Feste Gegenwart: Mittwoch, 23.12.2026 (die Woche beginnt Mo 21.12.).
 */
class PointsTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY = '2026-12-23';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::TODAY . ' 09:00:00');
        Queue::fake();
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function athlete(bool $preview = true): User
    {
        $user = User::factory()->onboarded()->create(['name' => 'Jan Anders', 'preview_enabled' => $preview]);
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.5]);
        $event = Event::create([
            'user_id' => $user->id, 'name' => 'HM Hannover', 'event_date' => '2027-04-11',
            'race_distance' => 'half_marathon', 'priority' => 'A', 'plan_start_date' => '2026-11-02',
        ]);
        TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);

        return $user;
    }

    private function plannedSession(User $user, string $date, string $status = 'planned', array $attributes = []): TrainingSession
    {
        $plan = TrainingPlan::where('user_id', $user->id)->where('is_active', true)->first();

        return TrainingSession::create($attributes + [
            'user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $plan->event_id,
            'planned_date' => $date, 'type' => 'easy_run', 'title' => 'Locker', 'status' => $status,
            'distance_km' => 8, 'duration_min' => 45, 'pace_target' => '5:40', 'intensity' => 'low',
        ]);
    }

    private function points(): Points
    {
        return app(Points::class);
    }

    private function total(User $user): int
    {
        return (int) PointEntry::where('user_id', $user->id)->sum('points');
    }

    public function test_a_completed_plan_session_earns_twenty(): void
    {
        $jan = $this->athlete();
        $done = $this->plannedSession($jan, '2026-12-22', 'completed');
        $this->plannedSession($jan, '2026-12-24');

        $this->points()->sync($jan);

        $this->assertSame(20, $this->total($jan));
        $this->assertDatabaseHas('point_entries', ['user_id' => $jan->id, 'key' => "session:{$done->id}", 'points' => 20]);
    }

    public function test_sync_twice_changes_nothing(): void
    {
        $jan = $this->athlete();
        $this->plannedSession($jan, '2026-12-21', 'completed');
        $this->plannedSession($jan, '2026-12-22', 'completed');

        $this->points()->sync($jan);
        $this->points()->sync($jan);

        $this->assertSame(2, PointEntry::where('user_id', $jan->id)->where('kind', 'session')->count());
    }

    public function test_missed_skipped_and_rest_days_cost_nothing_and_earn_nothing(): void
    {
        $jan = $this->athlete();
        $this->plannedSession($jan, '2026-12-21', 'missed');
        $this->plannedSession($jan, '2026-12-22', 'skipped', ['skip_reason' => 'Krank']);
        $this->plannedSession($jan, '2026-12-23', 'completed', ['type' => 'rest', 'title' => 'Ruhetag']);

        $this->points()->sync($jan);

        $this->assertSame(0, $this->total($jan));
        $this->assertSame(0, PointEntry::where('points', '<', 0)->count());
    }

    public function test_a_full_week_earns_the_bonus(): void
    {
        $jan = $this->athlete();
        $this->plannedSession($jan, '2026-12-14', 'completed');
        $this->plannedSession($jan, '2026-12-16', 'completed');
        $this->plannedSession($jan, '2026-12-19', 'completed', ['type' => 'long_run', 'title' => 'Lang']);

        $this->points()->sync($jan);

        $this->assertDatabaseHas('point_entries', ['user_id' => $jan->id, 'key' => 'week:2026-12-14', 'points' => 50]);
        $this->assertSame(3 * 20 + 50, $this->total($jan));
    }

    public function test_an_open_session_keeps_the_bonus_back(): void
    {
        $jan = $this->athlete();
        $this->plannedSession($jan, '2026-12-21', 'completed');
        $this->plannedSession($jan, '2026-12-22', 'completed');
        $this->plannedSession($jan, '2026-12-26');

        $this->points()->sync($jan);

        $this->assertDatabaseMissing('point_entries', ['user_id' => $jan->id, 'kind' => 'week']);
    }

    public function test_a_session_reopened_loses_its_points(): void
    {
        $jan = $this->athlete();
        $done = $this->plannedSession($jan, '2026-12-22', 'completed');
        $this->points()->sync($jan);
        $this->assertSame(20, $this->total($jan));

        $done->update(['status' => 'planned']);
        $this->points()->sync($jan);

        $this->assertSame(0, $this->total($jan));
    }

    public function test_extra_unplanned_runs_earn_at_most_ten_a_day(): void
    {
        $jan = $this->athlete();
        $this->plannedSession($jan, '2026-12-22', 'completed', ['training_plan_id' => null, 'was_unplanned' => true, 'title' => 'Lauf am Morgen']);
        $this->plannedSession($jan, '2026-12-22', 'completed', ['training_plan_id' => null, 'was_unplanned' => true, 'title' => 'Lauf am Abend']);

        $this->points()->sync($jan);

        $this->assertSame(10, $this->total($jan));
    }

    public function test_wellbeing_earns_two_once_a_day(): void
    {
        $jan = $this->athlete();
        WellbeingEntry::create(['user_id' => $jan->id, 'date' => '2026-12-22', 'energy_level' => 7, 'sleep_quality' => 7, 'muscle_soreness' => 3, 'stress_level' => 3, 'mood' => 7]);

        $this->points()->sync($jan);

        $this->assertDatabaseHas('point_entries', ['user_id' => $jan->id, 'key' => 'wellbeing:2026-12-22', 'points' => 2]);
    }

    public function test_nothing_before_the_start_date(): void
    {
        $jan = $this->athlete();
        $this->plannedSession($jan, '2026-11-25', 'completed');

        $this->points()->sync($jan, CarbonImmutable::parse('2026-11-01'));

        $this->assertSame(0, $this->total($jan));
    }

    public function test_without_preview_there_are_no_points_and_no_page(): void
    {
        $tim = $this->athlete(preview: false);
        $this->plannedSession($tim, '2026-12-22', 'completed');

        $this->points()->sync($tim);
        $this->assertSame(0, $this->total($tim));

        $this->actingAs($tim)->get(route('more.points'))->assertNotFound();
        $this->actingAs($tim)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('pointsCard', null));
    }

    public function test_levels_grow_with_lifetime_points(): void
    {
        $this->assertSame(1, Points::levelFor(0));
        $this->assertSame(1, Points::levelFor(99));
        $this->assertSame(2, Points::levelFor(100));
        $this->assertSame(3, Points::levelFor(300));
    }

    public function test_the_card_shows_on_today_once(): void
    {
        $jan = $this->athlete();
        $done = $this->plannedSession($jan, '2026-12-23', 'completed', ['title' => 'Schwelle 3 × 10']);
        $this->plannedSession($jan, '2026-12-26');

        $this->actingAs($jan)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('pointsCard.session_id', $done->id)
                ->where('pointsCard.points', 20)
                ->where('pointsCard.week.done', 1)
                ->where('pointsCard.week.total', 2));

        $this->actingAs($jan)->postJson(route('points.seen'), ['session_id' => $done->id])->assertOk();

        $this->actingAs($jan)->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('pointsCard', null));
    }

    public function test_the_page_lists_rules_and_level(): void
    {
        $jan = $this->athlete();
        $this->plannedSession($jan, '2026-12-22', 'completed');

        $this->actingAs($jan)->get(route('more.points'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('More/Points')
                ->where('summary.lifetime', 20)
                ->where('summary.level', 1)
                ->has('rules', 10)
                ->has('recent', 1));
    }

    public function test_another_athletes_session_cannot_be_marked_seen(): void
    {
        $jan = $this->athlete();
        $tim = $this->athlete();
        $done = $this->plannedSession($tim, '2026-12-23', 'completed');
        $this->points()->sync($tim);

        $this->actingAs($jan)->postJson(route('points.seen'), ['session_id' => $done->id]);

        $this->assertNull(PointEntry::where('user_id', $tim->id)->first()->seen_at);
    }
}
