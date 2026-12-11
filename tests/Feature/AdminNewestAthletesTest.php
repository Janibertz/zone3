<?php

namespace Tests\Feature;

use App\Models\Invitation;
use App\Models\User;
use App\Services\WebPushService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * „Neue Athleten“ auf Heute im Admin (Jan, 11.12.2026): die letzten zehn
 * Konten mit Anmeldedatum, ohne Wartende und Admins. Und eine Anmeldung
 * über einen Einladungslink meldet sich jetzt auch per Push.
 */
class AdminNewestAthletesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-11 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_today_lists_the_ten_newest_athletes(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'name' => 'Ada Admin']);
        for ($i = 1; $i <= 12; $i++) {
            User::factory()->create(['name' => "Läufer{$i} Muster", 'created_at' => now()->subDays(13 - $i)]);
        }
        User::factory()->create(['name' => 'Wanda Wartet', 'waitlisted_at' => now(), 'created_at' => now()]);
        User::factory()->create([
            'name' => 'Nora Neu', 'signup_source' => 'instagram',
            'created_at' => now()->subHours(2), 'onboarding_completed_at' => null,
        ]);
        User::factory()->create(['name' => 'Alt Jahr', 'created_at' => '2025-12-01 10:00:00']);

        $this->actingAs($admin)->get('/admin/dashboard')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Admin/Dashboard')
                ->has('newest', 10)
                ->where('newest.0.name', 'Nora N.')
                ->where('newest.0.date', '11.12.')
                ->where('newest.0.meta', 'vor 2 Std. · Onboarding offen · instagram')
                ->where('newest.1.name', 'Läufer12 M.')
                ->where('newest.9.name', 'Läufer4 M.')
                // Wartende stehen unter „Braucht dich“, nicht hier.
                ->where('needsYou.0.title', 'Wanda W. wartet'));
    }

    public function test_an_older_signup_shows_the_year(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        User::factory()->create(['name' => 'Alt Jahr', 'created_at' => '2025-12-01 10:00:00']);

        $this->actingAs($admin)->get('/admin/dashboard')
            ->assertInertia(fn (Assert $p) => $p->where('newest.0.date', '01.12.2025'));
    }

    public function test_an_invitation_signup_tells_the_admins(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $push = $this->mock(WebPushService::class);
        $push->shouldReceive('sendToUser')->once()
            ->withArgs(fn ($to, $title, $body) => $to->is($admin) && $title === 'Neue Anmeldung' && str_contains($body, 'Neo Neuling'));

        $this->post('/register', [
            'invite' => Invitation::issue(null)->token, 'name' => 'Neo Neuling', 'email' => 'neo@example.org',
            'password' => 'secret-pass-123', 'password_confirmation' => 'secret-pass-123',
        ])->assertRedirect();
    }
}
