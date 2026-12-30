<?php

namespace Tests\Feature;

use App\Models\RunnerProfile;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Ride\RideLive;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Zone3 Ride, Live-Ansicht am iPhone (Jan, 24.12.2026): der Laptop meldet
 * seinen Stand, das iPhone desselben Kontos liest ihn und steuert.
 */
class RideLiveTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private TrainingSession $session;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-24 18:00:00');
        Queue::fake();

        $this->user = User::factory()->onboarded()->create(['ride_enabled' => true]);
        RunnerProfile::create(['user_id' => $this->user->id, 'threshold_speed' => 4.35, 'ftp' => 250]);
        $this->session = $this->bikeSession($this->user);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function bikeSession(User $user): TrainingSession
    {
        return TrainingSession::create([
            'user_id'      => $user->id,
            'planned_date' => '2026-12-24',
            'type'         => 'cross_training',
            'sport_type'   => 'VirtualRide',
            'title'        => 'Sweet Spot 2 × 3',
            'intensity'    => 'hard',
            'duration_min' => 11,
            'status'       => 'planned',
            'steps'        => [
                ['type' => 'warmup', 'label' => 'Einfahren', 'duration_min' => 2, 'power_low' => 0.5, 'power_high' => 0.7, 'repetitions' => null],
                ['type' => 'work', 'label' => 'Sweet Spot', 'duration_min' => 3, 'power_low' => 0.88, 'power_high' => 0.92, 'repetitions' => 2],
                ['type' => 'rest', 'label' => 'Locker', 'duration_min' => 1, 'power_low' => 0.55, 'power_high' => 0.55, 'repetitions' => 2],
                ['type' => 'cooldown', 'label' => 'Ausfahren', 'duration_min' => 1, 'power_low' => 0.6, 'power_high' => 0.45, 'repetitions' => null],
            ],
        ]);
    }

    private function beat(array $overrides = [])
    {
        return $this->actingAs($this->user)->postJson(route('ride.live.beat', $this->session->id), array_merge([
            'phase' => 'riding', 'elapsed' => 200, 'power' => 224, 'target' => 225,
            'heart_rate' => 151, 'cadence' => 90, 'bias' => 1, 'grade' => 0, 'steering' => true,
        ], $overrides));
    }

    public function test_the_phone_sees_what_the_laptop_reports(): void
    {
        $this->actingAs($this->user)->getJson(route('ride.live.state'))->assertOk()->assertJsonPath('live', null);

        $this->beat()->assertOk()->assertExactJson(['commands' => []]);

        $this->actingAs($this->user)->getJson(route('ride.live.state'))
            ->assertOk()
            ->assertJsonPath('live.phase', 'riding')
            ->assertJsonPath('live.title', 'Sweet Spot 2 × 3')
            ->assertJsonPath('live.power', 224)
            ->assertJsonPath('live.heart_rate', 151)
            ->assertJsonMissingPath('live.plan');

        // Die Seite bekommt die Abschnitte dazu.
        $this->actingAs($this->user)->get(route('ride.live'))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Ride/Live')
            ->where('live.ftp', 250)
            ->has('live.plan', 6)
            ->where('live.plan.1.label', 'Sweet Spot')
            ->where('live.plan.1.block', 1));
    }

    public function test_commands_from_the_phone_reach_the_laptop_once(): void
    {
        // Ohne laufende Fahrt nimmt der Server keinen Befehl an.
        $this->actingAs($this->user)->postJson(route('ride.live.command'), ['action' => 'harder'])->assertStatus(409);

        $this->beat();
        $this->actingAs($this->user)->postJson(route('ride.live.command'), ['action' => 'harder'])->assertOk();
        $this->actingAs($this->user)->postJson(route('ride.live.command'), ['action' => 'pause'])->assertOk();
        $this->actingAs($this->user)->postJson(route('ride.live.command'), ['action' => 'stop'])->assertStatus(422);

        $this->beat()->assertExactJson(['commands' => ['harder', 'pause']]);
        $this->beat()->assertExactJson(['commands' => []]);
    }

    public function test_the_phone_sees_pause_and_resume_as_soon_as_the_laptop_picks_them_up(): void
    {
        // 30.12.2026: nach „Weiter“ zeigte das iPhone noch eine Sekunde „Pause“,
        // und „Schwerer“ in dieser Sekunde ging verloren.
        $this->beat(['phase' => 'paused']);
        $this->actingAs($this->user)->postJson(route('ride.live.command'), ['action' => 'resume'])->assertOk();

        $this->beat(['phase' => 'paused'])->assertExactJson(['commands' => ['resume']]);
        $this->actingAs($this->user)->getJson(route('ride.live.state'))->assertJsonPath('live.phase', 'riding');

        $this->actingAs($this->user)->postJson(route('ride.live.command'), ['action' => 'pause'])->assertOk();
        $this->beat()->assertExactJson(['commands' => ['pause']]);
        $this->actingAs($this->user)->getJson(route('ride.live.state'))->assertJsonPath('live.phase', 'paused');
    }

    public function test_the_state_fades_when_the_laptop_goes_quiet(): void
    {
        $this->beat();
        Carbon::setTestNow(now()->addSeconds(RideLive::TTL + 1));

        $this->assertNull(RideLive::state($this->user));
    }

    public function test_only_the_riders_own_account_with_the_switch(): void
    {
        $other = User::factory()->onboarded()->create(['ride_enabled' => true]);
        $this->beat();

        // Ein anderes Konto sieht nichts, steuert nichts und meldet nichts für diese Einheit.
        $this->actingAs($other)->getJson(route('ride.live.state'))->assertJsonPath('live', null);
        $this->actingAs($other)->postJson(route('ride.live.command'), ['action' => 'pause'])->assertStatus(409);
        $this->actingAs($other)->postJson(route('ride.live.beat', $this->session->id), ['phase' => 'riding', 'elapsed' => 1, 'power' => 1, 'target' => 1])->assertForbidden();

        // Ohne Schalter gibt es die Live-Ansicht nicht.
        $this->user->update(['ride_enabled' => false]);
        $this->actingAs($this->user)->get(route('ride.live'))->assertNotFound();
        $this->actingAs($this->user)->getJson(route('ride.live.state'))->assertNotFound();
        $this->beat()->assertNotFound();
    }

    public function test_after_the_ride_the_phone_shows_the_result(): void
    {
        $this->beat();

        $samples = [];
        foreach ([[120, 150], [180, 225], [60, 138], [180, 225], [60, 138], [60, 130]] as [$seconds, $watts]) {
            for ($i = 0; $i < $seconds; $i++) {
                $samples[] = [count($samples), $watts, 150, 90, 8.5];
            }
        }
        $laps = [];
        $from = 0;
        foreach ([120, 180, 60, 180, 60, 60] as $i => $seconds) {
            $laps[] = ['i' => $i, 'from' => $from, 'to' => $from + $seconds];
            $from += $seconds;
        }

        $this->actingAs($this->user)->postJson(route('ride.finish', $this->session->id), [
            'started_at' => now()->subMinutes(11)->getTimestamp(), 'device' => 'Direto XR', 'samples' => $samples, 'laps' => $laps,
        ])->assertOk();

        // Eine verspätete Meldung des Laptops überschreibt die Auswertung nicht.
        $this->beat()->assertExactJson(['commands' => []]);

        $this->actingAs($this->user)->getJson(route('ride.live.state'))
            ->assertJsonPath('live.phase', 'done')
            ->assertJsonPath('live.result.seconds', 660)
            ->assertJsonPath('live.result.cadence', 90)
            ->assertJsonCount(2, 'live.result.blocks')
            ->assertJsonPath('live.result.blocks.0.watts', 225);
        $this->assertNotNull(RideLive::state($this->user)['result']['fit_url']);

        // „Zur Aktivität“ räumt die Auswertung weg; eine laufende Fahrt ließe sich so nicht wegräumen.
        $this->actingAs($this->user)->postJson(route('ride.live.clear'))->assertOk();
        $this->assertNull(RideLive::state($this->user));

        $this->beat();
        $this->actingAs($this->user)->postJson(route('ride.live.clear'))->assertOk();
        $this->assertSame('riding', RideLive::state($this->user)['phase']);
    }
}
