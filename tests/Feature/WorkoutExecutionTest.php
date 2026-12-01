<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\ActivityStream;
use App\Models\Event;
use App\Models\SessionRecommendation;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\ActivityImportService;
use App\Services\Garmin\GarminActivityImporter;
use App\Services\Run\ActivityStreamStore;
use App\Services\Run\StreamSampler;
use App\Services\Run\WorkoutExecution;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Soll und Ist je Block mit Umsetzungswert und das Höhenprofil im
 * Coach-Vorschlag (Mockup „Zone3 Einheiten mit Profil und Soll/Ist“,
 * Jan 25.11.2026). Feste Regeln, kein Modellaufruf.
 */
class WorkoutExecutionTest extends TestCase
{
    use RefreshDatabase;

    /** 15 min ein, 3 × 1000 m in 4:00–4:10 mit 2 min Trab, 10 min aus. */
    private function steps(): array
    {
        return [
            ['type' => 'warmup', 'label' => 'Einlaufen', 'duration_min' => 15, 'pace_target' => '5:20–5:50', 'zone' => 2],
            ['type' => 'work', 'label' => '1000 m', 'duration_min' => 4.1, 'distance_m' => 1000, 'pace_target' => '4:00–4:10', 'zone' => 5, 'repetitions' => 3],
            ['type' => 'rest', 'label' => 'Trab', 'duration_min' => 2, 'pace_target' => null, 'zone' => 1, 'repetitions' => 2],
            ['type' => 'cooldown', 'label' => 'Auslaufen', 'duration_min' => 10, 'pace_target' => '5:20–5:50', 'zone' => 2],
        ];
    }

    private function lap(float $meters, float $seconds, int $hr = 150): array
    {
        return ['distance' => $meters, 'moving_time' => $seconds, 'elapsed_time' => $seconds, 'average_speed' => $meters / $seconds, 'average_heartrate' => $hr];
    }

    private function activity(User $user, array $laps): Activity
    {
        return Activity::create([
            'user_id' => $user->id, 'source' => Activity::SOURCE_GARMIN, 'name' => 'Intervalle', 'type' => 'Run',
            'distance' => 9000, 'moving_time' => 2700, 'elapsed_time' => 2700, 'average_speed' => 3.3,
            'start_date' => now()->subHour(), 'laps' => $laps,
        ]);
    }

    private function intervalLaps(float $third = 245): array
    {
        return [
            $this->lap(2800, 900, 135),   // Einlaufen 5:21
            $this->lap(1000, 245, 172),   // 4:05
            $this->lap(350, 120, 150),
            $this->lap(1000, 248, 175),   // 4:08
            $this->lap(350, 120, 152),
            $this->lap(1000, $third, 178),
            $this->lap(1850, 600, 140),   // Auslaufen 5:24
            $this->lap(40, 12, 130),      // Stopp-Taste nach ein paar Schritten
        ];
    }

    public function test_blocks_in_range_score_full_marks(): void
    {
        $user = User::factory()->onboarded()->create();
        $out  = app(WorkoutExecution::class)->compare($this->steps(), $this->activity($user, $this->intervalLaps()));

        $this->assertNotNull($out);
        $this->assertSame(100, $out['score']);
        $this->assertCount(3, $out['blocks']);
        $this->assertSame('Alle drei Blöcke geschafft.', $out['sentence']);
        $this->assertSame('Ein- und Auslaufen locker genug.', $out['easy']);
        // Profile: sieben Abschnitte geplant und gelaufen, die Schlussrunde fällt weg.
        $this->assertCount(7, $out['planned']);
        $this->assertCount(7, $out['actual']);
        $this->assertSame('4:05', $out['blocks'][0]['actual']);
        $this->assertSame(172, $out['blocks'][0]['hr']);
    }

    public function test_a_block_a_little_too_fast_costs_nothing(): void
    {
        $user = User::factory()->onboarded()->create();
        // Block 3 in 3:53 — 7 s schneller als der Bereich, innerhalb der 10 s.
        $out = app(WorkoutExecution::class)->compare($this->steps(), $this->activity($user, $this->intervalLaps(233)));

        $this->assertSame(100, $out['blocks'][2]['score']);
        $this->assertSame('quick', $out['blocks'][2]['status']);
        $this->assertSame('Alle drei Blöcke geschafft.', $out['sentence']);
    }

    public function test_a_block_much_too_fast_costs_half_and_is_named(): void
    {
        $user = User::factory()->onboarded()->create();
        // Block 3 in 3:36 — 24 s schneller: 14 s über der Toleranz, halb gezählt = 7 s × 8.
        $out = app(WorkoutExecution::class)->compare($this->steps(), $this->activity($user, $this->intervalLaps(216)));

        $this->assertSame(44, $out['blocks'][2]['score']);
        $this->assertSame('fast', $out['blocks'][2]['status']);
        $this->assertSame('Zwei von drei Blöcken geschafft. Block 3 war im Schnitt 24 s zu schnell.', $out['sentence']);
    }

    public function test_too_slow_still_costs_full(): void
    {
        $user = User::factory()->onboarded()->create();
        // Block 3 in 4:17 — 7 s langsamer: 100 − 56.
        $out = app(WorkoutExecution::class)->compare($this->steps(), $this->activity($user, $this->intervalLaps(257)));

        $this->assertSame(44, $out['blocks'][2]['score']);
        $this->assertSame('slow', $out['blocks'][2]['status']);
    }

    public function test_laps_that_do_not_match_the_plan_give_no_comparison(): void
    {
        $user = User::factory()->onboarded()->create();
        // Autolap je Kilometer statt Runden je Abschnitt.
        $laps = array_fill(0, 9, $this->lap(1000, 300));

        $this->assertNull(app(WorkoutExecution::class)->compare($this->steps(), $this->activity($user, $laps)));
    }

    public function test_a_single_step_session_is_compared_with_the_whole_run(): void
    {
        $user = User::factory()->onboarded()->create();
        $steps = [['type' => 'work', 'label' => 'Locker', 'duration_min' => 45, 'pace_target' => '5:20–5:50', 'zone' => 2]];
        $run = Activity::create([
            'user_id' => $user->id, 'source' => Activity::SOURCE_GARMIN, 'name' => 'Locker', 'type' => 'Run',
            'distance' => 8000, 'moving_time' => 2700, 'elapsed_time' => 2760, 'average_speed' => 8000 / 2700,
            'start_date' => now()->subHour(),
        ]);

        $out = app(WorkoutExecution::class)->compare($steps, $run);

        $this->assertSame(100, $out['score']);
        $this->assertSame('Genau wie geplant gelaufen.', $out['sentence']);
    }

    public function test_a_ride_gets_no_comparison(): void
    {
        $user = User::factory()->onboarded()->create();
        $ride = $this->activity($user, $this->intervalLaps());
        $ride->update(['type' => 'VirtualRide']);

        $this->assertNull(app(WorkoutExecution::class)->compare($this->steps(), $ride));
    }

    public function test_the_activity_page_shows_the_comparison_for_a_planned_session(): void
    {
        $user = User::factory()->onboarded()->create();
        $run  = $this->activity($user, $this->intervalLaps());
        TrainingSession::create([
            'user_id' => $user->id, 'planned_date' => now()->toDateString(), 'type' => 'interval',
            'title' => '3 × 1000 m', 'intensity' => 'high', 'status' => 'completed', 'activity_id' => $run->id, 'steps' => $this->steps(),
        ]);

        $this->actingAs($user)->get(route('activities.show', $run))
            ->assertInertia(fn ($page) => $page->where('execution.score', 100)->where('execution.blocks.0.n', 1));
    }

    // ── Coach-Vorschlag: vorher/neu ─────────────────────────────────────

    public function test_the_preview_shows_the_steps_accepting_writes_without_saving(): void
    {
        $user  = User::factory()->onboarded()->create();
        $event = Event::create([
            'user_id' => $user->id, 'name' => 'Zielrennen', 'event_date' => now()->addDays(40),
            'race_distance' => 'half_marathon', 'priority' => 'A',
        ]);
        $plan = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => []]);
        $plan->forceFill(['is_active' => true])->save();
        $session = TrainingSession::create([
            'user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $event->id,
            'planned_date' => now()->toDateString(), 'type' => 'interval', 'title' => 'Intervalle',
            'distance_km' => 10, 'duration_min' => 60, 'zone' => 5, 'intensity' => 'high',
            'status' => 'planned', 'steps' => $this->steps(),
        ]);
        $rec = SessionRecommendation::create([
            'user_id' => $user->id, 'training_session_id' => $session->id,
            'source' => SessionRecommendation::SOURCE_WELLBEING, 'reason' => 'HRV niedrig.',
            'before' => ['type' => 'interval', 'title' => 'Intervalle'],
            'after'  => ['type' => 'easy_run', 'title' => 'Locker', 'duration_min' => 40, 'distance_km' => 7, 'zone' => 2, 'intensity' => 'low'],
        ]);

        $preview = $rec->previewSteps();

        $this->assertNotEmpty($preview);
        $this->assertSame('interval', $session->fresh()->type, 'Die Vorschau speichert nichts.');
        $this->assertEquals($this->steps(), $session->fresh()->steps);

        $this->actingAs($user)->get('/dashboard')
            ->assertInertia(fn ($page) => $page
                ->where('coachRecommendation.before_steps', $this->steps())
                ->where('coachRecommendation.after_steps', $preview));

        $rec->accept();
        $this->assertEquals($preview, $session->fresh()->steps, 'Angenommen gilt genau der gezeigte Ablauf.');
    }

    // ── Etappe 4: Messpunkte, Autolap, Verlauf, Vergleich ────────────

    /**
     * Punkte jede Sekunde für den Intervall-Ablauf: Einlaufen 5:20, Blöcke
     * mit $blockPace s/km, Trab 6:00, Auslaufen 5:30.
     */
    private function rawPoints(int $blockPace = 245): array
    {
        $plan = [[900, 320], [$blockPace * 1, $blockPace], [120, 360], [$blockPace, $blockPace], [120, 360], [$blockPace, $blockPace], [600, 330]];
        $points = [];
        $t = 1_700_000_000;
        $d = 0.0;
        foreach ($plan as [$seconds, $pace]) {
            // Strecken-Blöcke: 1000 m in $pace Sekunden.
            for ($i = 0; $i < $seconds; $i++) {
                $v = 1000 / $pace;
                $d += $v;
                $points[] = ['t' => $t++, 'd' => $d, 'v' => $v, 'hr' => 150, 'alt' => 60];
            }
        }

        return $points;
    }

    public function test_the_sampler_keeps_one_point_every_two_seconds(): void
    {
        $out = StreamSampler::sample($this->rawPoints());

        $this->assertSame(0, $out['t'][0]);
        $this->assertSame(2, $out['t'][1]);
        $this->assertEqualsWithDelta(count($this->rawPoints()) / 2, count($out['t']), 1);
        $this->assertSame(150, $out['hr'][10]);
        $this->assertEqualsWithDelta(1000 / 320, $out['v'][5], 0.01);
    }

    public function test_garmin_samples_bring_a_stream_and_strava_never_stores_one(): void
    {
        $user    = User::factory()->onboarded()->create();
        $samples = array_map(fn ($p) => [
            'startTimeInSeconds' => $p['t'], 'totalDistanceInMeters' => $p['d'],
            'speedMetersPerSecond' => $p['v'], 'heartRate' => $p['hr'], 'elevationInMeters' => $p['alt'],
        ], $this->rawPoints());

        $attributes = app(GarminActivityImporter::class)->fromSamples($samples, []);
        $this->assertArrayHasKey(ActivityStreamStore::KEY, $attributes);

        $run = app(ActivityImportService::class)->store($user->id, Activity::SOURCE_GARMIN, 42, [
            'name' => 'Lauf', 'type' => 'Run', 'distance' => 9000, 'moving_time' => 2700, 'elapsed_time' => 2700,
            'average_speed' => 3.3, 'start_date' => now()->subHour(),
        ] + $attributes);

        $this->assertSame(Activity::SOURCE_GARMIN, $run->stream->source);
        $this->assertGreaterThan(1000, $run->stream->points);

        ActivityStreamStore::keep($run, Activity::SOURCE_STRAVA, ['t' => [0, 2]]);
        ActivityStreamStore::keep($run, Activity::SOURCE_COROS, ['t' => [0, 2]]);
        $this->assertSame(Activity::SOURCE_GARMIN, $run->fresh()->stream->source, 'Die erste Uhr-Quelle bleibt, Strava nie.');
    }

    public function test_autolap_runs_get_a_comparison_from_the_stream(): void
    {
        $user   = User::factory()->onboarded()->create();
        $stream = StreamSampler::sample($this->rawPoints(233));
        $laps   = array_fill(0, 9, $this->lap(1000, 300));

        $out = app(WorkoutExecution::class)->compare($this->steps(), $this->activity($user, $laps), null, $stream);

        $this->assertNotNull($out);
        $this->assertSame('stream', $out['method']);
        $this->assertCount(3, $out['blocks']);
        $this->assertSame('quick', $out['blocks'][0]['status']);
        $this->assertEqualsWithDelta(233, $this->secs($out['blocks'][0]['actual']), 2);
        $this->assertCount(7, $out['windows']);
        $this->assertSame(0, $out['windows'][0]['from']);
        $this->assertEqualsWithDelta(900, $out['windows'][0]['to'], 4);
        $this->assertSame([240, 250], $out['windows'][1]['range']);
    }

    public function test_autolap_with_the_same_number_of_laps_is_not_taken_as_a_match(): void
    {
        $user = User::factory()->onboarded()->create();
        // Sieben Autolap-Runden zu 1 km gegen sieben Abschnitte: Zufall.
        $laps = array_fill(0, 7, $this->lap(1000, 300));

        $this->assertNull(app(WorkoutExecution::class)->compare($this->steps(), $this->activity($user, $laps)));
        $this->assertSame('stream', app(WorkoutExecution::class)
            ->compare($this->steps(), $this->activity($user, $laps), null, StreamSampler::sample($this->rawPoints()))['method']);
    }

    public function test_an_open_warmup_cannot_be_laid_on_the_stream(): void
    {
        $user  = User::factory()->onboarded()->create();
        $steps = $this->steps();
        $steps[0] = ['type' => 'warmup', 'label' => 'Einlaufen', 'open' => true, 'zone' => 2];

        $this->assertNull(app(WorkoutExecution::class)->compare(
            $steps, $this->activity($user, array_fill(0, 9, $this->lap(1000, 300))), null, StreamSampler::sample($this->rawPoints()),
        ));
    }

    public function test_the_activity_page_shows_the_curve_and_the_last_same_session(): void
    {
        $user = User::factory()->onboarded()->create();

        $make = function (string $date, int $pace) use ($user) {
            $run = $this->activity($user, array_fill(0, 9, $this->lap(1000, 300)));
            ActivityStream::create(['activity_id' => $run->id, 'source' => 'garmin', 'points' => 1, 'data' => StreamSampler::sample($this->rawPoints($pace))]);
            TrainingSession::create([
                'user_id' => $user->id, 'planned_date' => $date, 'type' => 'interval', 'workout_variant' => 'intervall_1000',
                'title' => '3 × 1000 m', 'intensity' => 'high', 'status' => 'completed', 'activity_id' => $run->id, 'steps' => $this->steps(),
            ]);

            return $run;
        };

        $make(now()->subDays(30)->toDateString(), 250);
        $make(now()->subDays(14)->toDateString(), 248);
        $today = $make(now()->toDateString(), 245);

        $this->actingAs($user)->get(route('activities.show', $today))
            ->assertInertia(fn ($page) => $page
                ->where('execution.method', 'stream')
                ->has('chart.pace')
                ->has('chart.hr')
                ->where('comparison.date', now()->subDays(14)->locale('de')->isoFormat('dd DD.MM.'))
                ->has('comparison.pace'));
    }

    /**
     * Sörens Fahrtspiel vom 01.12.2026 (Zahlen nachgebaut): 15 min ein,
     * 10 × 1 min zügig / 1 min locker, 15 min aus geplant.
     */
    private function fartlekSteps(): array
    {
        return [
            ['type' => 'warmup', 'zone' => 1, 'label' => 'Einlaufen', 'pace_target' => '4:56–5:54', 'duration_min' => 15],
            ['type' => 'work', 'zone' => 5, 'label' => '1 min zügig', 'pace_target' => '3:52–3:57', 'repetitions' => 10, 'duration_min' => 1],
            ['type' => 'rest', 'zone' => 1, 'label' => '1 min locker', 'pace_target' => null, 'repetitions' => 10, 'duration_min' => 1],
            ['type' => 'cooldown', 'zone' => 1, 'label' => 'Auslaufen', 'pace_target' => '4:56–5:54', 'duration_min' => 15],
        ];
    }

    /** Runden wie von der COROS-Uhr: Einlaufen mit Pause darin, Auslaufen gekürzt. */
    private function fartlekLaps(bool $cooldown = true): array
    {
        $laps   = [['distance' => 2610, 'moving_time' => 900, 'elapsed_time' => 900 + 1080, 'average_heartrate' => 132]];
        for ($i = 0; $i < 10; $i++) {
            $laps[] = $this->lap(254, 60, 165);   // 3:56
            $laps[] = $this->lap(170, 60, 168);
        }
        if ($cooldown) {
            $laps[] = $this->lap(1250, 427, 148); // 7:07 statt 15 min
        }

        return $laps;
    }

    public function test_a_shortened_cooldown_and_a_pause_keep_the_watch_laps(): void
    {
        $user = User::factory()->onboarded()->create();

        $out = app(WorkoutExecution::class)->compare($this->fartlekSteps(), $this->activity($user, $this->fartlekLaps()));

        $this->assertSame('laps', $out['method']);
        $this->assertCount(10, $out['blocks']);
        $this->assertSame(['ok'], array_values(array_unique(array_column($out['blocks'], 'status'))));
        $this->assertSame('3:56', $out['blocks'][0]['actual']);
        $this->assertSame(165, $out['blocks'][0]['hr']);
        $this->assertGreaterThanOrEqual(95, $out['score']);
    }

    public function test_stopping_after_the_last_block_still_compares_the_blocks(): void
    {
        $user = User::factory()->onboarded()->create();

        $out = app(WorkoutExecution::class)->compare($this->fartlekSteps(), $this->activity($user, $this->fartlekLaps(cooldown: false)));

        $this->assertSame('laps', $out['method']);
        $this->assertCount(10, $out['blocks']);
        $this->assertSame('3:56', $out['blocks'][9]['actual']);
    }

    public function test_a_work_lap_far_from_its_block_still_rejects_the_laps(): void
    {
        $user = User::factory()->onboarded()->create();
        $laps = $this->fartlekLaps();
        $laps[3] = $this->lap(1000, 240, 170); // 4 min statt 1 min

        $this->assertNull(app(WorkoutExecution::class)->compare($this->fartlekSteps(), $this->activity($user, $laps)));
    }

    public function test_a_pause_in_the_warmup_does_not_shift_the_blocks_on_the_stream(): void
    {
        $user   = User::factory()->onboarded()->create();
        $points = [];
        $t      = 1_700_000_000;
        $d      = 0.0;
        // 7 min ein, 18 min Pause (keine Punkte), 8 min ein, dann die Blöcke.
        $plan = [[420, 340, 130], [-1080, 0, 0], [480, 340, 135]];
        for ($i = 0; $i < 10; $i++) {
            $plan[] = [60, 236, 165];
            $plan[] = [60, 350, 168];
        }
        $plan[] = [427, 341, 148];
        foreach ($plan as [$seconds, $pace, $hr]) {
            if ($seconds < 0) {
                $t += -$seconds;
                continue;
            }
            for ($i = 0; $i < $seconds; $i++) {
                $v = 1000 / $pace;
                $d += $v;
                $points[] = ['t' => $t++, 'd' => $d, 'v' => $v, 'hr' => $hr, 'alt' => 60];
            }
        }
        // Autolap je km: die Runden passen nicht, also die Messpunkte.
        $laps = array_fill(0, 22, $this->lap(1000, 300));

        $out = app(WorkoutExecution::class)->compare($this->fartlekSteps(), $this->activity($user, $laps), null, StreamSampler::sample($points));

        $this->assertSame('stream', $out['method']);
        foreach ($out['blocks'] as $b) {
            $this->assertEqualsWithDelta(236, $this->secs($b['actual']), 6, "Block {$b['n']}");
            $this->assertEqualsWithDelta(165, $b['hr'], 2, "Block {$b['n']}");
        }
        // Das Fenster im Verlauf steht auf der Uhrzeit, also hinter der Pause.
        $this->assertEqualsWithDelta(900 + 1080, $out['windows'][1]['from'], 4);
    }

    public function test_active_time_skips_pauses_but_keeps_sparse_recording(): void
    {
        $this->assertSame([0.0, 2.0, 4.0, 14.0, 16.0], app(WorkoutExecution::class)->activeTime([0, 2, 4, 14, 1000]));
    }

    private function secs(string $pace): int
    {
        [$m, $s] = explode(':', $pace);

        return (int) $m * 60 + (int) $s;
    }
}
