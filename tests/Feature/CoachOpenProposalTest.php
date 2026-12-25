<?php

namespace Tests\Feature;

use App\Models\CoachChange;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\SessionRecommendation;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Coach\CoachTools;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Der Coach schlägt auch eine neue Einheit als Karte vor (Jan, 25.12.2026:
 * am Ruhetag stand „locker Rad fahren. Soll ich das eintragen?“ nur als
 * Text): Rad und Schwimmen, am Ruhetag oder leeren Tag, zusätzlich zum Lauf.
 * Nur in der Vorschau.
 */
class CoachOpenProposalTest extends TestCase
{
    use RefreshDatabase;

    /** Ein Freitag. */
    private const TODAY = '2026-12-25';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::TODAY . ' 10:05:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Heute Ruhetag, morgen ein lockerer Lauf. @return array{0: User, 1: TrainingSession, 2: TrainingSession} */
    private function athlete(bool $preview = true): array
    {
        $user  = User::factory()->onboarded()->create(['preview_enabled' => $preview]);
        $event = Event::create(['user_id' => $user->id, 'name' => 'HM', 'event_date' => '2027-04-11', 'race_distance' => 'half_marathon', 'priority' => 'A']);
        $plan  = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.3]);

        $base = ['user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $event->id, 'status' => 'planned', 'intensity' => 'low'];
        $rest = TrainingSession::create($base + ['planned_date' => self::TODAY, 'type' => 'rest', 'title' => 'Ruhetag']);
        $easy = TrainingSession::create($base + ['planned_date' => '2026-12-26', 'type' => 'easy_run', 'title' => 'Locker', 'distance_km' => 8, 'duration_min' => 45, 'zone' => 2]);

        return [$user, $rest, $easy];
    }

    private function propose(User $user, array $step): array
    {
        $out = app(CoachTools::class)->execute($user, 'plan_change', ['mode' => 'propose', 'steps' => [$step]]);

        return [json_decode($out['message'], true), $out['action'] ?? null];
    }

    public function test_without_the_preview_a_bike_on_the_rest_day_is_no_proposal(): void
    {
        [$user] = $this->athlete(preview: false);

        [$result, $action] = $this->propose($user, ['op' => 'set', 'date' => self::TODAY, 'sport' => 'bike', 'duration_min' => 60]);

        $this->assertFalse($result['ok']);
        $this->assertNull($action);
        $this->assertSame(0, SessionRecommendation::count());
    }

    public function test_a_bike_on_the_rest_day_becomes_a_card_and_changes_nothing_yet(): void
    {
        [$user, $rest] = $this->athlete();

        [$result, $action] = $this->propose($user, ['op' => 'set', 'date' => self::TODAY, 'sport' => 'bike', 'duration_min' => 60, 'reason' => 'Beine drehen, keine Intervalle.']);

        $this->assertTrue($result['ok'], json_encode($result));
        // Der Plan ist unverändert: der Ruhetag steht, kein Rad.
        $this->assertNotNull($rest->fresh());
        $this->assertSame(2, TrainingSession::where('user_id', $user->id)->count());
        $this->assertSame(0, CoachChange::count());

        $rec = SessionRecommendation::firstOrFail();
        $this->assertNull($rec->training_session_id);
        $this->assertSame(self::TODAY, $rec->planned_date->toDateString());
        $this->assertTrue($rec->isOpenProposal());
        $this->assertSame('Ruhetag', $rec->before['title']);

        // Die Karte: Sportfarbe über sport_type, Dauer als große Zahl, kein „zusätzlich“.
        $this->assertSame('proposal', $action['type']);
        $this->assertSame('cross_training', $action['after']['type']);
        $this->assertContains($action['after']['sport_type'], TrainingSession::BIKE_SPORTS);
        $this->assertSame(60, (int) $action['after']['duration_min']);
        $this->assertFalse($action['extra']);
        $this->assertSame('Beine drehen, keine Intervalle.', $action['reason']);
        $this->assertArrayNotHasKey('plan_steps', $action['after']);
    }

    public function test_accepting_enters_the_session_and_can_be_undone(): void
    {
        [$user, $rest] = $this->athlete();
        $this->propose($user, ['op' => 'set', 'date' => self::TODAY, 'sport' => 'bike', 'duration_min' => 60]);
        $rec = SessionRecommendation::firstOrFail();

        $this->actingAs($user)->postJson(route('recommendations.accept', $rec))
            ->assertOk()->assertJsonPath('status', 'accepted');

        $today = TrainingSession::where('user_id', $user->id)->whereDate('planned_date', self::TODAY)->get();
        $this->assertCount(1, $today);
        $this->assertSame('cross_training', $today[0]->type);
        $this->assertSame(60, (int) $today[0]->duration_min);
        $this->assertNotNull($today[0]->pinned_at);
        $this->assertNull($rest->fresh());

        // Wie jede Änderung des Coaches: mit Rückgängig.
        $change = CoachChange::firstOrFail();
        $this->assertSame($change->id, $rec->fresh()->after['change_id']);
    }

    public function test_declining_leaves_the_day_as_it_is(): void
    {
        [$user, $rest] = $this->athlete();
        $this->propose($user, ['op' => 'set', 'date' => self::TODAY, 'sport' => 'swim', 'distance_m' => 1000]);
        $rec = SessionRecommendation::firstOrFail();

        $this->actingAs($user)->postJson(route('recommendations.reject', $rec))->assertJsonPath('status', 'rejected');

        $this->assertNotNull($rest->fresh());
        $this->assertSame(2, TrainingSession::where('user_id', $user->id)->count());
    }

    public function test_something_next_to_the_run_is_marked_as_additional(): void
    {
        [$user, , $easy] = $this->athlete();

        [$result, $action] = $this->propose($user, ['op' => 'add', 'date' => '2026-12-26', 'sport' => 'bike', 'duration_min' => 45]);

        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertTrue($action['extra']);
        $this->assertEmpty($action['before']);

        $this->assertTrue(SessionRecommendation::firstOrFail()->accept());
        $day = TrainingSession::where('user_id', $user->id)->whereDate('planned_date', '2026-12-26')->get();
        $this->assertCount(2, $day);
        $this->assertSame('easy_run', $easy->fresh()->type);
    }

    public function test_bike_instead_of_the_easy_run_is_a_card_too(): void
    {
        [$user, , $easy] = $this->athlete();

        [$result, $action] = $this->propose($user, ['op' => 'set', 'session_id' => $easy->id, 'sport' => 'bike']);

        $this->assertTrue($result['ok'], json_encode($result));
        $this->assertSame('Locker', $action['before']['title']);
        $this->assertSame('easy_run', $easy->fresh()->type);

        SessionRecommendation::firstOrFail()->accept();
        $this->assertSame('cross_training', $easy->fresh()->type);
    }

    public function test_a_second_run_on_the_day_is_refused_as_a_proposal(): void
    {
        [$user] = $this->athlete();

        [$result] = $this->propose($user, ['op' => 'add', 'date' => '2026-12-26', 'sport' => 'run', 'duration_min' => 30]);

        $this->assertFalse($result['ok']);
        $this->assertSame(0, SessionRecommendation::count());
    }

    public function test_a_proposal_for_a_day_that_has_passed_expires(): void
    {
        [$user] = $this->athlete();
        $this->propose($user, ['op' => 'set', 'date' => self::TODAY, 'sport' => 'bike', 'duration_min' => 60]);
        $rec = SessionRecommendation::firstOrFail();

        // Am selben Tag bleibt er offen.
        SessionRecommendation::expireStale();
        $this->assertTrue($rec->fresh()->isOpen());

        Carbon::setTestNow('2026-12-26 08:00:00');
        $this->assertFalse($rec->fresh()->accept());
        $this->assertSame(SessionRecommendation::STATUS_EXPIRED, $rec->fresh()->status);
        $this->assertSame(0, CoachChange::count());
    }

    public function test_the_nightly_cleanup_expires_it_too(): void
    {
        [$user] = $this->athlete();
        $this->propose($user, ['op' => 'set', 'date' => self::TODAY, 'sport' => 'bike', 'duration_min' => 60]);

        Carbon::setTestNow('2026-12-26 00:10:00');
        SessionRecommendation::expireStale();

        $this->assertSame(SessionRecommendation::STATUS_EXPIRED, SessionRecommendation::firstOrFail()->status);
    }

    public function test_the_old_kind_of_proposal_is_unchanged(): void
    {
        [$user, , $easy] = $this->athlete();

        [$result] = $this->propose($user, ['op' => 'set', 'session_id' => $easy->id, 'duration_min' => 35]);

        $this->assertTrue($result['ok']);
        $rec = SessionRecommendation::firstOrFail();
        $this->assertSame($easy->id, $rec->training_session_id);
        $this->assertFalse($rec->isOpenProposal());
    }
}
