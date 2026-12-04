<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\BestEffort;
use App\Models\RunnerProfile;
use App\Models\User;
use App\Services\BestEffortService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Befund B9 der Plattform-Analyse (04.12.2026): der höchste VDOT gewinnt, also
 * hebt eine einzige falsche Bestzeit sechs Wochen lang jedes Tempo. Eine
 * Bestzeit, die nicht stimmen kann, wird nicht gespeichert und zählt nicht.
 */
class BestEffortPlausibilityTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'diag-0123456789abcdef0123456789abcdef';

    private int $seq = 9100;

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

    private function lauf(User $user, int $meters, int $seconds, int $daysAgo = 3): Activity
    {
        return Activity::create([
            'user_id' => $user->id, 'strava_id' => $this->seq++, 'name' => 'Lauf', 'type' => 'Run',
            'distance' => $meters, 'moving_time' => $seconds, 'elapsed_time' => $seconds,
            'start_date' => now()->subDays($daysAgo),
        ]);
    }

    private function sync(Activity $run, array $efforts): array
    {
        return app(BestEffortService::class)->syncFromActivityData($run, ['best_efforts' => array_map(
            fn ($seconds, $key) => ['name' => $key, 'distance' => BestEffortService::DISTANCES[$key], 'elapsed_time' => $seconds],
            $efforts, array_keys($efforts),
        )]);
    }

    /** Der Apple-Fall vom 03.12.2026: 6 km in 7:27/km, die Reihe doppelt so lang. */
    public function test_a_doubled_distance_series_leaves_no_best_effort(): void
    {
        Log::spy();

        $user = User::factory()->create();
        $run  = $this->lauf($user, 6000, 2682);

        $new = $this->sync($run, ['5k' => 1115, '10k' => 2235]);

        $this->assertSame([], $new);
        $this->assertSame(0, BestEffort::where('user_id', $user->id)->count());
        $this->assertNotNull($run->fresh()->best_efforts_synced_at);

        Log::shouldHaveReceived('warning')->twice()->withArgs(
            fn ($message, $context) => $message === 'Bestzeit verworfen' && $context['activity_id'] === $run->id,
        );
    }

    /** Auch bei einem langen Lauf: 5 km doppelt so schnell wie der Schnitt gibt es nicht. */
    public function test_a_doubled_series_is_caught_in_a_long_run_too(): void
    {
        $user = User::factory()->create();
        $run  = $this->lauf($user, 14000, 5040); // 6:00/km

        $this->sync($run, ['5k' => 900, '10k' => 1800]);

        $this->assertSame(0, BestEffort::where('user_id', $user->id)->count());
    }

    public function test_an_effort_longer_than_its_run_is_dropped(): void
    {
        $user = User::factory()->create();
        $run  = $this->lauf($user, 8000, 2400);

        $this->sync($run, ['5k' => 1500, '10k' => 3000]);

        $this->assertSame(['5k'], BestEffort::where('user_id', $user->id)->pluck('distance_key')->all());
    }

    /** Die Uhr misst 9,98 km, die Reihe 10,0 — das ist dieselbe Strecke. */
    public function test_a_few_metres_between_summary_and_series_do_not_matter(): void
    {
        $user = User::factory()->create();
        $run  = $this->lauf($user, 9980, 2700);

        $this->sync($run, ['10k' => 2705]);

        $this->assertSame(1, BestEffort::where('user_id', $user->id)->count());
    }

    public function test_faster_than_any_human_is_a_measuring_error(): void
    {
        $user = User::factory()->create();
        $run  = $this->lauf($user, 5200, 760);

        // 1 km in 2:10 und 5 km in 11:40 — beides schneller als Weltklasse.
        $this->sync($run, ['1k' => 130, '5k' => 700]);

        $this->assertSame(0, BestEffort::where('user_id', $user->id)->count());
    }

    /** Einlaufen, 5 km im Rennen, Auslaufen: der schnelle Teil ist echt. */
    public function test_a_race_inside_a_longer_run_stays(): void
    {
        $user = User::factory()->create();
        // 3 km in 6:30, 5 km in 4:00, 2 km in 7:00 → 5:21/km im Schnitt.
        $run = $this->lauf($user, 10000, 1170 + 1200 + 840);

        $this->sync($run, ['1k' => 232, '5k' => 1200]);

        $this->assertSame(2, BestEffort::where('user_id', $user->id)->count());
    }

    /** Ein schneller Kilometer in einem ruhigen Lauf ist eine Steigerung, kein Fehler. */
    public function test_a_fast_kilometre_in_an_easy_run_stays(): void
    {
        $user = User::factory()->create();
        $run  = $this->lauf($user, 10000, 3600);

        $this->sync($run, ['1k' => 200, '5k' => 1700]);

        $this->assertSame(2, BestEffort::where('user_id', $user->id)->count());
    }

    /** Was vor der Prüfung gespeichert wurde, hebt den VDOT nicht mehr. */
    public function test_a_stored_impossible_effort_no_longer_counts_for_the_vdot(): void
    {
        $user    = User::factory()->create();
        $profile = RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 6.0]);
        $run     = $this->lauf($user, 6000, 2682);

        BestEffort::create([
            'user_id' => $user->id, 'activity_id' => $run->id, 'distance_key' => '5k',
            'distance_m' => 5000, 'elapsed_time' => 1115, 'achieved_at' => $run->start_date,
        ]);

        $info = $profile->vdotInfo();

        $this->assertSame('threshold', $info['source']);
        $this->assertNull($info['from_effort']);
    }

    /**
     * Kein Vergleich mit der bisherigen Form: 5 km in 19:40 bei einer
     * gespeicherten Schwelle von 4:38 sind 14 % mehr — und echt (12.08.2026).
     */
    public function test_a_real_breakthrough_far_above_the_stored_threshold_counts(): void
    {
        $user    = User::factory()->create();
        $profile = RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.6333]);
        $run     = $this->lauf($user, 5100, 1204);

        $this->sync($run, ['5k' => 1180]);

        $info = $profile->vdotInfo();

        $this->assertSame('best_effort', $info['source']);
        $this->assertGreaterThan(50, $info['value']);
    }

    public function test_the_diagnose_report_lists_stored_efforts_that_cannot_be_true(): void
    {
        config(['services.diagnose.token' => self::TOKEN]);

        $user = User::factory()->onboarded()->create(['name' => 'Erika Muster']);
        RunnerProfile::updateOrCreate(['user_id' => $user->id], ['has_completed_setup' => true]);
        $bad  = $this->lauf($user, 6000, 2682);
        $good = $this->lauf($user, 8000, 2400, 5);

        foreach ([[$bad, 1115], [$good, 1500]] as [$run, $seconds]) {
            BestEffort::create([
                'user_id' => $user->id, 'activity_id' => $run->id, 'distance_key' => '5k',
                'distance_m' => 5000, 'elapsed_time' => $seconds, 'achieved_at' => $run->start_date,
            ]);
        }

        $response = $this->getJson('/diagnose/thresholds', ['Authorization' => 'Bearer ' . self::TOKEN])->assertOk();
        $rejected = collect($response->json('rows'))->firstWhere('id', $user->id)['best_efforts_rejected'];

        $this->assertCount(1, $rejected);
        $this->assertSame($bad->id, $rejected[0]['activity_id']);
        $this->assertSame('18:35', $rejected[0]['time']);
        $this->assertStringContainsString('1,6-mal', $rejected[0]['reason']);

        // Lesend: der Bericht löscht nichts.
        $this->assertSame(2, BestEffort::where('user_id', $user->id)->count());
    }
}
