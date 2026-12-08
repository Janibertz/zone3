<?php

namespace Tests\Feature;

use App\Jobs\GenerateSessionReviewJob;
use App\Models\Activity;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Review\SessionHighlights;
use App\Services\Run\WorkoutExecution;
use App\Services\TrainingLoadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Jan, 08.12.2026: Laufclub mit eigenem Workout (Einlaufen bis Lap-Taste,
 * 10 × 30 s schnell / 2 min Traben ohne Pace, Auslaufen bis Lap-Taste).
 * Alle Blöcke in der Pace — der Coach schrieb „deutlich langsamer als
 * geplant“ und „länger als geplant“. Die Nachricht stellte den Schnitt des
 * ganzen Laufs (5:24) gegen die Pace der schnellen Abschnitte (4:01) und
 * die Strecke mit Ein- und Auslaufen gegen den Plan ohne sie. Und weil die
 * Uhr im Einlaufen eine Autolap-Runde setzte (23 Runden, 22 Abschnitte),
 * gab es auch auf der Aktivitätsseite kein Soll/Ist.
 */
class IntervalReviewTest extends TestCase
{
    use RefreshDatabase;

    private function steps(): array
    {
        return [
            ['open' => true, 'type' => 'warmup', 'zone' => 2, 'label' => 'Aufwärmen', 'distance_m' => null, 'pace_target' => '5:30', 'repetitions' => null, 'duration_min' => 0],
            ['type' => 'work', 'zone' => 5, 'label' => 'Intervall', 'distance_m' => null, 'pace_target' => '4:01', 'repetitions' => 10, 'duration_min' => 0.5],
            ['type' => 'rest', 'zone' => 1, 'label' => 'Pause', 'distance_m' => null, 'pace_target' => null, 'repetitions' => 10, 'duration_min' => 2],
            ['open' => true, 'type' => 'cooldown', 'zone' => 2, 'label' => 'Auslaufen', 'distance_m' => null, 'pace_target' => '5:30', 'repetitions' => null, 'duration_min' => 0],
        ];
    }

    private function lap(float $m, float $moving, ?float $elapsed = null, int $hr = 160): array
    {
        return ['distance' => $m, 'moving_time' => $moving, 'elapsed_time' => $elapsed ?? $moving, 'average_heartrate' => $hr];
    }

    /** Die Runden von Jans Lauf (Garmin Enduro 3). */
    private function jansLaps(): array
    {
        $laps = [$this->lap(1003.7, 340, 341, 135), $this->lap(224.6, 81, 500, 142)];
        foreach ([131.1, 131.1, 131.6, 131.5, 129.4, 129.5, 131.8, 131.8, 134.8, 163.0] as $i => $fast) {
            $laps[] = $this->lap($fast, 30, null, 165);
            $laps[] = $this->lap([345.1, 351.9, 361.6, 356.2, 361.8, 345.4, 334.8, 351.1, 352.1, 293.0][$i], 120, null, 168);
        }
        $laps[] = $this->lap(955.8, 338, 1053, 146);

        return $laps;
    }

    private function jansSession(array $laps): TrainingSession
    {
        $user = User::factory()->onboarded()->create();
        $activity = Activity::create([
            'user_id' => $user->id, 'source' => Activity::SOURCE_GARMIN, 'name' => 'KRAFT', 'type' => 'Run',
            'distance' => 6982.84, 'moving_time' => 2259, 'elapsed_time' => 2261,
            'average_speed' => 6982.84 / 2259, 'average_heartrate' => 158,
            'start_date' => now()->subHour(), 'laps' => $laps,
        ]);

        return TrainingSession::create([
            'user_id' => $user->id, 'planned_date' => now()->toDateString(), 'type' => 'interval',
            'title' => 'KRAFT 30Sek FAST - 2 Min EASY', 'description' => '', 'intensity' => 'high',
            'status' => 'completed', 'activity_id' => $activity->id, 'was_unplanned' => false,
            'steps' => $this->steps(),
            'planned_snapshot' => ['type' => 'interval', 'title' => 'KRAFT', 'distance_km' => 4.9, 'duration_min' => 25, 'pace_target' => '4:01', 'zone' => 5],
        ])->fresh(['activity', 'user']);
    }

    private function invokeJob(TrainingSession $s, string $method, array $extra = []): mixed
    {
        $job = new GenerateSessionReviewJob($s->id);
        $m   = new \ReflectionMethod($job, $method);

        return $m->invoke($job, $s, ...$extra);
    }

    public function test_extra_laps_in_an_open_warmup_still_give_a_comparison(): void
    {
        $s   = $this->jansSession($this->jansLaps());
        $out = app(WorkoutExecution::class)->compare($s->steps, $s->activity);

        $this->assertNotNull($out);
        $this->assertSame('laps', $out['method']);
        $this->assertCount(10, $out['blocks']);
        // Der letzte schnelle Abschnitt war ein Endspurt (163 m in 30 s).
        $this->assertSame('Neun von zehn Blöcken geschafft. Block 10 war im Schnitt 45 s zu schnell.', $out['sentence']);
        $this->assertGreaterThanOrEqual(85, $out['score']);
    }

    public function test_the_review_judges_the_blocks_not_the_average_of_the_whole_run(): void
    {
        $s       = $this->jansSession($this->jansLaps());
        $signals = $this->invokeJob($s, 'signals');

        $this->assertArrayNotHasKey('pace_off_s', $signals);
        $this->assertArrayNotHasKey('km_off_pct', $signals);
        $this->assertArrayNotHasKey('min_off_pct', $signals);
        $this->assertTrue($signals['as_planned']);
        $this->assertSame('on_target', SessionHighlights::pick($signals)['key']);

        $facts = $this->invokeJob($s, 'buildFacts', [app(TrainingLoadService::class)]);
        $this->assertStringNotContainsString('langsamer als vorgesehen', $facts);
        $this->assertStringNotContainsString('+42 %', $facts);
        $this->assertStringContainsString('Neun von zehn Blöcken geschafft.', $facts);
        $this->assertStringContainsString('Belastungsabschnitte in 4:01', $facts);
    }

    public function test_slow_blocks_are_still_called_slow(): void
    {
        $laps = $this->jansLaps();
        foreach ($laps as $i => $lap) {
            if ($lap['moving_time'] == 30) {
                $laps[$i]['distance'] = 112; // 4:28/km statt 4:01
            }
        }
        $signals = $this->invokeJob($this->jansSession($laps), 'signals');

        $this->assertGreaterThanOrEqual(8, $signals['pace_off_s']);
        $this->assertSame('too_slow', SessionHighlights::pick($signals)['key']);
    }

    public function test_without_a_comparison_the_review_says_nothing_about_the_pace(): void
    {
        // Runden ohne Bezug zum Ablauf (Autolap je km).
        $laps    = array_fill(0, 7, $this->lap(1000, 320));
        $s       = $this->jansSession($laps);
        $signals = $this->invokeJob($s, 'signals');

        $this->assertArrayNotHasKey('pace_off_s', $signals);
        $this->assertFalse($signals['as_planned']);
        $this->assertSame('routine', SessionHighlights::pick($signals)['key']);

        $facts = $this->invokeJob($s, 'buildFacts', [app(TrainingLoadService::class)]);
        $this->assertStringContainsString('nicht einzeln auswertbar', $facts);
        $this->assertStringNotContainsString('langsamer als vorgesehen', $facts);
    }
}
