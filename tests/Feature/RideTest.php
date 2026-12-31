<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\ActivityStream;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Ride\RideExecution;
use App\Services\Ride\RidePlan;
use App\Services\Ride\RideRecorder;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Zone3 Ride, Paket R1 „Fahren“ (Jan, 23.12.2026): eine Radeinheit aus dem
 * Plan in Zone3 fahren. Hier der Weg auf dem Server: Zeitachse, Annahme der
 * Fahrt, erledigte Einheit, Soll und Ist in Watt.
 */
class RideTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private TrainingPlan $plan;
    private TrainingSession $session;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-23 18:00:00');
        Queue::fake();

        $this->user = User::factory()->onboarded()->create(['ride_enabled' => true]);
        RunnerProfile::create(['user_id' => $this->user->id, 'threshold_speed' => 4.35, 'ftp' => 250]);

        $event = Event::create([
            'user_id' => $this->user->id, 'name' => 'HM', 'event_date' => '2027-04-11',
            'race_distance' => 'half_marathon', 'priority' => 'A',
        ]);
        $this->plan = TrainingPlan::create(['user_id' => $this->user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);

        $this->session = $this->bikeSession();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    /** Einfahren 2 min (Rampe), 2 × (3 min bei 90 % + 1 min locker), Ausfahren 1 min. */
    private function bikeSession(array $overrides = []): TrainingSession
    {
        return TrainingSession::create(array_merge([
            'user_id'          => $this->user->id,
            'training_plan_id' => $this->plan->id,
            'event_id'         => $this->plan->event_id,
            'planned_date'     => '2026-12-23',
            'type'             => 'cross_training',
            'sport_type'       => 'VirtualRide',
            'title'            => 'Sweet Spot 2 × 3',
            'intensity'        => 'hard',
            'duration_min'     => 11,
            'status'           => 'planned',
            'steps'            => [
                ['type' => 'warmup', 'label' => 'Einfahren', 'duration_min' => 2, 'power_low' => 0.5, 'power_high' => 0.7, 'repetitions' => null],
                ['type' => 'work', 'label' => 'Sweet Spot', 'duration_min' => 3, 'power_low' => 0.88, 'power_high' => 0.92, 'repetitions' => 2],
                ['type' => 'rest', 'label' => 'Locker', 'duration_min' => 1, 'power_low' => 0.55, 'power_high' => 0.55, 'repetitions' => 2],
                ['type' => 'cooldown', 'label' => 'Ausfahren', 'duration_min' => 1, 'power_low' => 0.6, 'power_high' => 0.45, 'repetitions' => null],
            ],
        ], $overrides));
    }

    /**
     * Eine Fahrt genau nach Plan: je Sekunde ein Punkt, die Leistung je
     * Abschnitt wie verlangt ($watts überschreibt einzelne Abschnitte).
     *
     * @param  array<int, int>  $watts  Abschnitt → Watt
     * @param  array<int, int>  $cut    Abschnitt → gefahrene Sekunden
     */
    private function ride(array $watts = [], array $cut = []): array
    {
        $samples = [];
        $laps    = [];
        $t       = 0;

        foreach (RidePlan::segments($this->session) as $seg) {
            $seconds = $cut[$seg['i']] ?? $seg['seconds'];
            $power   = $watts[$seg['i']] ?? (int) round(($seg['from'] + $seg['to']) / 2 * 250);
            $from    = $t;

            for ($s = 0; $s < $seconds; $s++, $t++) {
                $samples[] = [$t, $power, 140, 90, 8.5];
            }
            $laps[] = ['i' => $seg['i'], 'from' => $from, 'to' => $t];
        }

        return [
            'started_at' => Carbon::parse('2026-12-23 17:40:00')->getTimestamp(),
            'device'     => 'DIRETO XR 1234',
            'samples'    => $samples,
            'laps'       => $laps,
        ];
    }

    public function test_the_timeline_unfolds_the_steps_and_keeps_ramps(): void
    {
        $segments = RidePlan::segments($this->session);

        $this->assertSame(['warmup', 'work', 'rest', 'work', 'rest', 'cooldown'], array_column($segments, 'kind'));
        $this->assertSame([120, 180, 60, 180, 60, 60], array_column($segments, 'seconds'));

        // Einfahren ist eine Rampe, die Belastung liegt in der Mitte ihres Bereichs.
        $this->assertSame([0.5, 0.7], [$segments[0]['from'], $segments[0]['to']]);
        $this->assertSame([0.9, 0.9], [$segments[1]['from'], $segments[1]['to']]);
        $this->assertSame([0.88, 0.92], [$segments[1]['low'], $segments[1]['high']]);
        // Ausfahren fällt.
        $this->assertSame([0.6, 0.45], [$segments[5]['from'], $segments[5]['to']]);

        $this->assertSame([1, 2], [$segments[1]['block'], $segments[3]['block']]);
        $this->assertSame(2, $segments[1]['blocks']);
    }

    public function test_the_page_needs_the_switch(): void
    {
        $this->actingAs($this->user)->get(route('ride.show', $this->session->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Ride/Show')
                ->where('ftp', 250)
                ->where('refusal', null)
                ->has('segments', 6)
                ->where('session.seconds', 660));

        $this->user->update(['ride_enabled' => false]);

        $this->actingAs($this->user->fresh())->get(route('ride.show', $this->session->id))->assertNotFound();
        $this->actingAs($this->user->fresh())->postJson(route('ride.finish', $this->session->id), $this->ride())->assertNotFound();
    }

    public function test_someone_else_cannot_ride_or_finish_my_session(): void
    {
        $other = User::factory()->onboarded()->create(['ride_enabled' => true]);

        $this->actingAs($other)->get(route('ride.show', $this->session->id))->assertForbidden();
        $this->actingAs($other)->postJson(route('ride.finish', $this->session->id), $this->ride())->assertForbidden();
    }

    public function test_without_ftp_the_page_says_so_and_nothing_is_saved(): void
    {
        $this->user->runnerProfile->update(['ftp' => null]);

        $this->actingAs($this->user->fresh())->get(route('ride.show', $this->session->id))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('ftp', null)->where('refusal', fn ($r) => str_contains((string) $r, 'FTP')));

        $this->actingAs($this->user->fresh())->postJson(route('ride.finish', $this->session->id), $this->ride())->assertStatus(422);
        $this->assertSame(0, Activity::count());
    }

    public function test_a_run_cannot_be_ridden(): void
    {
        $run = TrainingSession::create([
            'user_id' => $this->user->id, 'training_plan_id' => $this->plan->id, 'planned_date' => '2026-12-24',
            'type' => 'easy_run', 'title' => 'Locker', 'intensity' => 'easy', 'status' => 'planned',
            'steps' => [['type' => 'work', 'label' => 'Locker', 'duration_min' => 30, 'pace_target' => '5:30']],
        ]);

        $this->actingAs($this->user)->get(route('ride.show', $run->id))->assertNotFound();
    }

    public function test_a_finished_ride_becomes_an_activity_and_completes_the_session(): void
    {
        $response = $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $this->ride())->assertOk();

        $activity = Activity::sole();

        $this->assertSame(Activity::SOURCE_RIDE, $activity->source);
        $this->assertSame('VirtualRide', $activity->type);
        $this->assertSame('Sweet Spot 2 × 3', $activity->name);
        $this->assertSame('DIRETO XR 1234', $activity->device_name);
        $this->assertSame(660, (int) $activity->moving_time);
        $this->assertEqualsWithDelta(660 * 8.5, $activity->distance, 0.5);
        $this->assertTrue((bool) $activity->device_watts);
        $this->assertNotNull($activity->weighted_average_watts);
        $this->assertEquals(140, $activity->average_heartrate);
        // Berliner Zeit wie jede Aktivität.
        $this->assertSame('2026-12-23 17:40:00', $activity->start_date->format('Y-m-d H:i:s'));

        $this->assertCount(6, $activity->laps);
        $this->assertEquals(225, $activity->laps[1]['average_watts']);
        $this->assertSame(['low' => 220, 'high' => 230, 'target' => 225], array_intersect_key($activity->laps[1]['ride'], array_flip(['low', 'high', 'target'])));

        // Messpunkte mit Watt und Trittfrequenz.
        $stream = ActivityStream::where('activity_id', $activity->id)->sole();
        $this->assertSame(Activity::SOURCE_RIDE, $stream->source);
        $this->assertNotEmpty($stream->data['w']);
        $this->assertNotEmpty($stream->data['cad']);

        // Genau diese Einheit ist erledigt, mit Schnappschuss.
        $session = $this->session->fresh();
        $this->assertSame('completed', $session->status);
        $this->assertSame($activity->id, $session->activity_id);
        $this->assertNotNull($session->planned_snapshot);
        $this->assertSame(1, TrainingSession::where('user_id', $this->user->id)->count());

        $response->assertJsonPath('activity_id', $activity->id)
            ->assertJsonPath('execution.method', 'ride')
            ->assertJsonPath('execution.score', 100)
            ->assertJsonPath('summary.seconds', 660)
            ->assertJsonPath('summary.heartrate', 140);
    }

    public function test_the_same_ride_sent_twice_is_one_activity(): void
    {
        $ride = $this->ride();

        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $ride)->assertOk();
        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $ride)->assertOk();

        $this->assertSame(1, Activity::count());
        $this->assertSame(1, TrainingSession::where('user_id', $this->user->id)->count());
    }

    public function test_it_completes_the_ridden_session_not_another_bike_session_of_the_day(): void
    {
        $earlier = $this->bikeSession(['title' => 'Locker rollen', 'sort_order' => 0]);
        $this->session->update(['sort_order' => 1]);

        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $this->ride())->assertOk();

        $this->assertSame('completed', $this->session->fresh()->status);
        $this->assertSame('planned', $earlier->fresh()->status);
    }

    public function test_a_ride_that_is_too_short_is_refused(): void
    {
        $ride = $this->ride();
        $ride['samples'] = array_slice($ride['samples'], 0, 30);
        $ride['laps']    = [['i' => 0, 'from' => 0, 'to' => 30]];

        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $ride)
            ->assertStatus(422)
            ->assertJsonValidationErrors('samples');

        $this->assertSame(0, Activity::count());
        $this->assertSame('planned', $this->session->fresh()->status);
    }

    public function test_a_pause_is_not_moving_time(): void
    {
        $ride = $this->ride();
        // Nach dem Einfahren zwei Minuten Pause: alle späteren Punkte rücken.
        foreach ($ride['samples'] as &$p) {
            if ($p[0] >= 120) {
                $p[0] += 120;
            }
        }
        unset($p);
        foreach ($ride['laps'] as $k => &$lap) {
            if ($k > 0) {
                $lap['from'] += 120;
                $lap['to']   += 120;
            }
        }
        unset($lap);

        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $ride)
            ->assertOk()->assertJsonPath('execution.score', 100);

        $activity = Activity::sole();
        $this->assertSame(660, (int) $activity->moving_time);
        $this->assertSame(780, (int) $activity->elapsed_time);
    }

    public function test_soll_ist_in_watts(): void
    {
        // Block 1 auf den Punkt, Block 2 mit 205 statt 225 W: der Bereich hat
        // mindestens ±3 % Luft (218 W), 13 W darunter sind 5,8 % vom Ziel, je
        // Prozent 5 Punkte.
        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $this->ride([3 => 205]))->assertOk();

        $result = app(RideExecution::class)->compare(Activity::sole());

        $this->assertCount(2, $result['blocks']);
        $this->assertSame(100, $result['blocks'][0]['score']);
        $this->assertSame('ok', $result['blocks'][0]['status']);
        $this->assertSame(71, $result['blocks'][1]['score']);
        $this->assertSame('slow', $result['blocks'][1]['status']);
        $this->assertSame('220–230 W', $result['blocks'][1]['target']);
        $this->assertSame('205 W', $result['blocks'][1]['actual']);
        $this->assertSame(-20, $result['blocks'][1]['off']);
        $this->assertSame('1 von 2 Blöcken getroffen.', $result['sentence']);
        // 80 % Blöcke (im Mittel 85,6), 20 % lockere Teile (100).
        $this->assertSame(88, $result['score']);
    }

    public function test_a_little_too_hard_costs_nothing_and_much_too_hard_costs_half(): void
    {
        // 240 W: 8 W über 232 sind 3,6 % → frei. 260 W: 12,4 % → (12,4 − 5) × 2,5 = 19 Punkte.
        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $this->ride([1 => 240, 3 => 260]))->assertOk();

        $blocks = app(RideExecution::class)->compare(Activity::sole())['blocks'];

        $this->assertSame([100, 'quick'], [$blocks[0]['score'], $blocks[0]['status']]);
        $this->assertSame([81, 'fast'], [$blocks[1]['score'], $blocks[1]['status']]);
    }

    public function test_a_block_cut_short_counts_by_its_share(): void
    {
        // Block 2 nach der Hälfte beendet, danach nichts mehr gefahren.
        $ride = $this->ride([], [3 => 90, 4 => 0, 5 => 0]);
        $ride['laps'] = array_values(array_filter($ride['laps'], fn ($l) => $l['to'] > $l['from']));

        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $ride)->assertOk();

        $blocks = app(RideExecution::class)->compare(Activity::sole())['blocks'];

        $this->assertSame([50, 'short'], [$blocks[1]['score'], $blocks[1]['status']]);
    }

    public function test_the_target_stays_with_the_ride_when_the_ftp_changes_later(): void
    {
        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $this->ride())->assertOk();

        $this->user->runnerProfile->update(['ftp' => 300]);

        $this->assertSame(100, app(RideExecution::class)->compare(Activity::sole()->fresh())['score']);
    }

    public function test_the_activity_page_shows_soll_ist_for_a_ride(): void
    {
        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $this->ride())->assertOk();

        $this->actingAs($this->user)->get(route('activities.show', Activity::sole()->id))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('execution.method', 'ride')
                ->where('execution.score', 100)
                ->has('execution.blocks', 2));
    }

    public function test_a_finished_session_opens_its_activity(): void
    {
        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $this->ride())->assertOk();

        $this->actingAs($this->user)->get(route('ride.show', $this->session->id))
            ->assertRedirect(route('activities.show', Activity::sole()->id));
    }

    public function test_a_ride_can_be_loaded_as_a_fit_file(): void
    {
        $response = $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $this->ride())->assertOk();
        $activity = Activity::findOrFail($response->json('activity_id'));

        $this->assertSame(route('activities.ride-fit', $activity->id), $response->json('fit_url'));

        $file = $this->actingAs($this->user)->get(route('activities.ride-fit', $activity->id))->assertOk();
        $this->assertStringContainsString('.fit', $file->headers->get('Content-Disposition'));

        $bytes = $file->getContent();
        $this->assertSame(\App\Services\Fit\FitWriter::crc(substr($bytes, 0, -2)), unpack('v', substr($bytes, -2))[1]);

        $fit     = app(\App\Services\Fit\FitDecoder::class)->decode($bytes);
        $stream  = $activity->stream->data;
        $session = $fit['session'];

        // Jede Sekunde ein Punkt: Garmin Connect rechnet jeden Punkt als eine
        // Sekunde, mit einem Punkt alle zwei war die Arbeit halbiert.
        $this->assertCount(count($stream['t']) * 2 - 1, $fit['records']);
        $this->assertSame(1, (int) ($fit['records'][1]['timestamp'] - $fit['records'][0]['timestamp']));
        $this->assertSame((int) $activity->ride_start, (int) $fit['records'][0]['timestamp']);
        $this->assertSame((int) $stream['w'][0], (int) $fit['records'][0]['power']);
        $this->assertSame(140, (int) $fit['records'][0]['heart_rate']);
        $this->assertSame(90, (int) $fit['records'][0]['cadence']);

        $this->assertCount(count($activity->laps), $fit['laps']);
        $this->assertEqualsWithDelta($activity->laps[0]['elapsed_time'], $fit['laps'][0]['total_elapsed_time'], 0.01);

        $this->assertSame(2, (int) $session['sport']);
        $this->assertSame((int) $activity->ride_start, (int) $session['start_time']);
        $this->assertEqualsWithDelta($activity->moving_time, $session['total_timer_time'], 0.01);
        $this->assertSame((int) $activity->average_watts, (int) $session['avg_power']);
        $this->assertSame((int) $activity->weighted_average_watts, (int) $session['normalized_power']);
    }

    public function test_a_ride_coming_back_from_garmin_twice_stays_one_activity(): void
    {
        $response = $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $this->ride())->assertOk();
        $ride     = Activity::findOrFail($response->json('activity_id'));

        $back = fn () => [
            'name'        => 'Virtuelles Radfahren',
            'type'        => 'VirtualRide',
            'start_date'  => \Carbon\Carbon::createFromTimestampUTC((int) $ride->ride_start),
            'distance'    => $ride->distance,
            'moving_time' => $ride->moving_time - 12, // Garmin zählt die Bewegung selbst
            'elapsed_time' => $ride->elapsed_time,
        ];
        $import = app(\App\Services\ActivityImportService::class);

        // Erster Import der FIT-Datei in Garmin Connect.
        $first = $import->store($this->user->id, Activity::SOURCE_GARMIN, 9001, $back());
        $this->assertSame($ride->id, $first->id);

        // In Garmin gelöscht und neu importiert: neue Garmin-ID, dieselbe Fahrt.
        $second = $import->store($this->user->id, Activity::SOURCE_GARMIN, 9002, $back());
        $this->assertSame($ride->id, $second->id);
        $this->assertFalse($second->wasRecentlyCreated);

        $this->assertSame(1, Activity::count());
        $this->assertSame(9002, (int) $ride->fresh()->garmin_activity_id);
        // Name und Zahlen der Fahrt bleiben.
        $this->assertSame($ride->name, $ride->fresh()->name);
        $this->assertSame(Activity::SOURCE_RIDE, $ride->fresh()->source);
    }

    /** Was der Edge am Lenker von derselben Fahrt schickt: andere Startzeit, andere Strecke. */
    private function edge(array $overrides = []): array
    {
        return array_merge([
            'name'          => 'Indoor-Radfahren',
            'type'          => 'Ride',
            'start_date'    => Carbon::parse('2026-12-23 17:36:30')->utc(),
            'distance'      => 3100.0,
            'moving_time'   => 930,
            'elapsed_time'  => 930,
            'average_speed' => 3.3,
            'device_name'   => 'Edge 540',
            'laps'          => [['index' => 1, 'elapsed_time' => 930, 'moving_time' => 930, 'distance' => 3100]],
            \App\Services\Run\ActivityStreamStore::KEY => ['t' => [0, 2, 4], 'd' => [0, 6, 12], 'v' => [3, 3, 3], 'hr' => [100, 101, 102]],
        ], $overrides);
    }

    private function fromGarmin(int $id, array $attributes): Activity
    {
        $import   = app(\App\Services\ActivityImportService::class);
        $activity = $import->store($this->user->id, Activity::SOURCE_GARMIN, $id, $attributes);
        if ($activity->wasRecentlyCreated) {
            $import->processNew($activity, null, notify: false);
        }

        return $activity;
    }

    public function test_a_recording_from_the_edge_joins_the_ride(): void
    {
        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $this->ride())->assertOk();
        $ride = Activity::sole();

        // 3,5 min früher gestartet und nur halb so weit: trotzdem dieselbe Fahrt.
        $this->assertSame($ride->id, $this->fromGarmin(9101, $this->edge())->id);

        $fresh = Activity::sole();
        $this->assertSame(9101, (int) $fresh->garmin_activity_id);
        $this->assertSame(Activity::SOURCE_RIDE, $fresh->source);
        $this->assertEquals($ride->distance, $fresh->distance);
        $this->assertSame(Activity::SOURCE_RIDE, ActivityStream::sole()->source);
        $this->assertSame(1, TrainingSession::where('user_id', $this->user->id)->count());
    }

    public function test_an_edge_that_was_faster_than_the_laptop_becomes_the_ride(): void
    {
        $edge = $this->fromGarmin(9102, $this->edge());
        $this->assertSame('completed', $this->session->fresh()->status);

        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $this->ride())->assertOk()
            ->assertJsonPath('activity_id', $edge->id)
            ->assertJsonPath('execution.method', 'ride')
            ->assertJsonPath('execution.score', 100);

        $activity = Activity::sole();
        $this->assertSame(Activity::SOURCE_RIDE, $activity->source);
        $this->assertSame(9102, (int) $activity->garmin_activity_id);
        $this->assertSame('VirtualRide', $activity->type);
        $this->assertSame(660, (int) $activity->moving_time);
        $this->assertNotEmpty(ActivityStream::sole()->data['w']);

        $session = TrainingSession::where('user_id', $this->user->id)->sole();
        $this->assertSame($activity->id, $session->activity_id);
        $this->assertSame('VirtualRide', $session->sport_type);
        $this->assertSame(11, (int) $session->duration_min);

        // Garmin schickt die Details nach: es bleibt die Fahrt aus Zone3.
        $this->fromGarmin(9102, $this->edge());
        $this->assertSame(1, Activity::count());
        $this->assertSame(660, (int) $activity->fresh()->moving_time);
        $this->assertSame(Activity::SOURCE_RIDE, ActivityStream::sole()->source);
    }

    public function test_an_edge_that_completed_another_session_gives_it_back(): void
    {
        $other = $this->bikeSession(['title' => 'Locker rollen', 'sort_order' => 0]);
        $this->session->update(['sort_order' => 1]);

        $this->fromGarmin(9103, $this->edge());
        $this->assertSame('completed', $other->fresh()->status);

        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $this->ride())->assertOk();

        $this->assertSame(1, Activity::count());
        $this->assertSame('completed', $this->session->fresh()->status);
        $this->assertSame('planned', $other->fresh()->status);
        // Bleibt eine Einheit für Zwift und ROUVY.
        $this->assertSame('VirtualRide', $other->fresh()->sport_type);
    }

    public function test_two_recordings_of_one_ride_become_one_activity(): void
    {
        // Am Edge nach 5 min gestoppt, gespeichert, neu gestartet.
        $first  = $this->edge(['start_date' => Carbon::parse('2026-12-23 17:39:00')->utc(), 'moving_time' => 300, 'elapsed_time' => 300]);
        $second = $this->edge(['start_date' => Carbon::parse('2026-12-23 17:44:30')->utc(), 'moving_time' => 390, 'elapsed_time' => 390]);
        $this->fromGarmin(9110, $first);
        $this->fromGarmin(9111, $second);
        $this->assertSame(2, Activity::count());

        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $this->ride())->assertOk();

        $check = function () {
            $ride    = Activity::sole();
            $session = TrainingSession::where('user_id', $this->user->id)->sole();
            $this->assertSame(660, (int) $ride->moving_time);
            $this->assertSame($this->session->id, $session->id);
            $this->assertSame($ride->id, $session->activity_id);
            $this->assertSame('completed', $session->status);
            $this->assertSame(11, (int) $session->duration_min);
            $this->assertSame(1, ActivityStream::count());
        };
        $check();

        // Garmin schickt beide noch einmal, in beliebiger Reihenfolge.
        foreach ([[9110, $first], [9111, $second], [9110, $first]] as [$id, $attributes]) {
            $this->fromGarmin($id, $attributes);
        }
        $check();
    }

    /** Am Laptop riss die Verbindung ab, am Edge ging es weiter: 45 min statt 11. */
    private function longEdge(): array
    {
        return $this->edge(['moving_time' => 2700, 'elapsed_time' => 2700, 'distance' => 21000.0]);
    }

    public function test_a_much_longer_recording_keeps_its_numbers_when_it_came_first(): void
    {
        $edge = $this->fromGarmin(9120, $this->longEdge());
        $ride = $this->ride();

        foreach ([1, 2] as $attempt) {
            $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $ride)->assertOk()
                ->assertJsonPath('activity_id', $edge->id);
        }

        $this->assertLongEdge(9120);
    }

    public function test_a_much_longer_recording_gives_a_short_ride_its_totals(): void
    {
        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $this->ride())->assertOk();
        $this->fromGarmin(9121, $this->longEdge());
        $this->fromGarmin(9121, $this->longEdge());

        $this->assertLongEdge(9121);
        $this->actingAs($this->user)->get(route('activities.show', Activity::sole()->id))->assertOk();
    }

    /** Dauer und Strecke vom Edge, alles andere bleibt die Fahrt. */
    private function assertLongEdge(int $id): void
    {
        $activity = Activity::sole();
        $this->assertSame(Activity::SOURCE_RIDE, $activity->source);
        $this->assertSame($id, (int) $activity->garmin_activity_id);
        $this->assertSame(2700, (int) $activity->moving_time);
        $this->assertEquals(21000, $activity->distance);
        $this->assertNotNull($activity->ride_start);
        $this->assertCount(6, $activity->laps);
        $this->assertSame(Activity::SOURCE_RIDE, ActivityStream::sole()->source);
        $this->assertSame(100, app(\App\Services\Ride\RideExecution::class)->compare($activity)['score']);

        $session = TrainingSession::where('user_id', $this->user->id)->sole();
        $this->assertSame($this->session->id, $session->id);
        $this->assertSame('completed', $session->status);
        $this->assertSame(45, (int) $session->duration_min);
    }

    public function test_a_forgotten_edge_gives_the_time_back_with_the_details(): void
    {
        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $this->ride())->assertOk();
        $own = Activity::sole();

        // Die Zusammenfassung kennt nur die Gesamtdauer, die Details die gefahrene.
        $this->fromGarmin(9140, $this->longEdge());
        $this->assertSame(2700, (int) $own->fresh()->moving_time);
        $this->fromGarmin(9140, array_merge($this->longEdge(), ['moving_time' => 700]));

        $fresh = Activity::sole();
        $this->assertSame(660, (int) $fresh->moving_time);
        $this->assertEqualsWithDelta($own->distance, $fresh->distance, 1);
        $this->assertSame(11, (int) $this->session->fresh()->duration_min);
    }

    public function test_two_rides_under_one_running_edge_never_count_twice(): void
    {
        $second = $this->bikeSession(['title' => 'Gleich noch eine', 'sort_order' => 5]);
        $first  = $this->ride();
        $later  = ['started_at' => $first['started_at'] + 1500] + $first; // 25 min später, dieselbe Länge
        $edge   = $this->edge(['moving_time' => 2700, 'elapsed_time' => 2700, 'distance' => 21000.0]);
        Carbon::setTestNow('2026-12-23 18:30:00');

        $totals = fn () => Activity::orderBy('start_date')->pluck('moving_time')->map(fn ($t) => (int) $t)->all();

        // Der Edge kommt zwischen den beiden an.
        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $first)->assertOk();
        $this->fromGarmin(9150, $edge);
        $this->assertSame([2700], $totals());
        $this->actingAs($this->user)->postJson(route('ride.finish', $second->id), $later)->assertOk();
        $this->assertSame([660, 660], $totals());
        $this->assertSame(2, ActivityStream::where('source', Activity::SOURCE_RIDE)->count());
        $this->assertSame('completed', $second->fresh()->status);

        // Garmin schickt dieselbe Aktivität noch einmal: jede behält ihre Zeit.
        $this->fromGarmin(9150, $edge);
        $this->assertSame([660, 660], $totals());
    }

    public function test_an_edge_after_two_back_to_back_rides_changes_neither(): void
    {
        $second = $this->bikeSession(['title' => 'Gleich noch eine', 'sort_order' => 5]);
        $first  = $this->ride();
        Carbon::setTestNow('2026-12-23 18:30:00');
        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $first)->assertOk();
        $this->actingAs($this->user)->postJson(route('ride.finish', $second->id), ['started_at' => $first['started_at'] + 780] + $first)->assertOk();

        $this->fromGarmin(9151, $this->edge(['moving_time' => 4200, 'elapsed_time' => 4200]));
        $this->fromGarmin(9151, $this->edge(['moving_time' => 1400, 'elapsed_time' => 4200]));

        $this->assertSame([660, 660], Activity::pluck('moving_time')->map(fn ($t) => (int) $t)->all());
    }

    public function test_an_edge_started_early_and_forgotten_is_still_the_same_ride(): void
    {
        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $this->ride())->assertOk();
        $this->fromGarmin(9160, $this->edge([
            'start_date' => Carbon::parse('2026-12-23 17:32:00')->utc(), 'moving_time' => 680, 'elapsed_time' => 4000,
        ]));

        $this->assertSame(660, (int) Activity::sole()->moving_time);
    }

    public function test_the_ftp_hint_never_uses_the_time_of_the_edge(): void
    {
        $this->fromGarmin(9161, $this->longEdge());
        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $this->ride(array_fill(0, 6, 300)))->assertOk();

        $this->assertSame(2700, (int) Activity::sole()->moving_time);
        $check = app(\App\Services\Bike\FtpCheck::class);
        $this->assertNull($check->forActivity(Activity::sole(), 250));
        $this->assertNull($check->suggestionFor($this->user->fresh()));
    }

    /** Der echte Weg: Garmins Zusammenfassung, dann die Details, dann beides noch einmal. */
    public function test_summary_and_details_from_garmin_keep_one_ride(): void
    {
        \App\Models\GarminConnection::create([
            'user_id' => $this->user->id, 'garmin_user_id' => 'g-edge', 'access_token' => 'a', 'refresh_token' => 'r',
            'access_token_expires_at' => now()->addHours(20), 'permissions' => [\App\Models\GarminConnection::ACTIVITY], 'ai_consent_at' => now(),
        ]);
        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $this->ride())->assertOk();

        $start   = Carbon::parse('2026-12-23 17:38:00')->getTimestamp();
        $summary = [
            'userId' => 'g-edge', 'activityId' => 9170, 'summaryId' => '9170', 'activityType' => 'INDOOR_CYCLING', 'activityName' => 'Indoor',
            'startTimeInSeconds' => $start, 'durationInSeconds' => 3000, 'distanceInMeters' => 9000, 'deviceName' => 'Edge 540',
        ];
        $details = ['userId' => 'g-edge', 'activityId' => 9170, 'summaryId' => '9170-detail', 'summary' => $summary, 'samples' => array_map(
            fn ($i) => ['startTimeInSeconds' => $start + $i * 10, 'movingDurationInSeconds' => min(700, $i * 10), 'timerDurationInSeconds' => $i * 10,
                'totalDistanceInMeters' => min(700, $i * 10) * 8, 'speedMetersPerSecond' => 8, 'heartRate' => 140], range(0, 300))];

        $importer = app(\App\Services\Garmin\GarminActivityImporter::class);
        foreach ([['activities' => [$summary]], ['activityDetails' => [$details]], ['activities' => [$summary]]] as $push) {
            $importer->import($push);
        }

        $ride = Activity::sole();
        $this->assertSame(Activity::SOURCE_RIDE, $ride->source);
        $this->assertSame(9170, (int) $ride->garmin_activity_id);
        $this->assertSame(660, (int) $ride->moving_time);
        $this->assertSame(1, TrainingSession::where('user_id', $this->user->id)->count());
    }

    public function test_a_watch_left_running_since_the_morning_is_another_training(): void
    {
        // 90 min draußen gefahren, die Uhr lief bis zum Abend weiter.
        $this->fromGarmin(9122, $this->edge([
            'start_date' => Carbon::parse('2026-12-23 08:00:00')->utc(), 'distance' => 40000.0,
            'moving_time' => 5400, 'elapsed_time' => 36900,
        ]));
        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $this->ride())->assertOk();

        $this->assertSame(2, Activity::count());
        $this->assertEquals(40000, Activity::where('source', Activity::SOURCE_GARMIN)->sole()->distance);
    }

    public function test_no_part_of_a_deleted_ride_comes_back(): void
    {
        $this->fromGarmin(9130, $this->edge(['moving_time' => 440, 'elapsed_time' => 440]));
        $this->fromGarmin(9131, $this->edge(['start_date' => Carbon::parse('2026-12-23 17:44:00')->utc(), 'moving_time' => 420, 'elapsed_time' => 420]));
        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $this->ride())->assertOk();
        $this->fromGarmin(9132, $this->edge(['start_date' => Carbon::parse('2026-12-23 17:50:00')->utc(), 'moving_time' => 70, 'elapsed_time' => 70]));

        app(\App\Services\ActivityDeletionService::class)->delete(Activity::sole());

        foreach ([9130, 9131, 9132] as $id) {
            $this->assertTrue(\App\Models\IgnoredActivity::blocks($this->user->id, Activity::SOURCE_GARMIN, $id), (string) $id);
        }
    }

    public function test_the_coach_message_about_the_edge_recording_is_written_again(): void
    {
        $this->fromGarmin(9112, $this->edge());
        $this->session->fresh()->update(['coach_review' => 'Zur Aufzeichnung.', 'reviewed_at' => now()]);
        Queue::fake();

        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $this->ride())->assertOk();

        $this->assertNull($this->session->fresh()->reviewed_at);
        Queue::assertPushed(\App\Jobs\GenerateSessionReviewJob::class, 1);

        // Dieselbe Fahrt noch einmal geschickt: keine zweite Nachricht.
        $this->session->fresh()->update(['coach_review' => 'Zur Fahrt.', 'reviewed_at' => now()]);
        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $this->ride())->assertOk();
        $this->assertSame('Zur Fahrt.', $this->session->fresh()->coach_review);
    }

    public function test_an_unsaved_ride_stays_reachable_when_the_edge_was_faster(): void
    {
        $edge = $this->fromGarmin(9113, $this->edge());

        $this->actingAs($this->user)->get(route('ride.show', $this->session->id))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('recorded', route('activities.show', $edge->id)));
    }

    public function test_what_did_not_run_at_the_same_time_stays_its_own_activity(): void
    {
        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $this->ride())->assertOk();

        // Vormittags draußen gefahren, direkt danach noch eine Runde, und ein Lauf zur selben Zeit.
        $this->fromGarmin(9104, $this->edge(['start_date' => Carbon::parse('2026-12-23 09:00:00')->utc()]));
        $this->fromGarmin(9105, $this->edge(['start_date' => Carbon::parse('2026-12-23 17:50:30')->utc()]));
        $this->fromGarmin(9106, $this->edge(['type' => 'Run']));

        $this->assertSame(4, Activity::count());
        $this->assertNull(Activity::where('source', Activity::SOURCE_RIDE)->sole()->garmin_activity_id);
    }

    public function test_someone_elses_recording_is_never_touched(): void
    {
        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $this->ride())->assertOk();

        app(\App\Services\ActivityImportService::class)
            ->store(User::factory()->onboarded()->create()->id, Activity::SOURCE_GARMIN, 9107, $this->edge());

        $this->assertSame(2, Activity::count());
    }

    public function test_the_fit_file_belongs_to_the_rider_and_only_to_rides(): void
    {
        $response = $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), $this->ride())->assertOk();
        $id       = $response->json('activity_id');

        $this->actingAs(User::factory()->onboarded()->create())->get(route('activities.ride-fit', $id))->assertForbidden();

        $run = Activity::create([
            'user_id' => $this->user->id, 'source' => 'garmin', 'garmin_activity_id' => 4711, 'name' => 'Lauf',
            'type' => 'Run', 'distance' => 5000, 'moving_time' => 1500, 'elapsed_time' => 1500,
            'start_date' => Carbon::parse('2026-12-22 08:00:00'),
        ]);
        $this->actingAs($this->user)->get(route('activities.ride-fit', $run->id))->assertNotFound();
    }

    public function test_normalized_power(): void
    {
        $this->assertNull(RideRecorder::normalizedPower(array_fill(0, 20, 200)));
        $this->assertSame(200, RideRecorder::normalizedPower(array_fill(0, 600, 200)));
        // Wechsel 300/100 je Minute: im Mittel 200, gewichtet deutlich mehr.
        $watts = [];
        for ($i = 0; $i < 600; $i++) {
            $watts[] = intdiv($i, 60) % 2 === 0 ? 300 : 100;
        }
        $this->assertGreaterThan(225, RideRecorder::normalizedPower($watts));
    }

    public function test_an_admin_switches_ride_on_and_the_page_knows(): void
    {
        $admin  = User::factory()->onboarded()->create(['is_admin' => true]);
        $target = User::factory()->onboarded()->create();

        $this->assertFalse($target->hasRide());

        $this->actingAs($admin)->patch(route('admin.users.toggle-ride', $target->id))->assertRedirect();

        $this->assertTrue($target->fresh()->hasRide());

        $this->actingAs($target->fresh())->get(route('dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('auth.ride', true));
    }
}
