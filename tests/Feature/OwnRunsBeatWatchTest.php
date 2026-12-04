<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\GarminDailyMetric;
use App\Models\RunnerProfile;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Run\SessionStructure;
use App\Services\Vdot;
use App\Services\VdotService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Eigene Läufe schlagen die VO2max der Uhr (Jan, 04.12.2026).
 *
 * Ohne gemessene Schwelle galt die Uhr allein. Bei zwei Konten mit Apple
 * Health stand sie zwei Minuten pro Kilometer über dem, was die Läufe
 * zeigen, und jede Trainingspace mit ihr. Die Regel: keine gemessene
 * Schwelle, mindestens drei Läufe in sechs Wochen, und die Uhr mehr als
 * 45 s/km schneller als die gerechnete Schwelle — dann gilt die Rechnung.
 */
class OwnRunsBeatWatchTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'diag-0123456789abcdef0123456789abcdef';

    private int $nextId = 8200;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-04 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function athlete(?float $threshold = null): RunnerProfile
    {
        $user = User::factory()->onboarded()->create(['name' => 'Erika Muster']);

        return RunnerProfile::updateOrCreate(['user_id' => $user->id], [
            'threshold_speed' => $threshold, 'max_heart_rate' => 185, 'has_completed_setup' => true,
        ])->fresh();
    }

    private function watch(RunnerProfile $profile, float $vo2max, string $source = 'apple'): void
    {
        GarminDailyMetric::create([
            'user_id' => $profile->user_id, 'date' => now()->subDays(2)->toDateString(),
            'vo2max' => $vo2max, 'source' => $source,
        ]);
    }

    private function lauf(RunnerProfile $profile, int $daysAgo, int $meters, int $seconds, string $type = 'Run'): Activity
    {
        return Activity::create([
            'user_id' => $profile->user_id, 'strava_id' => $this->nextId++, 'name' => 'Lauf', 'type' => $type,
            'distance' => $meters, 'moving_time' => $seconds, 'elapsed_time' => $seconds,
            'average_speed' => $meters / $seconds,
            'start_date' => now()->subDays($daysAgo)->setTime(8, 0),
        ]);
    }

    /** Drei ruhige Läufe in 6:30/km — die Uhr sagt VO2max 40 (Schwelle 5:06). */
    private function slowRuns(RunnerProfile $profile, int $count = 3): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->lauf($profile, 3 + $i * 4, 5000, 1950);
        }
    }

    public function test_runs_far_slower_than_the_watch_set_the_vdot(): void
    {
        $profile = $this->athlete();
        $this->watch($profile, 40);
        $this->slowRuns($profile);

        $info = $profile->vdotInfo();

        $this->assertSame('runs', $info['source']);
        $this->assertEqualsWithDelta(Vdot::fromPerformance(5000, 1950), $info['value'], 0.001);
        $this->assertSame(['garmin'], $info['ignored']);
        $this->assertSame(40.0, $info['from_garmin']);
        $this->assertSame('aus 5,0 km in 32:30 am 23.11.', $info['label']);

        // Die Schwelle, mit der Zonen und Plan rechnen, liegt bei den Läufen.
        $this->assertGreaterThan(
            Vdot::paceAt(40, Vdot::THRESHOLD) + VdotService::WATCH_GAP_SECONDS,
            Vdot::paceAt($info['value'], Vdot::THRESHOLD),
        );
    }

    public function test_the_athlete_sees_both_sources_and_why_the_watch_does_not_count(): void
    {
        $profile = $this->athlete();
        $this->watch($profile, 40);
        $this->slowRuns($profile);

        $shown   = $profile->thresholdDisplay();
        $sources = collect($shown['sources'])->keyBy('key');

        $this->assertSame('runs', $shown['source']);
        $this->assertSame('aus 5,0 km in 32:30 am 23.11.', $shown['label']);
        $this->assertNull($shown['measured']);

        $this->assertSame(['runs', 'garmin'], $sources->keys()->all());
        $this->assertTrue($sources['runs']['used']);
        $this->assertSame('Deine Läufe', $sources['runs']['name']);
        $this->assertSame($shown['pace'], $sources['runs']['pace']);
        $this->assertFalse($sources['garmin']['used']);
        $this->assertSame('zählt nicht, deine Läufe zeigen deutlich weniger', $sources['garmin']['note']);

        // Die Zonen folgen derselben Zahl.
        $this->assertSame($profile->calculatePaceZones(), $profile->fresh()->pace_zones);
    }

    public function test_two_runs_are_not_enough_to_contradict_the_watch(): void
    {
        $profile = $this->athlete();
        $this->watch($profile, 40);
        $this->slowRuns($profile, 2);

        $info = $profile->vdotInfo();

        $this->assertSame('garmin', $info['source']);
        $this->assertSame(40.0, $info['value']);
        $this->assertArrayNotHasKey('runs', $info['candidates']);
        $this->assertSame([], $info['ignored']);
    }

    /** 10 km in 55:00 sind VDOT 35,7 — Schwelle rund eine halbe Minute hinter der Uhr. */
    public function test_a_watch_within_45_seconds_of_the_runs_still_counts(): void
    {
        $profile = $this->athlete();
        $this->watch($profile, 40);
        $this->lauf($profile, 3, 10000, 3300);
        $this->lauf($profile, 8, 6000, 2400);
        $this->lauf($profile, 12, 6000, 2400);

        $gap = Vdot::paceAt(Vdot::fromPerformance(10000, 3300), Vdot::THRESHOLD) - Vdot::paceAt(40, Vdot::THRESHOLD);
        $this->assertGreaterThan(20, $gap);
        $this->assertLessThan(VdotService::WATCH_GAP_SECONDS, $gap);

        $info = $profile->vdotInfo();

        $this->assertSame('garmin', $info['source']);
        $this->assertArrayNotHasKey('runs', $info['candidates']);
    }

    /** Ein schneller Lauf hebt die Rechnung sofort — und die Uhr gilt wieder. */
    public function test_a_fast_run_brings_the_watch_back(): void
    {
        $profile = $this->athlete();
        $this->watch($profile, 40);
        $this->slowRuns($profile);

        $this->assertSame('runs', $profile->vdotInfo()['source']);

        $this->lauf($profile, 1, 10000, 3300);

        $this->assertSame('garmin', $profile->fresh()->vdotInfo()['source']);
    }

    /** Ein schneller Lauf, der noch weit hinter der Uhr liegt, hebt die Rechnung selbst. */
    public function test_a_faster_run_lifts_the_value_from_the_runs(): void
    {
        $profile = $this->athlete();
        $this->watch($profile, 50);
        $this->slowRuns($profile);

        $before = $profile->vdotInfo()['value'];

        $this->lauf($profile, 1, 5000, 1650); // 5:30/km

        $info = $profile->fresh()->vdotInfo();

        $this->assertSame('runs', $info['source']);
        $this->assertGreaterThan($before, $info['value']);
        $this->assertSame('aus 5,0 km in 27:30 am 03.12.', $info['label']);
    }

    /** Mit einer gemessenen Schwelle bleibt alles, wie es war: die Uhr zählt ohnehin nicht. */
    public function test_a_measured_threshold_is_left_alone(): void
    {
        $profile = $this->athlete(threshold: 6.0);
        $this->watch($profile, 40, 'garmin');
        $this->slowRuns($profile);

        $info = $profile->vdotInfo();

        $this->assertSame('threshold', $info['source']);
        $this->assertArrayNotHasKey('runs', $info['candidates']);
        $this->assertSame(['garmin'], $info['ignored']);

        $note = collect($profile->thresholdDisplay()['sources'])->firstWhere('key', 'garmin')['note'];
        $this->assertSame('zählt nur ohne Messung aus deinen Läufen', $note);
    }

    public function test_without_a_watch_value_the_runs_alone_set_nothing(): void
    {
        $profile = $this->athlete();
        $this->slowRuns($profile);

        $this->assertNull($profile->vdotInfo());
    }

    /** Läufe außerhalb der sechs Wochen und Trail-Läufe widersprechen der Uhr nicht. */
    public function test_old_runs_and_trail_runs_do_not_count(): void
    {
        $profile = $this->athlete();
        $this->watch($profile, 40);
        $this->lauf($profile, 3, 5000, 1950);
        $this->lauf($profile, 7, 5000, 1950);
        $this->lauf($profile, 60, 5000, 1950);
        $this->lauf($profile, 10, 5000, 1950, 'TrailRun');

        $this->assertSame('garmin', $profile->vdotInfo()['source']);
    }

    public function test_the_diagnose_report_names_the_source_that_applies(): void
    {
        config(['services.diagnose.token' => self::TOKEN]);

        $profile = $this->athlete();
        $this->watch($profile, 40);
        $this->slowRuns($profile);

        $response = $this->getJson('/diagnose/thresholds', ['Authorization' => 'Bearer ' . self::TOKEN])->assertOk();
        $row      = collect($response->json('rows'))->firstWhere('id', $profile->user_id);

        $this->assertSame('runs', $row['applies']['source']);
        $this->assertSame($row['computed']['combined']['pace'], $row['applies']['pace']);
        $this->assertSame($row['applies']['pace'], $row['own_runs']['pace']);
        $this->assertNotNull($row['watch']);
    }

    /**
     * Ein geplanter Lauf, gebaut mit den Tempi, die am Tag des Bauens galten.
     */
    private function plannedRun(RunnerProfile $profile, int $inDays, string $type, int $minutes, array $attributes = []): TrainingSession
    {
        $session = new TrainingSession($attributes + [
            'user_id' => $profile->user_id, 'planned_date' => now()->addDays($inDays)->toDateString(),
            'type' => $type, 'title' => 'Ruhig nach Puls', 'intensity' => 'low',
            'duration_min' => $minutes, 'status' => 'planned',
        ]);
        $session->setRelation('user', User::find($profile->user_id));

        $this->assertTrue(app(SessionStructure::class)->apply($session));
        $session->unsetRelation('user');
        $session->save();

        return $session;
    }

    /** Sekunden je km der ersten Pace in einem Abschnitt. */
    private static function seconds(string $pace): int
    {
        preg_match('/(\d+):(\d{2})/', $pace, $m);

        return (int) $m[1] * 60 + (int) $m[2];
    }

    /**
     * Der Fall vom 04.12.2026: die Läufe standen mit den Tempi der Uhr im
     * Plan, der Coach hatte sie gepinnt („Ruhig nach Puls"), und die Athletin
     * fragte: „Die Läufe müssen langsamer oder?"
     */
    public function test_planned_runs_follow_the_new_paces_also_when_the_coach_pinned_them(): void
    {
        $profile = $this->athlete();
        $this->watch($profile, 40);

        // Gebaut, solange die Uhr galt.
        $free    = $this->plannedRun($profile, 2, 'easy_run', 30);
        $pinned  = $this->plannedRun($profile, 4, 'easy_run', 20, ['pinned_at' => now()]);
        $tempo   = $this->plannedRun($profile, 6, 'tempo_run', 45, ['title' => 'Schwelle in Blöcken', 'intensity' => 'high']);
        $builder = $this->plannedRun($profile, 8, 'easy_run', 30, ['pinned_at' => now()]);
        $builder->forceFill(['workout_variant' => null])->save();

        $fast = self::seconds($free->pace_target);
        $this->assertSame($free->pace_target, $pinned->pace_target);

        $this->slowRuns($profile);
        $this->assertSame('runs', $profile->fresh()->vdotInfo()['source']);

        (require database_path('migrations/2026_12_04_150000_rebuild_paces_where_runs_beat_the_watch.php'))->up();

        foreach ([$free, $pinned] as $session) {
            $fresh = $session->fresh();

            $this->assertGreaterThan($fast + VdotService::WATCH_GAP_SECONDS, self::seconds($fresh->pace_target), 'Der lockere Lauf ist langsamer geworden.');
            $this->assertSame($session->duration_min, $fresh->duration_min);
            $this->assertLessThan((float) $session->distance_km, (float) $fresh->distance_km);
            $this->assertSame('Ruhig nach Puls', $fresh->title);
            $this->assertSame($fresh->pace_target, $fresh->steps[0]['pace_target']);
        }

        $this->assertNotNull($pinned->fresh()->pinned_at);
        $this->assertGreaterThan(self::seconds($tempo->pace_target) + VdotService::WATCH_GAP_SECONDS, self::seconds($tempo->fresh()->pace_target));

        // Hinter einem Pin ohne Baustein steht eine eigene Struktur — die bleibt.
        $this->assertEquals($builder->steps, $builder->fresh()->steps);
        $this->assertSame($builder->pace_target, $builder->fresh()->pace_target);
    }

    /** Wo die Uhr weiter gilt oder eine Schwelle gemessen ist, fasst das Nachziehen nichts an. */
    public function test_the_rebuild_touches_only_accounts_where_the_runs_apply(): void
    {
        $watchOnly = $this->athlete();
        $this->watch($watchOnly, 40);
        $this->slowRuns($watchOnly, 2);

        $measured = $this->athlete(threshold: 5.0);
        $this->watch($measured, 40);
        $this->slowRuns($measured);

        $a = $this->plannedRun($watchOnly, 2, 'easy_run', 30);
        $b = $this->plannedRun($measured, 2, 'easy_run', 30);

        // Stünde hier ein anderer Ablauf, hätte ihn jemand neu gebaut.
        $marker = [['type' => 'work', 'label' => 'Unberührt', 'duration_min' => 30, 'pace_target' => '5:00', 'repetitions' => null]];
        TrainingSession::whereIn('id', [$a->id, $b->id])->update(['steps' => json_encode($marker)]);

        (require database_path('migrations/2026_12_04_150000_rebuild_paces_where_runs_beat_the_watch.php'))->up();

        $this->assertSame('Unberührt', $a->fresh()->steps[0]['label']);
        $this->assertSame('Unberührt', $b->fresh()->steps[0]['label']);
    }

    /** Ein offenes Einlaufen (Lap-Taste) übersteht den Neuaufbau. */
    public function test_the_rebuild_keeps_an_open_warmup(): void
    {
        $profile = $this->athlete();
        $this->watch($profile, 40);

        $session = new TrainingSession([
            'user_id' => $profile->user_id, 'planned_date' => now()->addDays(3)->toDateString(),
            'type' => 'tempo_run', 'title' => 'Schwelle', 'intensity' => 'high',
            'duration_min' => 45, 'status' => 'planned', 'pinned_at' => now(),
        ]);
        $this->assertTrue(app(SessionStructure::class)->apply($session, openWarmup: true));
        $session->save();
        $this->assertTrue($session->steps[0]['open']);

        $this->slowRuns($profile);

        Artisan::call('sessions:rebuild-steps', ['--user' => $profile->user_id, '--pinned' => true]);

        $this->assertTrue($session->fresh()->steps[0]['open']);
    }
}
