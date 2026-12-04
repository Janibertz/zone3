<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Event;
use App\Models\User;
use App\Services\Run\ThresholdEstimate;
use App\Services\Vdot;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Die gerechnete Schwelle im Schattenbetrieb (Paket 3 der Plattform-Analyse,
 * 04.12.2026): zwei Werte aus den Läufen, immer gleich und mit Herkunft.
 * Der Diagnose-Bericht zeigt sie; im Produkt liest sie nur VdotService, wenn
 * sie der VO2max der Uhr deutlich widerspricht (OwnRunsBeatWatchTest).
 */
class ThresholdEstimateTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'diag-0123456789abcdef0123456789abcdef';

    private int $nextId = 7000;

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

    public function test_a_race_effort_sets_the_performance_value(): void
    {
        $user = $this->athlete();
        $run  = $this->lauf($user, 5, 10000, 2400); // 10 km in 40:00

        $result = app(ThresholdEstimate::class)->forUser($user);

        $this->assertEqualsWithDelta(Vdot::fromPerformance(10000, 2400), $result['performance']['vdot'], 0.001);
        $this->assertSame($run->id, $result['performance']['activity_id']);
        $this->assertSame('performance', $result['combined']['source']);
        // VDOT 51,9 → Schwelle bei rund 4:08/km.
        $this->assertEqualsWithDelta(248, $result['combined']['pace'], 3);
    }

    public function test_the_fast_block_inside_a_run_counts_not_the_average(): void
    {
        $user = $this->athlete();

        // 2 km Einlaufen, 5 km in 4:00, 2 km Auslaufen.
        $laps = [];
        foreach ([360, 360, 240, 240, 240, 240, 240, 360, 360] as $seconds) {
            $laps[] = ['distance' => 1000, 'moving_time' => $seconds, 'elapsed_time' => $seconds];
        }
        $this->lauf($user, 3, 9000, 2640, $laps);

        $result = app(ThresholdEstimate::class)->forUser($user);

        $this->assertSame(5000, $result['performance']['meters']);
        $this->assertSame(1200, $result['performance']['seconds']);
        $this->assertEqualsWithDelta(Vdot::fromPerformance(5000, 1200), $result['performance']['vdot'], 0.001);
    }

    public function test_a_stored_best_effort_counts_where_the_laps_miss_it(): void
    {
        $user = $this->athlete();

        // 24 km in 2:00 h ohne Runden, darin 10 km in 44:37 (aus den Messpunkten).
        $run = $this->lauf($user, 20, 24000, 7200);
        \App\Models\BestEffort::create([
            'user_id' => $user->id, 'activity_id' => $run->id, 'distance_key' => '10k',
            'distance_m' => 10000, 'elapsed_time' => 2677, 'achieved_at' => $run->start_date,
        ]);

        $result = app(ThresholdEstimate::class)->forUser($user);

        $this->assertSame(10000, $result['performance']['meters']);
        $this->assertEqualsWithDelta(Vdot::fromPerformance(10000, 2677), $result['performance']['vdot'], 0.001);
    }

    public function test_the_window_can_be_widened_for_the_comparison(): void
    {
        $user = $this->athlete();
        $this->lauf($user, 70, 10000, 2400);

        $this->assertNull(app(ThresholdEstimate::class)->forUser($user)['performance']);
        $this->assertNotNull(app(ThresholdEstimate::class)->forUser($user, days: 90)['performance']);
    }

    public function test_a_measuring_error_never_becomes_fitness(): void
    {
        $user = $this->athlete();

        // Eine Runde in 2:00/km (GPS-Sprung) zwischen normalen Kilometern.
        $laps = [];
        foreach ([330, 330, 120, 330, 330, 330] as $seconds) {
            $laps[] = ['distance' => 1000, 'moving_time' => $seconds, 'elapsed_time' => $seconds];
        }
        $this->lauf($user, 2, 6000, 1770, $laps);

        // Und ein ganzer Lauf mit verdoppelter Strecke (der Apple-Fall).
        $this->lauf($user, 1, 20000, 1800);

        $result = app(ThresholdEstimate::class)->forUser($user);

        // Kein Abschnitt reicht über die kaputte Runde: es bleibt der ganze
        // Lauf mit seinem Schnitt oder die drei Kilometer danach.
        $this->assertLessThan(40, $result['performance']['vdot']);
    }

    public function test_the_pulse_value_follows_from_pace_and_heart_rate(): void
    {
        $user = $this->athlete(maxHr: 190);

        // Drei gleichmäßige Läufe: 5:30/km bei Puls 150 (79 % von 190 →
        // nach Daniels 74 % VO2max).
        foreach ([3, 6, 9] as $daysAgo) {
            $this->lauf($user, $daysAgo, 8000, 2640, $this->evenLaps(8, 330, 150), hr: 150, maxHr: 172);
        }

        $result   = app(ThresholdEstimate::class)->forUser($user);
        $expected = Vdot::fromHeartRate(1000 / 330 * 60, 150 / 190);

        $this->assertSame(['value' => 190, 'source' => 'profile', 'profile' => 190, 'measured' => 172], $result['hr_max']);
        $this->assertSame(3, $result['heart_rate']['runs']);
        $this->assertEqualsWithDelta($expected, $result['heart_rate']['vdot'], 0.01);
        $this->assertEqualsWithDelta(0.74, Vdot::fractionAtHeartRate(0.79), 0.0001);

        // Der lockere Lauf als „voll gelaufen“ gerechnet liegt darunter —
        // der Puls trägt durch Wochen ohne schnellen Lauf.
        $this->assertSame('heart_rate', $result['combined']['source']);
        $this->assertGreaterThan($result['performance']['vdot'], $result['heart_rate']['vdot']);
    }

    public function test_the_first_minutes_and_two_runs_are_not_enough(): void
    {
        $user = $this->athlete(maxHr: 190);

        // Nur zwei Läufe mit Puls: keine Aussage.
        foreach ([3, 6] as $daysAgo) {
            $this->lauf($user, $daysAgo, 8000, 2640, $this->evenLaps(8, 330, 150), hr: 150);
        }
        $this->assertNull(app(ThresholdEstimate::class)->forUser($user)['heart_rate']);

        // Ein dritter Lauf, der nach zehn Minuten endet: die ersten acht
        // Minuten zählen nicht, der Rest ist zu kurz.
        $this->lauf($user, 1, 2000, 660, $this->evenLaps(2, 330, 150), hr: 150);
        $this->assertNull(app(ThresholdEstimate::class)->forUser($user)['heart_rate']);
    }

    public function test_a_higher_measured_peak_replaces_the_formula_for_the_maximum(): void
    {
        $user = $this->athlete(maxHr: 180);

        // Zweimal über 190 gemessen: der zweithöchste Wert gilt.
        $this->lauf($user, 20, 5000, 1500, null, hr: 170, maxHr: 196);
        $this->lauf($user, 30, 5000, 1500, null, hr: 170, maxHr: 192);

        $this->assertSame(['value' => 192, 'source' => 'measured', 'profile' => 180, 'measured' => 192], app(ThresholdEstimate::class)->forUser($user)['hr_max']);
    }

    public function test_trail_runs_and_old_runs_do_not_count(): void
    {
        $user = $this->athlete();

        $this->lauf($user, 5, 10000, 2400, type: 'TrailRun');
        $this->lauf($user, ThresholdEstimate::WINDOW_DAYS + 3, 10000, 2400);

        $result = app(ThresholdEstimate::class)->forUser($user);

        $this->assertSame(0, $result['runs']);
        $this->assertNull($result['performance']);
        $this->assertNull($result['combined']);
    }

    public function test_the_same_runs_always_give_the_same_value(): void
    {
        $user = $this->athlete(maxHr: 188);
        foreach ([2, 5, 8, 12] as $daysAgo) {
            $this->lauf($user, $daysAgo, 8000, 2600 + $daysAgo * 10, $this->evenLaps(8, 325 + $daysAgo, 148), hr: 148);
        }

        $this->assertSame(app(ThresholdEstimate::class)->forUser($user), app(ThresholdEstimate::class)->forUser($user));
    }

    public function test_the_diagnose_report_puts_model_and_calculation_side_by_side(): void
    {
        config(['services.diagnose.token' => self::TOKEN]);

        $user = $this->athlete(maxHr: 190, name: 'Erika Muster');
        $user->runnerProfile->update([
            'threshold_speed'              => 4.4,
            'threshold_pace_calculated_at' => now()->subDays(3),
            'threshold_pace_history'       => [['date' => '01.12.2026', 'pace' => 4.4, 'confidence' => 'medium']],
        ]);

        foreach ([3, 6, 9] as $daysAgo) {
            $this->lauf($user, $daysAgo, 8000, 2640, $this->evenLaps(8, 330, 150), hr: 150);
        }

        // Ein Rennen vor vier Monaten, 10 km in 42:00.
        Event::create([
            'user_id' => $user->id, 'name' => 'Stadtlauf', 'event_date' => now()->subDays(120)->toDateString(),
            'race_distance' => '10km', 'priority' => 'A',
        ]);
        $this->lauf($user, 120, 10050, 2520);

        $response = $this->getJson('/diagnose/thresholds', ['Authorization' => 'Bearer ' . self::TOKEN])->assertOk();
        $row      = collect($response->json('rows'))->firstWhere('id', $user->id);

        $this->assertSame('Erika', $row['first_name']);
        $this->assertSame('4:24', $row['model']['pace']);
        $this->assertSame('medium', $row['model']['confidence']);
        $this->assertSame(1, $row['model']['accepted']);
        $this->assertSame(3, $row['computed']['heart_rate']['runs']);
        $this->assertMatchesRegularExpression('/^\d:\d{2}$/', $row['computed']['combined']['pace']);
        $this->assertSame('42:00', $row['races'][0]['time']);
        $this->assertStringNotContainsString('Muster', $response->getContent());
        $this->assertStringNotContainsString($user->email, $response->getContent());

        // Schattenbetrieb: der Bericht ändert nichts am Profil.
        $this->assertEqualsWithDelta(4.4, (float) $user->runnerProfile->fresh()->threshold_speed, 0.0001);

        // Rückblick: am Morgen des Rennens kennt die Rechnung das Rennen noch nicht.
        $before = $this->getJson('/diagnose/thresholds?at=' . now()->subDays(120)->toDateString(), ['Authorization' => 'Bearer ' . self::TOKEN])->assertOk();
        $this->assertNull(collect($before->json('rows'))->firstWhere('id', $user->id)['computed']['performance']);
        $this->assertSame('4:24', $row['model']['history'][0]['pace']);

        $this->getJson('/diagnose/thresholds')->assertNotFound();
    }

    private function athlete(int $maxHr = 185, string $name = 'Test Athlet'): User
    {
        $user = User::factory()->onboarded()->create(['name' => $name]);
        \App\Models\RunnerProfile::updateOrCreate(['user_id' => $user->id], ['max_heart_rate' => $maxHr, 'has_completed_setup' => true]);

        return $user->fresh();
    }

    /** @return list<array<string, int>> */
    private function evenLaps(int $count, int $seconds, int $hr): array
    {
        return array_fill(0, $count, ['distance' => 1000, 'moving_time' => $seconds, 'elapsed_time' => $seconds, 'average_heartrate' => $hr]);
    }

    private function lauf(User $user, int $daysAgo, float $meters, int $seconds, ?array $laps = null, ?int $hr = null, ?int $maxHr = null, string $type = 'Run'): Activity
    {
        return Activity::create([
            'user_id'           => $user->id,
            'strava_id'         => $this->nextId++,
            'name'              => 'Lauf',
            'type'              => $type,
            'distance'          => $meters,
            'moving_time'       => $seconds,
            'elapsed_time'      => $seconds,
            'average_speed'     => $meters / $seconds,
            'average_heartrate' => $hr,
            'max_heartrate'     => $maxHr,
            'laps'              => $laps,
            'start_date'        => now()->subDays($daysAgo)->setTime(8, 0),
        ]);
    }
}
