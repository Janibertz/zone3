<?php

namespace Tests\Feature;

use App\Models\AccountDeletion;
use App\Models\Event;
use App\Models\User;
use App\Models\WellbeingEntry;
use App\Services\Mail\SuppressedRecipients;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Jan, 01.01.2027: ein eigenes Konto zum Ausprobieren, damit sein echtes
 * Trainingskonto nicht für Vorschau-Tests herhalten muss.
 */
class CreateDevUserTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_a_fresh_account_with_preview(): void
    {
        $this->artisan('dev:create', ['--password' => 'geheim-geheim-1'])->assertSuccessful();

        $user = User::where('email', 'dev@zone3.run')->firstOrFail();
        $this->assertTrue((bool) $user->preview_enabled);
        $this->assertTrue($user->seesPreview());
        $this->assertNull($user->onboarding_completed_at);
        $this->assertNull($user->waitlisted_at);
        $this->assertNull($user->coach_id);
        $this->assertFalse((bool) $user->is_admin);

        $this->post('/login', ['email' => 'dev@zone3.run', 'password' => 'geheim-geheim-1']);
        $this->assertAuthenticatedAs($user);
    }

    public function test_a_second_run_needs_reset(): void
    {
        $this->artisan('dev:create')->assertSuccessful();
        $this->artisan('dev:create')->assertFailed();
    }

    public function test_reset_starts_over_without_a_deletion_entry(): void
    {
        $this->artisan('dev:create')->assertSuccessful();
        $old = User::where('email', 'dev@zone3.run')->first();
        $old->forceFill(['onboarding_completed_at' => now()])->save();
        Event::create(['user_id' => $old->id, 'name' => 'Testrennen', 'event_date' => today()->addWeeks(10)->toDateString(), 'race_distance' => '10km']);
        WellbeingEntry::create(['user_id' => $old->id, 'date' => today(), 'energy_level' => 5, 'sleep_quality' => 5, 'muscle_soreness' => 5, 'stress_level' => 5, 'mood' => 5]);

        $this->artisan('dev:create', ['--reset' => true])->assertSuccessful();

        $new = User::where('email', 'dev@zone3.run')->first();
        $this->assertNotSame($old->id, $new->id);
        $this->assertNull($new->onboarding_completed_at);
        $this->assertSame(0, Event::where('user_id', $old->id)->count());
        $this->assertSame(0, WellbeingEntry::where('user_id', $old->id)->count());
        $this->assertSame(0, AccountDeletion::count());
    }

    public function test_it_never_touches_an_admin_or_the_demo_account(): void
    {
        User::factory()->create(['email' => 'chef@zone3.run', 'is_admin' => true]);
        $this->artisan('dev:create', ['email' => 'chef@zone3.run', '--reset' => true])->assertFailed();
        $this->assertTrue(User::where('email', 'chef@zone3.run')->exists());

        User::factory()->create(['email' => 'demo@zone3.run']);
        $this->artisan('dev:create', ['email' => 'demo@zone3.run', '--reset' => true])->assertFailed();
        $this->assertTrue(User::where('email', 'demo@zone3.run')->exists());
    }

    public function test_no_mail_goes_to_the_dev_address(): void
    {
        $this->assertTrue(SuppressedRecipients::blocks('dev@zone3.run'));
    }
}
