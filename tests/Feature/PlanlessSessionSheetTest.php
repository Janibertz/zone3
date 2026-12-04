<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Details einer Einheit ohne Plan (Mockup „Zone3 Details auf Heute“, Jan
 * 28.11.2026): Heute, „Als Nächstes“ und der Kalender öffnen ein eigenes
 * Sheet, das die Einheit über `training-sessions.show` lädt.
 */
class PlanlessSessionSheetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-28 08:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Jans Lage: Plan ab 30.11., heute ein angenommener Tagesvorschlag. */
    private function planStartingLater(User $user): array
    {
        \App\Models\RunnerProfile::firstOrCreate(['user_id' => $user->id]);
        $event = Event::create([
            'user_id' => $user->id, 'name' => 'HM', 'event_date' => '2027-04-11',
            'race_distance' => 'half_marathon', 'priority' => 'A',
            'target_time_hours' => 1, 'target_time_minutes' => 25,
            'plan_start_date' => '2026-11-30',
        ]);
        $plan = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);

        return [$event, $plan];
    }

    private function planless(User $user, string $date, array $extra = []): TrainingSession
    {
        return TrainingSession::create(array_merge([
            'user_id' => $user->id, 'training_plan_id' => null, 'planned_date' => $date,
            'type' => 'easy_run', 'title' => 'Lockerer Formhaltelauf', 'intensity' => 'low', 'status' => 'planned',
            'distance_km' => 5.5, 'duration_min' => 30, 'pace_target' => '5:30', 'zone' => 2,
            'steps' => [['type' => 'work', 'label' => 'Locker', 'zone' => 2, 'distance_m' => 5500, 'duration_min' => 30, 'pace_target' => '5:15–5:45']],
        ], $extra));
    }

    public function test_the_sheet_loads_a_planless_session_with_its_plan_start(): void
    {
        $user = User::factory()->onboarded()->create();
        $this->planStartingLater($user);
        $session = $this->planless($user, '2026-11-28');

        $this->actingAs($user)->getJson(route('training-sessions.show', $session))
            ->assertOk()
            ->assertJsonPath('session.id', $session->id)
            ->assertJsonPath('session.title', 'Lockerer Formhaltelauf')
            ->assertJsonPath('session.steps.0.label', 'Locker')
            ->assertJsonPath('session.can_change', true)
            ->assertJsonPath('session.plan_starts_on', '2026-11-30')
            ->assertJsonPath('session.fixed', false);
    }

    public function test_someone_else_cannot_load_the_session(): void
    {
        $owner = User::factory()->onboarded()->create();
        $other = User::factory()->onboarded()->create();
        $session = $this->planless($owner, '2026-11-28');

        $this->actingAs($other)->getJson(route('training-sessions.show', $session))->assertForbidden();
    }

    public function test_a_past_session_cannot_be_changed_from_the_sheet(): void
    {
        $user = User::factory()->onboarded()->create();
        $session = $this->planless($user, '2026-11-27');

        $this->actingAs($user)->getJson(route('training-sessions.show', $session))
            ->assertOk()
            ->assertJsonPath('session.can_change', false);
    }

    public function test_today_marks_the_planless_hero_for_the_sheet(): void
    {
        $user = User::factory()->onboarded()->create();
        $this->planStartingLater($user);
        $session = $this->planless($user, '2026-11-28');

        $this->actingAs($user)->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('today.hero.kind', 'scheduled')
                ->where('today.hero.slides.0.id', $session->id)
                ->where('today.hero.slides.0.planless', true)
                // Offen und ohne Plan: „Details“ öffnet das Sheet, kein Link.
                ->where('today.hero.slides.0.sheet', true)
                ->where('today.hero.slides.0.details_href', null));
    }

    public function test_a_planless_upcoming_tile_opens_the_sheet_instead_of_the_calendar(): void
    {
        $user = User::factory()->onboarded()->create();
        [$event, $plan] = $this->planStartingLater($user);
        $builder = $this->planless($user, '2026-11-29', ['title' => 'Bergsprints']);
        $planned = TrainingSession::create([
            'user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $event->id,
            'planned_date' => '2026-11-30', 'type' => 'tempo_run', 'title' => 'Schwelle', 'intensity' => 'high', 'status' => 'planned',
        ]);

        $this->actingAs($user)->get('/dashboard')
            ->assertInertia(fn (Assert $page) => $page
                ->where('today.next', function ($list) use ($builder, $planned, $event) {
                    $tiles = collect($list)->keyBy('id');

                    return $tiles[$builder->id]['href'] === null
                        && $tiles[$builder->id]['sheet'] === true
                        && $tiles[$planned->id]['href'] === "/events/{$event->id}/plan?open={$planned->id}"
                        && $tiles[$planned->id]['sheet'] === false;
                }));
    }

    public function test_the_calendar_marks_planless_sessions(): void
    {
        $user = User::factory()->onboarded()->create();
        [$event, $plan] = $this->planStartingLater($user);
        $builder = $this->planless($user, '2026-11-29');
        $planned = TrainingSession::create([
            'user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $event->id,
            'planned_date' => '2026-11-30', 'type' => 'tempo_run', 'title' => 'Schwelle', 'intensity' => 'high', 'status' => 'planned',
        ]);

        $this->actingAs($user)->get('/calendar')
            ->assertInertia(fn (Assert $page) => $page
                ->where('trainingSessions', function ($list) use ($builder, $planned) {
                    $rows = collect($list)->keyBy('id');

                    return $rows[$builder->id]['planless'] === true && $rows[$planned->id]['planless'] === false;
                }));
    }

    public function test_deleting_a_planless_session_leaves_the_day_empty(): void
    {
        $user = User::factory()->onboarded()->create();
        $this->planStartingLater($user);
        $session = $this->planless($user, '2026-11-29');

        $this->actingAs($user)->deleteJson(route('training-sessions.destroy', $session))->assertOk();

        $this->assertSame(0, TrainingSession::where('user_id', $user->id)->whereDate('planned_date', '2026-11-29')->count());
    }

    public function test_deleting_todays_planless_session_leaves_today_empty_until_asked(): void
    {
        $user = User::factory()->onboarded()->create();
        $this->planStartingLater($user);
        $session = $this->planless($user, '2026-11-28');

        $this->actingAs($user)->deleteJson(route('training-sessions.destroy', $session))->assertOk();

        $this->assertTrue($user->runnerProfile->fresh()->clearedToday());
        // Kein Modellaufruf: Http::preventStrayRequests() würde ihn melden.
        $this->getJson(route('ai.recommendation.today'))
            ->assertOk()
            ->assertJsonPath('recommendation', null)
            ->assertJsonPath('cleared', true);

        $this->postJson(route('ai.recommendation.restore'))->assertOk();
        $this->assertFalse($user->runnerProfile->fresh()->clearedToday());
    }

    public function test_skipping_todays_planless_session_hides_it_and_leaves_today_empty(): void
    {
        $user = User::factory()->onboarded()->create();
        $this->planStartingLater($user);
        $session = $this->planless($user, '2026-11-28');

        $this->actingAs($user)->patchJson(route('training-sessions.skip', $session), ['reason' => 'Keine Zeit'])->assertOk();

        $this->assertTrue($user->runnerProfile->fresh()->clearedToday());
        $this->get('/dashboard')->assertInertia(fn (Assert $page) => $page->where('today.hero', null));
    }

    public function test_deleting_tomorrows_session_does_not_touch_today(): void
    {
        $user = User::factory()->onboarded()->create();
        $this->planStartingLater($user);
        $session = $this->planless($user, '2026-11-29');

        $this->actingAs($user)->deleteJson(route('training-sessions.destroy', $session))->assertOk();

        $this->assertFalse($user->runnerProfile->fresh()->clearedToday());
    }

    public function test_moving_todays_planless_session_away_leaves_today_empty(): void
    {
        $user = User::factory()->onboarded()->create();
        $this->planStartingLater($user);
        $session = $this->planless($user, '2026-11-28');

        $this->actingAs($user)->patchJson(route('training-sessions.move', $session), ['date' => '2026-11-29'])->assertOk();

        $this->assertSame('2026-11-29', $session->fresh()->planned_date->toDateString());
        $this->assertTrue($user->runnerProfile->fresh()->clearedToday());
        $this->getJson(route('ai.recommendation.today'))->assertOk()->assertJsonPath('recommendation', null);
    }

    public function test_moving_one_of_two_sessions_away_keeps_today(): void
    {
        $user = User::factory()->onboarded()->create();
        $this->planStartingLater($user);
        $this->planless($user, '2026-11-28', ['type' => 'strength', 'title' => 'Kraft', 'steps' => null]);
        $run = $this->planless($user, '2026-11-28');

        $this->actingAs($user)->patchJson(route('training-sessions.move', $run), ['date' => '2026-11-29'])->assertOk();

        $this->assertFalse($user->runnerProfile->fresh()->clearedToday());
    }

    public function test_the_empty_day_ends_at_midnight(): void
    {
        $user = User::factory()->onboarded()->create();
        \App\Models\RunnerProfile::create(['user_id' => $user->id, 'today_cleared_on' => '2026-11-27']);

        $this->assertFalse($user->runnerProfile->fresh()->clearedToday());
    }
}
