<?php

namespace Tests\Feature;

use App\Jobs\CalculateThresholdPaceJob;
use App\Models\Activity;
use App\Models\BestEffort;
use App\Models\RunnerProfile;
use App\Models\ThresholdSnapshot;
use App\Models\User;
use App\Services\AI\AthleteProfileService;
use App\Services\Run\ThresholdTrend;
use App\Services\VdotService;
use App\Services\WebPushService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Schwelle im Verlauf (Statistik → Form, Jan 30.12.2026): der Verlauf der
 * Messungen wird nicht mehr bei 30 abgeschnitten, die geltende Schwelle wird
 * bei jeder Änderung gemerkt, und die Form-Antwort trägt die Daten für die
 * Karte (Messungen, Bestzeiten, geltende Schwelle).
 */
class ThresholdTrendTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-30 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function athlete(float $threshold = 4.5, array $history = []): User
    {
        $user = User::factory()->onboarded()->create();
        RunnerProfile::create([
            'user_id'                => $user->id,
            'threshold_speed'        => $threshold,
            'threshold_heart_rate'   => 172,
            'max_heart_rate'         => 190,
            'threshold_pace_history' => $history,
        ]);
        $user->unsetRelation('runnerProfile');

        return $user;
    }

    private function profile(User $user): RunnerProfile
    {
        return RunnerProfile::where('user_id', $user->id)->first();
    }

    // ── Verlauf der Messungen ────────────────────────────────────────────

    public function test_the_history_is_no_longer_cut_at_thirty(): void
    {
        $history = [];
        for ($i = 40; $i >= 1; $i--) {
            $history[] = ['date' => now()->subDays($i * 7)->format('d.m.Y'), 'pace' => 4.6, 'pace_formatted' => '4:36', 'confidence' => 'medium'];
        }
        $user = $this->athlete(4.6, $history);

        $this->mock(AthleteProfileService::class, function ($m) {
            $m->shouldReceive('forUser')->andReturnSelf();
            $m->shouldReceive('calculateThresholdPaceWithAI')->andReturn(['pace' => 4.55, 'range' => '4:30-4:35', 'confidence' => 'high', 'evidence' => []]);
        });
        $this->mock(WebPushService::class, fn ($m) => $m->shouldReceive('sendToUser')->andReturnNull());

        Activity::create([
            'user_id' => $user->id, 'strava_id' => 4242, 'name' => 'Lauf', 'type' => 'Run',
            'start_date' => now(), 'distance' => 10000, 'moving_time' => 3000,
            'elapsed_time' => 3000, 'average_speed' => 3.33,
        ]);

        (new CalculateThresholdPaceJob($user->id))->handle(app(AthleteProfileService::class), app(WebPushService::class));

        $this->assertCount(41, $this->profile($user)->threshold_pace_history);
        // Der Job merkt dabei auch die neue geltende Schwelle.
        $this->assertSame(1, ThresholdSnapshot::where('user_id', $user->id)->count());
    }

    // ── Geltende Schwelle ────────────────────────────────────────────────

    public function test_a_snapshot_is_only_written_when_the_threshold_changes(): void
    {
        $user = $this->athlete(4.5);

        $this->assertTrue(ThresholdTrend::record($this->profile($user)));
        $this->assertFalse(ThresholdTrend::record($this->profile($user)));
        $this->assertSame(270, ThresholdSnapshot::where('user_id', $user->id)->value('pace_sec'));

        // Am nächsten Tag unverändert: keine neue Zeile.
        Carbon::setTestNow('2026-12-31 05:00:00');
        Artisan::call('threshold:snapshot');
        $this->assertSame(1, ThresholdSnapshot::where('user_id', $user->id)->count());

        // Neue Schwelle: neue Zeile für den Tag.
        $this->profile($user)->update(['threshold_speed' => 4.4]);
        Artisan::call('threshold:snapshot');
        $this->assertSame(2, ThresholdSnapshot::where('user_id', $user->id)->count());
        $this->assertSame(264, ThresholdSnapshot::where('user_id', $user->id)->orderByDesc('date')->value('pace_sec'));

        // Am selben Tag noch einmal geändert: der letzte Stand gewinnt, keine dritte Zeile.
        $this->profile($user)->update(['threshold_speed' => 4.3]);
        Artisan::call('threshold:snapshot');
        $this->assertSame(2, ThresholdSnapshot::where('user_id', $user->id)->count());
        $this->assertSame(258, ThresholdSnapshot::where('user_id', $user->id)->orderByDesc('date')->value('pace_sec'));
    }

    public function test_the_migration_records_todays_threshold_for_every_profile(): void
    {
        $user = $this->athlete(4.5);
        ThresholdSnapshot::query()->delete();

        $migration = require database_path('migrations/2026_12_30_120000_create_threshold_snapshots.php');
        $migration->down();
        $migration->up();

        $this->assertSame(270, ThresholdSnapshot::where('user_id', $user->id)->value('pace_sec'));
        $this->assertSame('2026-12-30', ThresholdSnapshot::where('user_id', $user->id)->first()->date->toDateString());
    }

    // ── Daten für die Karte ──────────────────────────────────────────────

    private function effort(User $user, string $key, int $meters, int $seconds, string $date, string $type = 'Run'): void
    {
        static $id = 9000;
        $activity = Activity::create([
            'user_id' => $user->id, 'strava_id' => ++$id, 'name' => 'Lauf', 'type' => $type,
            'start_date' => Carbon::parse($date)->setTime(8, 0), 'distance' => $meters + 1000,
            'moving_time' => $seconds + 360, 'elapsed_time' => $seconds + 360,
            'average_speed' => ($meters + 1000) / ($seconds + 360),
        ]);
        BestEffort::create([
            'user_id' => $user->id, 'activity_id' => $activity->id, 'distance_key' => $key,
            'distance_m' => $meters, 'elapsed_time' => $seconds, 'achieved_at' => Carbon::parse($date)->setTime(8, 30),
        ]);
    }

    public function test_the_form_tab_carries_the_trend(): void
    {
        $user = $this->athlete(4.5, [
            ['date' => '02.02.2025', 'pace' => 5.0, 'confidence' => 'low'],   // älter als ein Jahr
            ['date' => '02.08.2026', 'pace' => 4.63, 'confidence' => 'medium'],
            ['date' => '20.12.2026', 'pace' => 4.5, 'confidence' => 'high'],
        ]);
        ThresholdTrend::record($this->profile($user));

        // 5 km: erst 25:00, dann 24:00 (schneller), dann 24:30 (langsamer, kein Punkt).
        $this->effort($user, '5k', 5000, 1500, '2026-09-01');
        $this->effort($user, '5k', 5000, 1440, '2026-10-01');
        $this->effort($user, '5k', 5000, 1470, '2026-11-01');
        // Laufband zählt nicht (kein Straßenlauf).
        $this->effort($user, '10k', 10000, 2700, '2026-10-15', 'VirtualRun');
        // Unmöglich schnell: 5 km in 10:00.
        $this->effort($user, '5k', 5000, 600, '2026-11-20');

        // Die Karte gehört zum mutigen Design.
        $user->forceFill(['preview_enabled' => true])->save();

        $this->actingAs($user)->get('/statistics?tab=form')->assertOk()
            ->assertInertia(function ($page) {
                $trend = $page->toArray()['props']['form']['tempo']['trend'];

                $this->assertSame(['2026-08-02', '2026-12-20'], array_column($trend['measurements'], 'date'));
                $this->assertSame([278, 270], array_column($trend['measurements'], 'pace_sec'));

                $this->assertSame(['2026-09-01', '2026-10-01'], array_column($trend['bests'], 'date'));
                $this->assertSame('5 km', $trend['bests'][0]['distance']);
                $this->assertSame('24:00', $trend['bests'][1]['time']);

                $this->assertSame(270, $trend['now']['pace_sec']);
                $this->assertSame([270], array_column($trend['snapshots'], 'pace_sec'));
                $this->assertSame('2026-12-30', $trend['to']);
            });
    }

    public function test_without_the_bold_design_the_trend_is_not_computed(): void
    {
        $user = $this->athlete(4.5, [['date' => '02.08.2026', 'pace' => 4.63, 'confidence' => 'medium']]);

        $this->actingAs($user)->get('/statistics?tab=form')->assertOk()
            ->assertInertia(fn ($page) => $this->assertNull($page->toArray()['props']['form']['tempo']['trend']));
    }

    /**
     * Die Veränderung im Zeitraum kommt aus einer Reihe: was galt. Vorher
     * stand die erste Messung gegen die geltende Schwelle, und ein Wechsel
     * der Quelle (Bestzeit statt Messung) sah aus wie ein Formgewinn.
     */
    public function test_the_series_runs_from_before_the_window_to_now(): void
    {
        $user = $this->athlete(4.5, [
            ['date' => '02.11.2025', 'pace' => 4.9, 'confidence' => 'low'],    // vor dem Jahr, älter
            ['date' => '01.12.2025', 'pace' => 4.8, 'confidence' => 'low'],    // vor dem Jahr, der letzte davor
            ['date' => '02.08.2026', 'pace' => 4.63, 'confidence' => 'medium'],
            ['date' => '20.12.2026', 'pace' => 4.5, 'confidence' => 'high'],
        ]);
        // 5 km in 19:30 am 22.12.: schneller als die Messung, die Schwelle gilt jetzt aus der Bestzeit.
        $this->effort($user, '5k', 5000, 1170, '2026-12-22');
        ThresholdTrend::record($this->profile($user));

        $this->assertContains('5k', VdotService::EFFORT_KEYS);

        $trend  = ThresholdTrend::forUser($user->fresh());
        $series = $trend['series'];
        $now    = $trend['now'];

        // Vor dem Jahr nur der letzte Wert, der beim Beginn galt.
        $this->assertSame('2025-12-01', $series[0]['date']);
        $this->assertSame(['2025-12-01', '2026-08-02', '2026-12-20', '2026-12-30'], array_column($series, 'date'));
        $this->assertSame('threshold', $series[0]['source']);

        // Das Ende ist die geltende Schwelle, mit Herkunft aus thresholdDisplay().
        $display = $this->profile($user)->thresholdDisplay();
        $this->assertSame('best_effort', $now['source']);
        $this->assertSame($display['label'], $now['label']);
        $this->assertSame($display['pace'], \App\Services\PaceFormat::fromSeconds($now['pace_sec']));
        $this->assertSame($now, end($series));
        $this->assertLessThan(270, $now['pace_sec']);
    }
}
