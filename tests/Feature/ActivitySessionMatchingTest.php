<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Event;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\ActivityImportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Gemeldet von Jan am 28.11.2026: „Lockerer Formhaltelauf" 5,5 km / 30 min
 * geplant (vom Coach am Nachmittag gekürzt), 5,5 km gelaufen — die Einheit
 * blieb offen, der Lauf stand daneben als ungeplante Zusatzeinheit.
 *
 * Ursache: der Abgleich suchte nur Einheiten des AKTIVEN Plans. Jans Plan
 * startet erst am 30.11., die Einheit hing an keinem Plan
 * (`training_plan_id = NULL`) — wie jeder angenommene Tagesvorschlag vor dem
 * Planstart, jedes eingeplante Builder-Workout und was der Coach dann einträgt.
 */
class ActivitySessionMatchingTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-11-28';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-28 19:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: User, 1: TrainingPlan} */
    private function athlete(): array
    {
        $user  = User::factory()->onboarded()->create();
        $event = Event::create([
            'user_id' => $user->id, 'name' => 'Halbmarathon', 'event_date' => '2027-04-11',
            'race_distance' => 'half_marathon', 'priority' => 'A', 'plan_start_date' => '2026-11-30',
            'target_time_hours' => 1, 'target_time_minutes' => 25,
        ]);
        $plan = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);

        return [$user, $plan];
    }

    private function plannedSession(User $user, ?TrainingPlan $plan, array $attrs = []): TrainingSession
    {
        return TrainingSession::create(array_merge([
            'user_id' => $user->id, 'training_plan_id' => $plan?->id, 'event_id' => $plan?->event_id,
            'planned_date' => self::DAY, 'type' => 'easy_run', 'title' => 'Lockerer Formhaltelauf',
            'distance_km' => 5.5, 'duration_min' => 30, 'pace_target' => '5:00–6:00', 'zone' => 2,
            'intensity' => 'low', 'status' => 'planned', 'pinned_at' => now(), 'workout_variant' => 'locker',
        ], $attrs));
    }

    private function runActivity(User $user, string $type = 'Run', string $date = self::DAY): Activity
    {
        return Activity::create([
            'user_id' => $user->id, 'garmin_activity_id' => random_int(1, 999999), 'source' => 'garmin',
            'name' => 'Hannover - Lockerer Formhaltelauf', 'type' => $type,
            'start_date' => "{$date} 18:10:08", 'distance' => 5450, 'moving_time' => 1800,
            'elapsed_time' => 1810, 'average_speed' => 3.03,
        ]);
    }

    public function test_jans_run_completes_the_planless_session_before_the_plan_starts(): void
    {
        [$user] = $this->athlete();
        $session = $this->plannedSession($user, null);
        $run     = $this->runActivity($user);

        app(ActivityImportService::class)->matchActivityToSession($user->id, $run);

        $session->refresh();
        $this->assertSame('completed', $session->status);
        $this->assertSame($run->id, $session->activity_id);
        $this->assertEqualsWithDelta(5.45, (float) $session->distance_km, 0.001);
        $this->assertSame('Lockerer Formhaltelauf', $session->title, 'der geplante Titel bleibt');
        $this->assertEqualsWithDelta(5.5, (float) $session->planned_snapshot['distance_km'], 0.001);
        $this->assertSame(1, TrainingSession::where('user_id', $user->id)->count(), 'keine ungeplante Zusatzeinheit');
    }

    public function test_a_session_of_the_active_plan_still_matches(): void
    {
        [$user, $plan] = $this->athlete();
        $session = $this->plannedSession($user, $plan);

        app(ActivityImportService::class)->matchActivityToSession($user->id, $this->runActivity($user));

        $this->assertSame('completed', $session->fresh()->status);
    }

    public function test_a_leftover_of_an_old_plan_is_not_matched(): void
    {
        [$user, $plan] = $this->athlete();
        $old = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $plan->event_id, 'sessions' => [], 'is_active' => false]);
        $stale = $this->plannedSession($user, $old);

        app(ActivityImportService::class)->matchActivityToSession($user->id, $this->runActivity($user));

        $this->assertSame('planned', $stale->fresh()->status);
        $this->assertTrue(TrainingSession::where('user_id', $user->id)->where('was_unplanned', true)->exists());
    }

    public function test_a_run_goes_to_the_planned_run_not_to_a_rest_day_beside_it(): void
    {
        [$user, $plan] = $this->athlete();
        $rest    = $this->plannedSession($user, $plan, ['type' => 'rest', 'title' => 'Ruhetag', 'sort_order' => 0, 'distance_km' => null]);
        $session = $this->plannedSession($user, null, ['sort_order' => 1]);

        app(ActivityImportService::class)->matchActivityToSession($user->id, $this->runActivity($user));

        $this->assertSame('completed', $session->fresh()->status);
        $this->assertNotNull($rest->fresh(), 'der Ruhetag bleibt stehen');
    }

    public function test_a_treadmill_run_completes_the_planned_run(): void
    {
        [$user, $plan] = $this->athlete();
        $session = $this->plannedSession($user, $plan);

        app(ActivityImportService::class)->matchActivityToSession($user->id, $this->runActivity($user, 'VirtualRun'));

        $session->refresh();
        $this->assertSame('completed', $session->status);
        $this->assertSame('VirtualRun', $session->sport_type);
        $this->assertSame(1, TrainingSession::where('user_id', $user->id)->count());
    }

    public function test_the_athlete_links_an_unplanned_run_by_hand(): void
    {
        [$user, $plan] = $this->athlete();
        $session = $this->plannedSession($user, $plan, ['planned_date' => '2026-11-27']);
        $run     = $this->runActivity($user);
        app(ActivityImportService::class)->matchActivityToSession($user->id, $run);
        $extra = TrainingSession::where('activity_id', $run->id)->firstOrFail();
        $this->assertTrue((bool) $extra->was_unplanned);
        $extra->update(['coach_review' => 'Schön locker.', 'reviewed_at' => now()]);

        $this->actingAs($user)->get(route('activities.show', $run))
            ->assertInertia(fn ($page) => $page->where('linkable.0.id', $session->id));

        $this->actingAs($user)->post(route('activities.link', $run), ['session_id' => $session->id])->assertRedirect();

        $session->refresh();
        $this->assertSame('completed', $session->status);
        $this->assertSame($run->id, $session->activity_id);
        $this->assertSame(self::DAY, $session->planned_date->toDateString(), 'rückt auf den Tag des Laufs');
        $this->assertSame('Schön locker.', $session->coach_review, 'das Review zieht mit');
        $this->assertNull($extra->fresh(), 'die Zusatzeinheit ist weg');
        $this->assertSame('rest', TrainingSession::where('user_id', $user->id)->whereDate('planned_date', '2026-11-27')->value('type'));
    }

    public function test_no_link_to_someone_elses_session(): void
    {
        [$user] = $this->athlete();
        [$other] = $this->athlete();
        $foreign = $this->plannedSession($other, null);
        $run     = $this->runActivity($user);

        $this->actingAs($user)->post(route('activities.link', $run), ['session_id' => $foreign->id])->assertStatus(422);
        $this->assertSame('planned', $foreign->fresh()->status);
    }

    public function test_a_planned_run_hides_the_link_list(): void
    {
        [$user, $plan] = $this->athlete();
        $this->plannedSession($user, $plan);
        $this->plannedSession($user, $plan, ['planned_date' => '2026-11-29', 'title' => 'Morgen']);
        $run = $this->runActivity($user);
        app(ActivityImportService::class)->matchActivityToSession($user->id, $run);

        $this->actingAs($user)->get(route('activities.show', $run))
            ->assertInertia(fn ($page) => $page->where('linkable', []));
    }

    /**
     * Folgefehler, gemeldet von Jan am selben Abend: nach dem Abgleich stand
     * die Einheit auf „Heute“ weiter als „Eingeplant“ mit den Sollwerten und
     * ohne Details, während das Widget sie als erledigt zeigte.
     */
    public function test_today_shows_the_completed_planless_session_as_done(): void
    {
        [$user] = $this->athlete();
        $session  = $this->plannedSession($user, null);
        $activity = $this->runActivity($user);
        $activity->update(['distance' => 5730]);
        app(ActivityImportService::class)->matchActivityToSession($user->id, $activity);

        $this->actingAs($user)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('today.hero.slides.0.id', $session->id)
            ->where('today.hero.slides.0.status', 'completed')
            ->where('today.hero.slides.0.badge', 'Erledigt')
            ->where('today.hero.slides.0.activity_id', $activity->id)
            ->where('today.hero.slides.0.measured', true)
            ->where('today.hero.slides.0.distance_km', fn ($km) => abs((float) $km - 5.7) < 0.01)
            // Der Lauf steht einmal da, nicht noch einmal als eigene Folie.
            ->has('today.hero.slides', 1));
    }

    public function test_today_shows_an_open_planless_session_as_planned(): void
    {
        [$user] = $this->athlete();
        $session = $this->plannedSession($user, null);

        $this->actingAs($user)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
            ->where('today.hero.slides.0.id', $session->id)
            ->where('today.hero.slides.0.status', 'planned')
            ->where('today.hero.slides.0.activity_id', null)
            ->missing('today.hero.slides.0.measured'));
    }
}
