<?php

namespace Tests\Feature;

use App\Models\TrainingSession;
use App\Models\User;
use App\Models\WellbeingEntry;
use App\Services\Maintenance\Maintenance;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Wartung und Offline (Jan, 28.12.2026, Mockup „Zone3 Wartung und Offline“):
 * vorher ankündigen, währenddessen ein eigener Bildschirm; was ohne Netz
 * eingetragen wurde, kommt später an und streitet sich nicht still.
 */
class MaintenanceOfflineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-28 20:00:00');
        Queue::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function athlete(): User
    {
        return User::factory()->create(['onboarding_completed_at' => now(), 'ai_coach_consent_at' => now()]);
    }

    private function schedule(string $start = '2026-12-29 02:00', string $end = '2026-12-29 02:30', int $hours = 12): void
    {
        app(Maintenance::class)->schedule(['starts_at' => $start, 'ends_at' => $end, 'text' => 'Neue Datenbank.', 'banner_hours' => $hours, 'telegram' => false]);
    }

    // ── Wartung ──────────────────────────────────────────────────────────

    public function test_an_announced_maintenance_is_shared_with_its_window(): void
    {
        $this->schedule();
        $m = app(Maintenance::class)->forClient();

        $this->assertSame('soon', $m['phase']);
        $this->assertSame('heute Nacht, 02:00 bis 02:30 Uhr', $m['line']);
        $this->assertSame('Neue Datenbank.', $m['text']);
        $this->actingAs($this->athlete())->get('/dashboard')->assertOk();
    }

    public function test_the_announcement_waits_for_its_lead_time(): void
    {
        $this->schedule(hours: 3);

        $this->assertNull(app(Maintenance::class)->forClient());
    }

    public function test_during_the_window_athletes_see_the_maintenance_screen(): void
    {
        $this->schedule('2026-12-28 19:30', '2026-12-28 20:30');
        $user = $this->athlete();

        $this->actingAs($user)->get('/dashboard')
            ->assertStatus(503)->assertHeader('X-Zone3-Maintenance', '1')
            ->assertSee('Wir schrauben kurz.')->assertSee('bis ca. 20:30 Uhr');
        $this->actingAs($user)->getJson('/api/wellbeing/today')->assertStatus(503);
        $this->actingAs($user)->get('/plan', ['X-Inertia' => 'true'])
            ->assertStatus(409)->assertHeader('X-Inertia-Location');
    }

    public function test_admins_logins_and_webhooks_pass_during_maintenance(): void
    {
        app(Maintenance::class)->startNow();
        $admin = User::factory()->create(['is_admin' => true, 'onboarding_completed_at' => now()]);

        $this->get('/login')->assertOk();
        $this->getJson('/wartung/status')->assertOk()->assertJson(['active' => true]);
        $this->assertNotSame(503, $this->post('/telegram/webhook', [])->status());
        $this->actingAs($admin)->get('/dashboard')->assertOk();
    }

    public function test_a_past_window_is_simply_over(): void
    {
        $this->schedule('2026-12-28 10:00', '2026-12-28 11:00');

        $this->assertFalse(app(Maintenance::class)->isActive());
        $this->assertNull(app(Maintenance::class)->forClient());
        $this->actingAs($this->athlete())->get('/dashboard')->assertOk();
    }

    public function test_the_admin_announces_starts_and_ends_it(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'onboarding_completed_at' => now()]);
        config(['auth.admin_mfa' => false]);

        $this->actingAs($admin)->get('/admin/wartung')->assertOk();
        $this->actingAs($admin)->put('/admin/wartung', [
            'starts_at' => '2026-12-29T02:00', 'ends_at' => '2026-12-29T02:30', 'text' => null, 'banner_hours' => 12, 'telegram' => true,
        ])->assertRedirect();
        $this->assertTrue(app(Maintenance::class)->isAnnounced());

        $this->actingAs($admin)->post('/admin/wartung/start')->assertRedirect();
        $this->assertTrue(app(Maintenance::class)->isActive());

        $this->actingAs($admin)->post('/admin/wartung/ende')->assertRedirect();
        $this->assertFalse(app(Maintenance::class)->isActive());
        $this->assertNull(app(Maintenance::class)->forClient());
    }

    public function test_telegram_announces_once(): void
    {
        $this->schedule();
        app(Maintenance::class)->schedule(['starts_at' => '2026-12-29 02:00', 'ends_at' => '2026-12-29 02:30', 'text' => null, 'banner_hours' => 12, 'telegram' => true]);

        $this->artisan('maintenance:announce')->assertSuccessful();
        $this->assertSame(1, \App\Models\AdminPush::count());
        $this->artisan('maintenance:announce')->assertSuccessful();
        $this->assertSame(1, \App\Models\AdminPush::count());
    }

    // ── Offline eingetragen ──────────────────────────────────────────────

    private const FORM = ['energy_level' => 8, 'mood' => 7, 'sleep_quality' => 7, 'muscle_soreness' => 3, 'stress_level' => 4];

    public function test_a_queued_wellbeing_lands_on_the_day_it_was_recorded(): void
    {
        $user = $this->athlete();

        $this->actingAs($user)->postJson('/api/wellbeing', self::FORM + ['date' => '2026-12-27', 'recorded_at' => '2026-12-27T07:44:00+01:00'], ['X-Zone3-Queued' => '1'])
            ->assertOk()->assertJson(['plan_adjusted' => false]);

        $this->assertTrue(WellbeingEntry::where('user_id', $user->id)->whereDate('date', '2026-12-27')->exists());
        $this->assertFalse(WellbeingEntry::where('user_id', $user->id)->whereDate('date', '2026-12-28')->exists());
    }

    public function test_a_queued_wellbeing_asks_when_the_day_was_entered_elsewhere_later(): void
    {
        $user = $this->athlete();
        $this->actingAs($user)->postJson('/api/wellbeing', ['energy_level' => 6, 'mood' => 6, 'sleep_quality' => 7, 'muscle_soreness' => 4, 'stress_level' => 5])->assertOk();

        $queued = self::FORM + ['date' => '2026-12-28', 'recorded_at' => '2026-12-28T07:44:00+01:00'];
        $this->actingAs($user)->postJson('/api/wellbeing', $queued, ['X-Zone3-Queued' => '1'])
            ->assertStatus(409)->assertJsonPath('conflict.theirs.Energie', 6)->assertJsonPath('conflict.mine.Energie', 8);

        $this->actingAs($user)->postJson('/api/wellbeing', $queued + ['force' => true], ['X-Zone3-Queued' => '1'])->assertOk();
        $this->assertSame(8, WellbeingEntry::where('user_id', $user->id)->first()->energy_level);
    }

    public function test_a_wellbeing_older_than_a_week_is_refused(): void
    {
        $this->actingAs($this->athlete())->postJson('/api/wellbeing', self::FORM + ['date' => '2026-12-19'], ['X-Zone3-Queued' => '1'])
            ->assertStatus(422);
    }

    private function strength(User $user, array $attrs = []): TrainingSession
    {
        return TrainingSession::create(array_merge([
            'user_id' => $user->id, 'planned_date' => '2026-12-28', 'type' => 'strength', 'title' => 'Läuferkraft',
            'status' => 'planned', 'intensity' => 'low', 'exercises' => [['key' => 'squat', 'name' => 'Kniebeuge', 'sets' => 3, 'reps' => '10']],
        ], $attrs));
    }

    public function test_a_queued_tick_on_a_session_done_meanwhile_is_fine(): void
    {
        $user = $this->athlete();
        $s = $this->strength($user, ['status' => 'completed']);

        $this->actingAs($user)->patchJson("/training-sessions/{$s->id}/complete", [], ['X-Zone3-Queued' => '1'])->assertOk();
        $this->actingAs($user)->patchJson("/training-sessions/{$s->id}/complete")->assertStatus(422);
    }

    public function test_a_queued_strength_log_keeps_its_time(): void
    {
        $user = $this->athlete();
        $s = $this->strength($user, ['planned_date' => '2026-12-27', 'status' => 'missed']);

        $this->actingAs($user)->postJson("/training-sessions/{$s->id}/strength-log", [
            'started_at' => '2026-12-27T18:00:00+01:00', 'recorded_at' => '2026-12-27T18:24:00+01:00',
            'exercises' => [['key' => 'squat', 'sets' => [['reps' => 10], ['reps' => 10]]]],
        ], ['X-Zone3-Queued' => '1'])->assertOk();

        $s->refresh();
        $this->assertSame('completed', $s->status);
        $this->assertSame(24, $s->strength_log['minutes']);
    }

    public function test_a_strength_session_that_is_gone_can_be_kept_as_own(): void
    {
        $user = $this->athlete();

        $this->actingAs($user)->postJson('/training-sessions/offline-keep', [
            'type' => 'strength', 'title' => 'Läuferkraft', 'date' => '2026-12-26', 'minutes' => 24,
            'exercises' => [['key' => 'squat', 'name' => 'Kniebeuge', 'sets' => [['reps' => 10]]]],
        ])->assertCreated();

        $kept = TrainingSession::where('user_id', $user->id)->sole();
        $this->assertSame('completed', $kept->status);
        $this->assertNull($kept->training_plan_id);
        $this->assertNotNull($kept->pinned_at);
        $this->assertSame('2026-12-26', $kept->planned_date->toDateString());
    }
}
