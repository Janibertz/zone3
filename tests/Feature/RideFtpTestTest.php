<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\RunnerProfile;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Ride\FtpTest;
use App\Services\Ride\RideExecution;
use App\Services\Ride\RidePlan;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * FTP-Test in Zone3 Ride (Jan, 24.12.2026): Rampentest und 20-Minuten-Test,
 * auch ohne FTP im Profil; das Ergebnis ist ein Vorschlag.
 */
class RideFtpTestTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-24 11:00:00');
        Queue::fake();

        $this->user = User::factory()->onboarded()->create(['ride_enabled' => true]);
        RunnerProfile::create(['user_id' => $this->user->id, 'threshold_speed' => 4.35, 'ftp' => null]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function start(string $kind): TrainingSession
    {
        $this->actingAs($this->user)->post(route('ride.ftp-test'), ['kind' => $kind])->assertRedirect();

        return TrainingSession::where('user_id', $this->user->id)->where('workout_variant', $kind)->sole();
    }

    /**
     * Eine Fahrt über die Zeitachse: `$power(seg)` gibt Watt je Abschnitt,
     * `$stopAfter` bricht den Test nach so vielen Testabschnitten ab (dann
     * folgt gleich das Ausfahren, wie in der Fahrseite).
     */
    private function ride(TrainingSession $session, callable $power, ?int $stopAfter = null): array
    {
        $ftp      = RidePlan::reference($this->user->fresh(), $session);
        $segments = RidePlan::segments($session, $ftp, RidePlan::ftp($this->user->fresh()) !== null);
        $samples  = [];
        $laps     = [];
        $t        = 0;
        $tests    = 0;

        foreach ($segments as $seg) {
            if ($seg['test'] && $stopAfter !== null && $tests >= $stopAfter) {
                continue;
            }
            $tests += $seg['test'] ? 1 : 0;
            $from   = $t;
            for ($s = 0; $s < $seg['seconds']; $s++, $t++) {
                $samples[] = [$t, $power($seg, $ftp), 150, 88, 8.0];
            }
            $laps[] = ['i' => $seg['i'], 'from' => $from, 'to' => $t];
        }

        return [
            'started_at' => Carbon::parse('2026-12-24 10:00:00')->getTimestamp(),
            'device'     => 'DIRETO XR 1234',
            'samples'    => $samples,
            'laps'       => $laps,
        ];
    }

    public function test_the_button_needs_the_ride_switch(): void
    {
        $other = User::factory()->onboarded()->create();

        $this->actingAs($other)->post(route('ride.ftp-test'), ['kind' => FtpTest::RAMP])->assertNotFound();
        $this->actingAs($this->user)->post(route('ride.ftp-test'), ['kind' => 'irgendwas'])->assertSessionHasErrors('kind');
        $this->assertSame(0, TrainingSession::count());
    }

    public function test_starting_twice_is_one_session_for_today(): void
    {
        $a = $this->start(FtpTest::RAMP);
        $this->actingAs($this->user)->post(route('ride.ftp-test'), ['kind' => FtpTest::RAMP])->assertRedirect(route('ride.show', $a->id));

        $this->assertSame(1, TrainingSession::count());
        $this->assertSame('2026-12-24', $a->planned_date->toDateString());
        $this->assertNotNull($a->pinned_at);
        $this->assertTrue($a->hasBikeSteps());
    }

    public function test_the_ramp_rides_fixed_watts_without_an_ftp(): void
    {
        $session = $this->start(FtpTest::RAMP);

        $this->actingAs($this->user)->get(route('ride.show', $session->id))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('refusal', null)
                ->where('ftp', FtpTest::REFERENCE_FTP)
                ->where('ftpKnown', false)
                ->where('test.kind', 'ramp')
                ->where('session.if', null)
                ->has('segments', 28)
                ->where('segments.1.label', 'Stufe 100 W')
                ->where('segments.1.fixed', true)
                ->where('segments.1.test', 'ramp')
                ->where('segments.0.test', null));

        // Dieselben Watt, egal mit welcher FTP gerechnet wird.
        foreach ([200, 250] as $ftp) {
            $segments = FtpTest::rampSegments(FtpTest::RAMP, $ftp);
            $this->assertSame(100, (int) round($segments[1]['from'] * $ftp));
            $this->assertSame(120, (int) round($segments[2]['from'] * $ftp));
            $this->assertSame(600, (int) round($segments[26]['from'] * $ftp));
            $this->assertSame(80, (int) round($segments[27]['from'] * $ftp));
        }

        $lite = FtpTest::rampSegments(FtpTest::RAMP_LITE, 200);
        $this->assertSame(60, (int) round($lite[1]['from'] * 200));
        $this->assertSame(70, (int) round($lite[2]['from'] * 200));
    }

    public function test_the_ramp_result_is_75_percent_of_the_best_minute(): void
    {
        $session = $this->start(FtpTest::RAMP);
        // Zwölf Stufen gefahren: 100 … 320 W, die letzte ganz.
        $ride = $this->ride($session, fn ($seg, $ftp) => (int) round($seg['from'] * $ftp), stopAfter: 12);

        $response = $this->actingAs($this->user)->postJson(route('ride.finish', $session->id), $ride)->assertOk();

        $response->assertJsonPath('ftp_test.ftp', 240)       // 320 × 0,75
            ->assertJsonPath('ftp_test.kind', 'ramp')
            ->assertJsonPath('execution', null);
        $this->assertSame(240, (int) Activity::sole()->ride_test_ftp);
        $this->assertSame('completed', $session->fresh()->status);

        // Vorschlag, nicht automatisch.
        $this->assertNull($this->user->runnerProfile->fresh()->ftp);
        $this->assertNull(app(RideExecution::class)->compare(Activity::sole()));
    }

    public function test_a_ramp_cut_in_the_last_minute_counts_the_best_sixty_seconds(): void
    {
        $session = $this->start(FtpTest::RAMP);
        $ride    = $this->ride($session, fn ($seg, $ftp) => (int) round($seg['from'] * $ftp), stopAfter: 12);

        // Die letzte Stufe (320 W) nur 30 s: beste Minute = 30 s bei 300 + 30 s bei 320.
        $last = null;
        foreach ($ride['laps'] as $k => $lap) {
            if ($lap['i'] === 12) {
                $last = $k;
            }
        }
        $cut = $ride['laps'][$last]['from'] + 30;
        $ride['samples'] = array_values(array_filter($ride['samples'], fn ($p) => $p[0] < $cut || $p[0] >= $ride['laps'][$last]['to']));
        $ride['laps'][$last]['to'] = $cut;

        $this->actingAs($this->user)->postJson(route('ride.finish', $session->id), $ride)->assertOk()
            ->assertJsonPath('ftp_test.ftp', 233); // 310 × 0,75 = 232,5
    }

    public function test_a_ramp_that_is_too_short_has_no_result(): void
    {
        $session = $this->start(FtpTest::RAMP);
        $ride    = $this->ride($session, fn ($seg, $ftp) => (int) round($seg['from'] * $ftp), stopAfter: 2);

        $this->actingAs($this->user)->postJson(route('ride.finish', $session->id), $ride)->assertOk()
            ->assertJsonPath('ftp_test.ftp', null);
        $this->assertNull(Activity::sole()->ride_test_ftp);

        $this->actingAs($this->user)->postJson(route('ride.ftp.accept', $session->id))->assertStatus(422);
    }

    public function test_the_twenty_minute_block_is_free_and_gives_95_percent(): void
    {
        $this->user->runnerProfile->update(['ftp' => 250]);
        $session = $this->start(FtpTest::TWENTY);

        $segments = RidePlan::segments($session, 250, true);
        $this->assertSame([false, false, false, true, false], array_column($segments, 'free'));
        $this->assertSame('twenty', $segments[3]['test']);

        $ride = $this->ride($session, fn ($seg, $ftp) => $seg['test'] ? 280 : (int) round(($seg['from'] + $seg['to']) / 2 * $ftp));

        $this->actingAs($this->user->fresh())->postJson(route('ride.finish', $session->id), $ride)->assertOk()
            ->assertJsonPath('ftp_test.ftp', 266)       // 280 × 0,95
            ->assertJsonPath('ftp_test.old', 250);
    }

    public function test_without_an_ftp_the_whole_twenty_minute_test_is_free(): void
    {
        $session = $this->start(FtpTest::TWENTY);

        $this->actingAs($this->user)->get(route('ride.show', $session->id))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('refusal', null)
                ->where('ftpKnown', false)
                ->where('segments', fn ($s) => collect($s)->every(fn ($x) => $x['free'] === true)));
    }

    public function test_a_broken_off_twenty_minute_test_has_no_result(): void
    {
        $this->user->runnerProfile->update(['ftp' => 250]);
        $session = $this->start(FtpTest::TWENTY);
        $ride    = $this->ride($session, fn ($seg) => 280);

        // Der Testblock endet nach zehn Minuten.
        $lap = $ride['laps'][3];
        $cut = $lap['from'] + 600;
        $ride['samples'] = array_values(array_filter($ride['samples'], fn ($p) => $p[0] < $cut || $p[0] >= $lap['to']));
        $ride['laps'][3]['to'] = $cut;

        $this->actingAs($this->user->fresh())->postJson(route('ride.finish', $session->id), $ride)->assertOk()
            ->assertJsonPath('ftp_test.ftp', null);
    }

    public function test_accepting_writes_the_ftp_from_the_ride_and_refreshes_planned_rides(): void
    {
        $session = $this->start(FtpTest::RAMP);
        $this->actingAs($this->user)->postJson(route('ride.finish', $session->id), $this->ride($session, fn ($seg, $ftp) => (int) round($seg['from'] * $ftp), stopAfter: 12))->assertOk();

        $planned = TrainingSession::create([
            'user_id' => $this->user->id, 'planned_date' => '2026-12-26', 'type' => 'cross_training', 'sport_type' => 'VirtualRide',
            'title' => 'Rad locker', 'intensity' => 'low', 'status' => 'planned', 'duration_min' => 45,
            'steps' => [['type' => 'work', 'label' => 'Locker', 'duration_min' => 45, 'power_low' => 0.6, 'power_high' => 0.7, 'repetitions' => null, 'watts' => null]],
        ]);

        // Ein mitgeschickter Wert zählt nicht.
        $this->actingAs($this->user)->postJson(route('ride.ftp.accept', $session->id), ['ftp' => 400])->assertOk()->assertJsonPath('ftp', 240);

        $this->assertSame(240, $this->user->runnerProfile->fresh()->ftp);
        $this->assertSame('144–168 W', $planned->fresh()->steps[0]['watts']);
    }

    public function test_someone_else_cannot_accept_my_result(): void
    {
        $session = $this->start(FtpTest::RAMP);
        $other   = User::factory()->onboarded()->create(['ride_enabled' => true]);

        $this->actingAs($other)->postJson(route('ride.ftp.accept', $session->id))->assertForbidden();
    }

    public function test_a_free_block_of_a_workout_is_not_scored(): void
    {
        $this->user->runnerProfile->update(['ftp' => 250]);
        $session = TrainingSession::create([
            'user_id' => $this->user->id, 'planned_date' => '2026-12-24', 'type' => 'cross_training', 'sport_type' => 'VirtualRide',
            'title' => 'Sprints', 'intensity' => 'high', 'status' => 'planned', 'duration_min' => 6,
            'steps' => [
                ['type' => 'warmup', 'label' => 'Einfahren', 'duration_min' => 2, 'power_low' => 0.5, 'power_high' => 0.7, 'repetitions' => null],
                ['type' => 'work', 'label' => 'Sprint', 'duration_min' => 0.5, 'power_low' => 1.7, 'power_high' => 2.0, 'repetitions' => 2, 'free' => true],
                ['type' => 'rest', 'label' => 'Locker', 'duration_min' => 1.5, 'power_low' => 0.5, 'power_high' => 0.55, 'repetitions' => 2],
            ],
        ]);

        $segments = RidePlan::segments($session);
        $this->assertSame([false, true, false, true, false], array_column($segments, 'free'));

        // Im Sprint nur 300 W statt 460: frei gefahren, kostet nichts.
        $ride = $this->ride($session, fn ($seg, $ftp) => $seg['free'] ? 300 : (int) round(($seg['from'] + $seg['to']) / 2 * $ftp));
        $this->actingAs($this->user->fresh())->postJson(route('ride.finish', $session->id), $ride)->assertOk()
            ->assertJsonPath('execution.score', 100);
    }

    public function test_the_activity_page_draws_watts_and_cadence_with_the_ramp_as_target(): void
    {
        $session = $this->start(FtpTest::RAMP);
        $this->actingAs($this->user)->postJson(route('ride.finish', $session->id), $this->ride($session, fn ($seg, $ftp) => (int) round($seg['from'] * $ftp), stopAfter: 12))->assertOk();

        $this->actingAs($this->user)->get(route('activities.show', Activity::sole()->id))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('chart.w')
                ->has('chart.cad')
                ->has('chart.hr')
                ->missing('chart.pace')
                ->where('chart.w', fn ($w) => max(collect($w)->filter()->all()) === 320)
                // Einfahren, zwölf Stufen, Ausfahren.
                ->has('powerWindows', 14)
                ->where('powerWindows.1.range', [97, 103]));
    }

    public function test_the_message_after_a_test_names_the_result_without_a_model(): void
    {
        \Illuminate\Support\Facades\Http::fake();
        $session = $this->start(FtpTest::RAMP);
        $this->actingAs($this->user)->postJson(route('ride.finish', $session->id), $this->ride($session, fn ($seg, $ftp) => (int) round($seg['from'] * $ftp), stopAfter: 12))->assertOk();

        (new \App\Jobs\GenerateSessionReviewJob($session->id))->handle(
            app(\App\Services\AI\SessionContentService::class),
            app(\App\Services\WeatherService::class),
            app(\App\Services\TrainingLoadService::class),
        );

        $this->assertStringContainsString('240 Watt', $session->fresh()->coach_review);
        $this->assertStringContainsString('Ich → Rad', $session->fresh()->coach_review);
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }
}
