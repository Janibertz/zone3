<?php

namespace Tests\Feature;

use App\Jobs\RegeneratePlanJob;
use App\Models\Activity;
use App\Models\CoachChange;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\SessionMove;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\ActivityDeletionService;
use App\Services\ActivityImportService;
use App\Services\Coach\CoachPatterns;
use App\Services\Coach\PlanChange;
use App\Services\PlanContextBuilder;
use App\Services\PlanInterviewService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * „Verpasst“ (B10 der Plattform-Analyse, Jan 04.12.2026).
 *
 * Bis dahin blieb eine Einheit, deren Tag ohne Training verstrich, für immer
 * `planned` — jede Abfrage „was ist geplant“ musste selbst wissen, ob sie
 * Vergangenes meint, und der Coach-Satz versprach „noch drei Einheiten, dann
 * steht die Woche“ mit einer Einheit vom Montag darin.
 *
 * Jans Regeln: verpasst zählt in „gelaufen von geplant“ weiter als geplant
 * („Ausgelassen ist deine Entscheidung, verpasst nicht“), und nachholen
 * bleibt möglich.
 *
 * Heute ist Mittwoch, 09.12.2026.
 */
class MissedSessionsTest extends TestCase
{
    use RefreshDatabase;

    private const TODAY     = '2026-12-09';
    private const YESTERDAY = '2026-12-08';
    private const MONDAY    = '2026-12-07';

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

    /** @return array{0: User, 1: TrainingPlan} */
    private function athlete(): array
    {
        $user  = User::factory()->onboarded()->create();
        $event = Event::create([
            'user_id' => $user->id, 'name' => 'HM', 'event_date' => '2027-04-11',
            'race_distance' => 'half_marathon', 'priority' => 'A', 'plan_start_date' => '2026-11-30',
        ]);
        $plan = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);
        $week = [];
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $d) {
            $week[$d] = ['available' => true, 'duration_min' => 60];
        }
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.5, 'weekly_availability' => $week]);

        return [$user->fresh(), $plan];
    }

    private function unit(User $user, ?TrainingPlan $plan, string $date, array $attrs = []): TrainingSession
    {
        return TrainingSession::create(array_merge([
            'user_id' => $user->id, 'training_plan_id' => $plan?->id, 'event_id' => $plan?->event_id,
            'planned_date' => $date, 'type' => 'easy_run', 'title' => 'Lockerer Lauf', 'description' => '',
            'distance_km' => 8.0, 'duration_min' => 48, 'pace_target' => '5:40–6:10', 'zone' => 2,
            'intensity' => 'low', 'status' => 'planned', 'sort_order' => 1,
        ], $attrs));
    }

    private function ran(User $user, string $date): Activity
    {
        return Activity::create([
            'user_id' => $user->id, 'source' => Activity::SOURCE_GARMIN, 'garmin_activity_id' => random_int(1000, 999999),
            'name' => 'Abendlauf', 'type' => 'Run', 'distance' => 7800, 'moving_time' => 2700, 'elapsed_time' => 2750,
            'average_speed' => 2.9, 'start_date' => "{$date} 18:30:00",
        ]);
    }

    // ── Wann eine Einheit „verpasst“ wird ───────────────────────────────

    public function test_the_night_marks_what_stayed_open_but_no_rest_day_and_nothing_of_today(): void
    {
        [$user, $plan] = $this->athlete();
        $run      = $this->unit($user, $plan, self::YESTERDAY);
        $strength = $this->unit($user, $plan, self::YESTERDAY, ['type' => 'strength', 'title' => 'Kraft', 'distance_km' => null, 'sort_order' => 2]);
        $planless = $this->unit($user, null, self::MONDAY, ['title' => 'Vom Coach']);
        $rest     = $this->unit($user, $plan, '2026-12-06', ['type' => 'rest', 'title' => 'Ruhetag', 'distance_km' => null]);
        $skipped  = $this->unit($user, $plan, '2026-12-05', ['status' => 'skipped']);
        $done     = $this->unit($user, $plan, '2026-12-04', ['status' => 'completed']);
        $today    = $this->unit($user, $plan, self::TODAY);
        $tomorrow = $this->unit($user, $plan, '2026-12-10');

        $this->artisan('sessions:mark-missed')->assertSuccessful();

        $this->assertSame('missed', $run->fresh()->status);
        $this->assertSame('missed', $strength->fresh()->status);
        $this->assertSame('missed', $planless->fresh()->status, 'auch ohne Plan');
        $this->assertSame('planned', $rest->fresh()->status, 'ein Ruhetag wird nicht verpasst');
        $this->assertSame('skipped', $skipped->fresh()->status);
        $this->assertSame('completed', $done->fresh()->status);
        $this->assertSame('planned', $today->fresh()->status, 'heute ist noch nicht vorbei');
        $this->assertSame('planned', $tomorrow->fresh()->status);

        // Ein zweiter Lauf findet nichts mehr.
        $this->assertSame(0, TrainingSession::markMissed());
    }

    public function test_the_migration_marks_the_rows_that_were_already_there(): void
    {
        [$user, $plan] = $this->athlete();
        $old  = $this->unit($user, $plan, '2026-10-12');
        $rest = $this->unit($user, $plan, '2026-10-13', ['type' => 'rest', 'title' => 'Ruhetag']);
        $next = $this->unit($user, $plan, '2026-12-11');
        DB::table('training_sessions')->where('id', $old->id)->update(['updated_at' => '2026-10-10 08:00:00']);

        (require database_path('migrations/2026_12_04_190000_mark_past_open_sessions_missed.php'))->up();

        $this->assertSame('missed', $old->fresh()->status);
        $this->assertSame('2026-10-10 08:00:00', DB::table('training_sessions')->where('id', $old->id)->value('updated_at'), 'die alte Zeile behält ihr Änderungsdatum');
        $this->assertSame('planned', $rest->fresh()->status);
        $this->assertSame('planned', $next->fresh()->status);
    }

    // ── Der Lauf kommt doch noch ────────────────────────────────────────

    public function test_a_run_that_arrives_late_still_completes_the_missed_session(): void
    {
        // Die Uhr synchronisiert erst am Morgen danach.
        [$user, $plan] = $this->athlete();
        $session = $this->unit($user, $plan, self::YESTERDAY, ['status' => 'missed']);
        $run     = $this->ran($user, self::YESTERDAY);

        app(ActivityImportService::class)->matchActivityToSession($user->id, $run);

        $session->refresh();
        $this->assertSame('completed', $session->status);
        $this->assertSame($run->id, $session->activity_id);
        $this->assertEqualsWithDelta(8.0, (float) $session->planned_snapshot['distance_km'], 0.001);
        $this->assertSame(1, TrainingSession::where('user_id', $user->id)->count(), 'keine ungeplante Zusatzeinheit');
    }

    public function test_a_missed_session_can_be_linked_by_hand(): void
    {
        [$user, $plan] = $this->athlete();
        $session = $this->unit($user, $plan, self::MONDAY, ['status' => 'missed']);
        $run     = $this->ran($user, self::TODAY);
        app(ActivityImportService::class)->matchActivityToSession($user->id, $run);

        $this->actingAs($user)->get(route('activities.show', $run))
            ->assertInertia(fn ($page) => $page->where('linkable.0.id', $session->id));
        $this->actingAs($user)->post(route('activities.link', $run), ['session_id' => $session->id])->assertRedirect();

        $session->refresh();
        $this->assertSame('completed', $session->status);
        $this->assertSame($run->id, $session->activity_id);
        $this->assertSame(self::TODAY, $session->planned_date->toDateString());
    }

    public function test_deleting_the_run_of_a_past_day_leaves_the_session_missed(): void
    {
        [$user, $plan] = $this->athlete();
        $past  = $this->unit($user, $plan, self::YESTERDAY);
        $today = $this->unit($user, $plan, self::TODAY);
        $import = app(ActivityImportService::class);
        $import->matchActivityToSession($user->id, $runPast = $this->ran($user, self::YESTERDAY));
        $import->matchActivityToSession($user->id, $runToday = $this->ran($user, self::TODAY));
        $this->assertSame('completed', $past->fresh()->status);

        app(ActivityDeletionService::class)->delete($runPast);
        app(ActivityDeletionService::class)->delete($runToday);

        $this->assertSame('missed', $past->fresh()->status, 'der Tag ist vorbei: nicht wieder „geplant“');
        $this->assertSame('planned', $today->fresh()->status);
        $this->assertEqualsWithDelta(8.0, (float) $past->fresh()->distance_km, 0.001);
    }

    // ── Nachholen ───────────────────────────────────────────────────────

    public function test_catching_up_moves_it_to_today_and_it_is_planned_again(): void
    {
        [$user, $plan] = $this->athlete();
        $session = $this->unit($user, $plan, self::YESTERDAY, ['status' => 'missed']);

        $this->actingAs($user)->getJson(route('training-sessions.show', $session))
            ->assertOk()
            ->assertJsonPath('session.status', 'missed')
            ->assertJsonPath('session.can_move', true)
            ->assertJsonPath('session.can_change', false);

        // Nicht in die Vergangenheit, und löschen lässt sie sich nicht.
        $this->actingAs($user)->patchJson(route('training-sessions.move', $session), ['date' => self::MONDAY])->assertStatus(422);
        $this->actingAs($user)->deleteJson(route('training-sessions.destroy', $session))->assertStatus(422);

        $this->actingAs($user)->patchJson(route('training-sessions.move', $session), ['date' => self::TODAY])->assertOk();

        $session->refresh();
        $this->assertSame('planned', $session->status);
        $this->assertSame(self::TODAY, $session->planned_date->toDateString());
        $this->assertNotNull($session->pinned_at, 'eine Neuberechnung nimmt sie nicht weg');

        $move = SessionMove::where('training_session_id', $session->id)->firstOrFail();
        $this->assertSame('athlet', $move->source);

        // Der verstrichene Plantag bleibt kein Loch, und der Ruhetag dort wird nie „verpasst“.
        $left = TrainingSession::where('user_id', $user->id)->whereDate('planned_date', self::YESTERDAY)->get();
        $this->assertSame(['rest'], $left->pluck('type')->all());
        $this->assertSame(0, TrainingSession::markMissed());
    }

    public function test_marking_it_skipped_is_a_decision_and_starts_no_regeneration(): void
    {
        [$user, $plan] = $this->athlete();
        $session = $this->unit($user, $plan, self::YESTERDAY, ['status' => 'missed']);

        $this->actingAs($user)->patchJson(route('training-sessions.skip', $session), ['reason' => 'Keine Zeit'])->assertOk();

        $this->assertSame('skipped', $session->fresh()->status);
        $this->assertSame('Keine Zeit', $session->fresh()->skip_reason);
        Queue::assertNotPushed(RegeneratePlanJob::class);
        $this->assertFalse((bool) $plan->fresh()->needs_plan_update);
    }

    public function test_strength_without_a_watch_is_ticked_off_the_day_after(): void
    {
        [$user, $plan] = $this->athlete();
        $session = $this->unit($user, $plan, self::YESTERDAY, ['type' => 'strength', 'title' => 'Kraft', 'distance_km' => null, 'status' => 'missed']);

        // Eine verpasste Planeinheit öffnet das Details-Sheet; dort stand
        // über einer Krafteinheit „Lauf“, weil das Sportlabel ohne Sportart
        // so heißt.
        $this->actingAs($user)->getJson(route('training-sessions.show', $session))
            ->assertOk()
            ->assertJsonPath('session.sport_label', null);

        $this->actingAs($user)->patchJson(route('training-sessions.complete', $session))->assertOk();

        $this->assertSame('completed', $session->fresh()->status);
    }

    public function test_the_coach_catches_up_by_moving_and_undo_puts_it_back(): void
    {
        [$user, $plan] = $this->athlete();
        $session = $this->unit($user, $plan, self::YESTERDAY, ['status' => 'missed']);

        $result = app(PlanChange::class)->run($user, [['op' => 'move', 'session_id' => $session->id, 'to_date' => self::TODAY]], 'apply');

        $this->assertTrue($result['ok'], json_encode($result, JSON_UNESCAPED_UNICODE));
        $session->refresh();
        $this->assertSame('planned', $session->status);
        $this->assertSame(self::TODAY, $session->planned_date->toDateString());

        $this->actingAs($user)->postJson(route('coach.changes.undo', $result['change_id']))->assertOk();

        $session->refresh();
        $this->assertSame('missed', $session->status);
        $this->assertSame(self::YESTERDAY, $session->planned_date->toDateString());
        $this->assertSame(1, TrainingSession::where('user_id', $user->id)->count(), 'der Ruhetag-Füller ist wieder weg');
        $this->assertNotNull(CoachChange::find($result['change_id'])->undone_at);
    }

    public function test_the_coach_cannot_rewrite_a_missed_session_or_move_it_into_the_past(): void
    {
        [$user, $plan] = $this->athlete();
        $session = $this->unit($user, $plan, self::YESTERDAY, ['status' => 'missed']);

        $past = app(PlanChange::class)->run($user, [['op' => 'move', 'session_id' => $session->id, 'to_date' => self::MONDAY]], 'apply');
        $this->assertFalse($past['ok']);

        $gone = app(PlanChange::class)->run($user, [['op' => 'remove', 'session_id' => $session->id]], 'apply');
        $this->assertFalse($gone['ok']);
        $this->assertStringContainsString('verpasst', $gone['rejected'][0]);
        $this->assertStringContainsString('move', $gone['rejected'][0], 'der Coach erfährt, wie nachholen geht');

        $this->assertSame('missed', $session->fresh()->status);
    }

    // ── Wer verpasste Einheiten wie zählt ───────────────────────────────

    public function test_a_missed_workout_does_not_count_as_run_for_the_rotation(): void
    {
        [$user, $plan] = $this->athlete();
        $this->unit($user, $plan, '2026-12-01', ['type' => 'interval', 'status' => 'completed', 'workout_variant' => 'vo2_1000']);
        $this->unit($user, $plan, '2026-12-03', ['type' => 'tempo_run', 'status' => 'missed', 'workout_variant' => 'schwelle_bloecke']);
        $this->unit($user, $plan, '2026-12-05', ['type' => 'tempo_run', 'status' => 'skipped', 'workout_variant' => 'wechseltempo']);

        $history = app(PlanContextBuilder::class)->build($user, $plan->event)->skeleton['workout_history'];

        $this->assertArrayHasKey('vo2_1000', $history);
        $this->assertArrayNotHasKey('schwelle_bloecke', $history, 'was nicht gelaufen wurde, sperrt den Baustein nicht');
        $this->assertArrayNotHasKey('wechseltempo', $history);
    }

    public function test_the_interview_counts_missed_as_fallen_out(): void
    {
        [$user, $plan] = $this->athlete();
        foreach (['2026-11-30', '2026-12-01', '2026-12-02'] as $d) {
            $this->unit($user, $plan, $d, ['status' => 'completed']);
        }
        $this->unit($user, $plan, '2026-12-03', ['status' => 'missed']);
        $this->unit($user, $plan, '2026-12-04', ['status' => 'skipped']);

        $adherence = app(PlanInterviewService::class)->prefill($user)['adherence'];

        $this->assertSame(3, $adherence['completed']);
        $this->assertSame(2, $adherence['skipped']);
        $this->assertSame(40, (int) $adherence['skip_pct']);
    }

    public function test_a_weekday_that_keeps_being_missed_is_a_pattern(): void
    {
        [$user] = $this->athlete();
        $monday = Carbon::parse(self::MONDAY)->subWeeks(8);
        for ($w = 0; $w < 8; $w++) {
            foreach ([0, 2, 4, 6] as $d) {
                $date = $monday->copy()->addWeeks($w)->addDays($d);
                $this->unit($user, null, $date->toDateString(), ['status' => $d === 2 && $w % 2 === 0 ? 'missed' : 'completed']);
            }
        }

        $days = app(CoachPatterns::class)->skipDays($user);

        $this->assertCount(1, $days);
        $this->assertSame('wednesday', $days[0]['key']);
        $this->assertSame(4, $days[0]['missed']);
    }
}
