<?php

namespace Tests\Feature;

use App\Jobs\RegeneratePlanJob;
use App\Models\Activity;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\ActivityImportService;
use App\Services\AI\TrainingPlanGenerator;
use App\Services\PlanContext;
use App\Services\PlanContextBuilder;
use App\Services\PlanRevisionRecorder;
use App\Services\WebPushService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Paket 1 der Plattform-Analyse (04.12.2026), Befunde B2 und B3.
 *
 * B2: Beide Plan-Jobs glichen Läufe im Planfenster mit einem eigenen Block
 * ab — ohne Schnappschuss, und sie löschten jede andere Einheit, an der der
 * Lauf hing. Jetzt gilt die Regel des Imports
 * ({@see ActivityImportService::matchWindow()}).
 *
 * B3: Die Schreibphase lief ohne Transaktion. Ein Abbruch mittendrin ließ
 * den Athleten ohne Plan zurück.
 */
class PlanJobMatchingTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-12-02';

    private User $user;
    private Event $event;
    private TrainingPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-02 19:00:00');
        Queue::fake();

        $this->user = User::factory()->onboarded()->create();

        $days = [];
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
            $days[$day] = ['available' => true, 'duration_min' => 90];
        }
        RunnerProfile::create([
            'user_id' => $this->user->id, 'threshold_speed' => 5.0, 'weekly_availability' => $days,
        ]);

        $this->event = Event::create([
            'user_id' => $this->user->id, 'name' => 'Zielrennen', 'event_date' => '2027-02-07',
            'race_distance' => 'half_marathon', 'priority' => 'A',
            'target_time_hours' => 1, 'target_time_minutes' => 45,
        ]);

        $this->plan = TrainingPlan::create([
            'user_id' => $this->user->id, 'event_id' => $this->event->id, 'sessions' => [],
        ]);
        $this->plan->forceFill(['is_active' => true, 'needs_plan_update' => false])->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function unit(array $attrs = []): TrainingSession
    {
        return TrainingSession::create(array_merge([
            'user_id' => $this->user->id, 'training_plan_id' => $this->plan->id, 'event_id' => $this->event->id,
            'planned_date' => self::DAY, 'type' => 'easy_run', 'title' => 'Lockerer Lauf',
            'distance_km' => 8.0, 'duration_min' => 48, 'pace_target' => '5:40–6:10', 'zone' => 2,
            'intensity' => 'low', 'status' => 'planned',
        ], $attrs));
    }

    private function activity(array $attrs = []): Activity
    {
        return Activity::create(array_merge([
            'user_id' => $this->user->id, 'source' => Activity::SOURCE_GARMIN, 'garmin_activity_id' => random_int(1000, 999999),
            'name' => 'Abendlauf', 'type' => 'Run', 'distance' => 7300, 'moving_time' => 2520, 'elapsed_time' => 2560,
            'average_speed' => 2.9, 'start_date' => self::DAY . ' 17:30:00',
        ], $attrs));
    }

    private function matchWindow(): void
    {
        app(ActivityImportService::class)->matchWindow($this->user, $this->plan, self::DAY, '2026-12-16');
    }

    /** Ein Modell, das für jeden offenen Tag des Gerüsts genau dessen Slots liefert. */
    private function fakeGenerator(): void
    {
        $this->mock(TrainingPlanGenerator::class, function ($m) {
            $m->shouldReceive('withCoach')->andReturnSelf();
            $m->shouldReceive('forUser')->andReturnSelf();
            $m->shouldReceive('generateEventTrainingPlan')->andReturnUsing(function (PlanContext $c) {
                $out = [];
                foreach ($c->skeleton['days'] as $date => $day) {
                    if ($day['finalized'] || ! empty($day['kept'])) {
                        continue;
                    }
                    $types = ($day['available'] && empty($day['rest']) && ! empty($day['slots']))
                        ? array_column($day['slots'], 'type') : ['rest'];
                    foreach ($types as $type) {
                        $out[] = [
                            'date' => $date, 'type' => $type, 'title' => 'NEU', 'description' => '',
                            'distance_km' => $type === 'rest' ? 0 : 6, 'duration_min' => $type === 'rest' ? 0 : 35,
                            'intensity' => $type === 'rest' ? 'rest' : 'low',
                        ];
                    }
                }

                return $out;
            });
        });
    }

    // ── B2: ein Abgleich ─────────────────────────────────────────────────

    public function test_a_run_in_the_window_completes_the_planned_session_with_a_snapshot(): void
    {
        $planned = $this->unit();
        $run     = $this->activity();

        $this->matchWindow();

        $planned->refresh();
        $this->assertSame('completed', $planned->status);
        $this->assertSame($run->id, $planned->activity_id);
        $this->assertEquals(7.3, $planned->distance_km);
        $this->assertSame('Lockerer Lauf', $planned->planned_snapshot['title']);
        $this->assertEquals(8.0, $planned->planned_snapshot['distance_km']);
        $this->assertSame(1, TrainingSession::where('activity_id', $run->id)->count());
    }

    /**
     * Der Kern von B2: ein eingeplantes Workout ohne Plan, das der Lauf schon
     * erfüllt hat, wurde vom Plan-Job gelöscht — mit Bewertung und Review.
     */
    public function test_a_scheduled_session_the_run_already_completed_is_never_deleted(): void
    {
        $run   = $this->activity();
        $built = $this->unit([
            'training_plan_id' => null, 'event_id' => null, 'title' => 'Eigenes Workout', 'pinned_at' => now(),
            'status' => 'completed', 'activity_id' => $run->id, 'rating' => 4, 'coach_review' => 'Sauber gelaufen.',
            'planned_snapshot' => ['type' => 'easy_run', 'title' => 'Eigenes Workout', 'distance_km' => 7.0],
        ]);
        $planned = $this->unit();

        $this->matchWindow();

        $built->refresh();
        $this->assertSame('completed', $built->status);
        $this->assertSame($run->id, $built->activity_id);
        $this->assertSame(4, $built->rating);
        $this->assertNull($built->training_plan_id, 'Eine Einheit ohne Plan bleibt ohne Plan');
        $this->assertSame('planned', $planned->refresh()->status, 'Der Athlet darf zweimal laufen');
    }

    public function test_an_import_extra_gives_way_to_the_planned_session_and_keeps_the_review(): void
    {
        $run   = $this->activity();
        $extra = $this->unit([
            'title' => 'Abendlauf', 'was_unplanned' => true, 'status' => 'completed', 'activity_id' => $run->id,
            'distance_km' => 7.3, 'coach_review' => 'Guter Lauf.', 'reviewed_at' => now(), 'rating' => 5, 'sort_order' => 999,
        ]);
        $planned = $this->unit();

        $this->matchWindow();

        $this->assertNull(TrainingSession::find($extra->id), 'Die Zusatzeinheit des Imports weicht');
        $planned->refresh();
        $this->assertSame('completed', $planned->status);
        $this->assertSame($run->id, $planned->activity_id);
        $this->assertSame('Guter Lauf.', $planned->coach_review);
        $this->assertSame(5, $planned->rating);
        $this->assertEquals(8.0, $planned->planned_snapshot['distance_km']);
    }

    /** Vorher: Ruhetag gelöscht und eine ZWEITE Einheit für denselben Lauf angelegt. */
    public function test_a_run_on_a_rest_day_stays_one_session(): void
    {
        $run = $this->activity();
        $this->unit([
            'title' => 'Abendlauf', 'was_unplanned' => true, 'status' => 'completed', 'activity_id' => $run->id, 'sort_order' => 999,
        ]);
        $rest = $this->unit(['type' => 'rest', 'title' => 'Ruhetag', 'distance_km' => null, 'duration_min' => null]);

        $this->matchWindow();

        $this->assertNull(TrainingSession::find($rest->id));
        $this->assertSame(1, TrainingSession::where('activity_id', $run->id)->count());
    }

    public function test_a_completed_session_of_an_earlier_plan_moves_to_the_new_plan(): void
    {
        $old = TrainingPlan::create(['user_id' => $this->user->id, 'event_id' => $this->event->id, 'sessions' => []]);
        $run = $this->activity();
        $done = $this->unit([
            'training_plan_id' => $old->id, 'status' => 'completed', 'activity_id' => $run->id,
            'planned_snapshot' => ['type' => 'easy_run', 'title' => 'Lockerer Lauf'],
        ]);

        $this->matchWindow();

        $this->assertSame($this->plan->id, $done->refresh()->training_plan_id);
        $this->assertSame('completed', $done->status);
    }

    public function test_a_ride_completes_the_planned_bike_session(): void
    {
        $bike = $this->unit([
            'type' => 'cross_training', 'sport_type' => 'VirtualRide', 'title' => 'Rad locker',
            'distance_km' => null, 'duration_min' => 60, 'pace_target' => null,
        ]);
        $ride = $this->activity(['type' => 'VirtualRide', 'name' => 'Zwift', 'distance' => 25000, 'moving_time' => 3600, 'average_speed' => 6.9]);

        $this->matchWindow();

        $bike->refresh();
        $this->assertSame('completed', $bike->status);
        $this->assertSame($ride->id, $bike->activity_id);
        $this->assertNotNull($bike->planned_snapshot);
    }

    /** Der Plan ist eben mit diesem Lauf im Kontext geschrieben worden — kein neuer Anlass. */
    public function test_an_unplanned_run_in_the_window_does_not_ask_for_another_regeneration(): void
    {
        $run = $this->activity();

        $this->matchWindow();

        $this->assertSame(1, TrainingSession::where('activity_id', $run->id)->where('was_unplanned', true)->count());
        $this->assertFalse((bool) $this->plan->refresh()->needs_plan_update);
    }

    // ── B3: alles oder nichts ────────────────────────────────────────────

    public function test_a_failed_write_leaves_the_old_plan_untouched(): void
    {
        $this->plan->forceFill(['needs_plan_update' => true])->save();

        $done = $this->unit([
            'planned_date' => '2026-12-01', 'status' => 'completed', 'title' => 'Gestern erledigt',
        ]);
        // Ein Tag mit falschem Inhalt: die Neuberechnung muss schreiben.
        $skeleton = app(PlanContextBuilder::class)->build($this->user->fresh(), $this->event)->skeleton;
        foreach ($skeleton['days'] as $date => $day) {
            $this->unit(['planned_date' => $date, 'type' => 'strength', 'title' => 'Alt', 'distance_km' => null]);
        }
        $before = TrainingSession::where('user_id', $this->user->id)->orderBy('id')
            ->get(['id', 'training_plan_id', 'title', 'status'])->toArray();

        $this->fakeGenerator();
        $this->mock(WebPushService::class, fn ($m) => $m->shouldReceive('sendToUser')->andReturnNull());
        // Der Abbruch mitten im Schreiben: nach dem Löschen des alten Plans.
        $this->mock(PlanRevisionRecorder::class, fn ($m) => $m->shouldReceive('record')->andThrow(new \RuntimeException('Datenbank weg')));

        (new RegeneratePlanJob($this->user->id, RegeneratePlanJob::REASON_MANUAL))->handle(
            app(TrainingPlanGenerator::class), app(WebPushService::class), app(PlanContextBuilder::class),
        );

        $this->assertNotNull(TrainingPlan::find($this->plan->id), 'Der alte Plan steht noch');
        $this->assertTrue((bool) $this->plan->refresh()->is_active);
        $this->assertSame(1, TrainingPlan::where('user_id', $this->user->id)->count());
        $this->assertSame(
            $before,
            TrainingSession::where('user_id', $this->user->id)->orderBy('id')
                ->get(['id', 'training_plan_id', 'title', 'status'])->toArray(),
        );
        $this->assertSame($this->plan->id, $done->refresh()->training_plan_id);
    }

    public function test_a_missed_session_survives_the_rebuild_on_the_new_plan(): void
    {
        // „Verpasst“ (04.12.2026): die Jobs bewahrten nur erledigt/ausgelassen.
        // Eine verpasste Einheit hinge sonst am gelöschten alten Plan.
        $this->plan->forceFill(['needs_plan_update' => true])->save();
        $missed = $this->unit(['planned_date' => '2026-12-01', 'status' => 'missed', 'title' => 'Gestern verpasst']);
        $skeleton = app(PlanContextBuilder::class)->build($this->user->fresh(), $this->event)->skeleton;
        foreach ($skeleton['days'] as $date => $day) {
            $this->unit(['planned_date' => $date, 'type' => 'strength', 'title' => 'Alt', 'distance_km' => null]);
        }

        $this->fakeGenerator();
        $this->mock(WebPushService::class, fn ($m) => $m->shouldReceive('sendToUser')->andReturnNull());

        (new RegeneratePlanJob($this->user->id, RegeneratePlanJob::REASON_MANUAL))->handle(
            app(TrainingPlanGenerator::class), app(WebPushService::class), app(PlanContextBuilder::class),
        );

        $active = TrainingPlan::where('user_id', $this->user->id)->where('is_active', true)->firstOrFail();
        $this->assertNotSame($this->plan->id, $active->id, 'es gibt einen neuen Plan');
        $missed = TrainingSession::find($missed->id);
        $this->assertNotNull($missed, 'die verpasste Einheit ist noch da');
        $this->assertSame($active->id, $missed->training_plan_id);
        $this->assertSame('missed', $missed->status);
        $this->assertSame('2026-12-01', $missed->planned_date->toDateString());
    }
}
