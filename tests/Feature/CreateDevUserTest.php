<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Hash;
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

    /**
     * Jan, 01.01.2027: „Bitte kein neues Passwort, sondern nur das Konto auf
     * default Einstellungen setzen und pw behalten.“ Ohne `--password` gilt
     * nach `--reset` das alte Passwort weiter, und es wird keins ausgegeben.
     */
    public function test_reset_keeps_the_password(): void
    {
        $this->artisan('dev:create', ['--password' => 'geheim-geheim-1'])->assertSuccessful();
        $old = User::where('email', 'dev@zone3.run')->first();
        $old->forceFill(['onboarding_completed_at' => now()])->save();

        $this->artisan('dev:create', ['--reset' => true])
            ->expectsOutput('Passwort bleibt wie bisher.')
            ->doesntExpectOutputToContain('Passwort: ')
            ->assertSuccessful();

        $new = User::where('email', 'dev@zone3.run')->first();
        $this->assertNotSame($old->id, $new->id);
        $this->assertNull($new->onboarding_completed_at);
        $this->assertTrue(Hash::check('geheim-geheim-1', $new->password));

        $this->post('/login', ['email' => 'dev@zone3.run', 'password' => 'geheim-geheim-1']);
        $this->assertAuthenticatedAs($new);
    }

    public function test_reset_with_a_password_sets_the_new_one(): void
    {
        $this->artisan('dev:create', ['--password' => 'geheim-geheim-1'])->assertSuccessful();
        $this->artisan('dev:create', ['--reset' => true, '--password' => 'neu-neu-neu-2'])
            ->expectsOutput('Passwort: neu-neu-neu-2')
            ->assertSuccessful();

        $new = User::where('email', 'dev@zone3.run')->first();
        $this->assertTrue(Hash::check('neu-neu-neu-2', $new->password));
        $this->assertFalse(Hash::check('geheim-geheim-1', $new->password));
    }

    public function test_it_only_ever_touches_the_dev_address(): void
    {
        $athlete = User::factory()->create(['email' => 'laeufer@example.org']);
        User::factory()->create(['email' => 'demo@zone3.run']);

        // Keine Adresse als Argument: ein Tippfehler kann kein echtes Konto treffen.
        $this->expectException(\Symfony\Component\Console\Exception\InvalidArgumentException::class);
        try {
            $this->artisan('dev:create', ['email' => 'laeufer@example.org', '--reset' => true]);
        } finally {
            $this->assertTrue(User::whereKey($athlete->id)->exists());
            $this->assertTrue(User::where('email', 'demo@zone3.run')->exists());
        }
    }

    public function test_an_admin_on_the_dev_address_is_left_alone(): void
    {
        User::factory()->create(['email' => 'dev@zone3.run', 'is_admin' => true]);
        $this->artisan('dev:create', ['--reset' => true])->assertFailed();
        $this->assertTrue(User::where('email', 'dev@zone3.run')->where('is_admin', true)->exists());
    }

    public function test_reset_signs_out_at_every_provider_first(): void
    {
        $this->artisan('dev:create')->assertSuccessful();
        $old = User::where('email', 'dev@zone3.run')->first();

        $services = \Mockery::mock(\App\Services\Account\ConnectedServices::class);
        $services->shouldReceive('disconnectAll')->once()->withArgs(fn ($u) => $u->id === $old->id);
        $this->app->instance(\App\Services\Account\ConnectedServices::class, $services);

        $this->artisan('dev:create', ['--reset' => true])->assertSuccessful();
    }

    public function test_reset_removes_the_profile_picture(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $this->artisan('dev:create')->assertSuccessful();
        \Illuminate\Support\Facades\Storage::disk('public')->put('avatars/dev.jpg', 'x');
        User::where('email', 'dev@zone3.run')->update(['avatar' => 'avatars/dev.jpg']);

        $this->artisan('dev:create', ['--reset' => true])->assertSuccessful();

        \Illuminate\Support\Facades\Storage::disk('public')->assertMissing('avatars/dev.jpg');
    }

    public function test_the_watch_sync_is_off(): void
    {
        $this->artisan('dev:create')->assertSuccessful();
        $this->assertFalse((bool) User::where('email', 'dev@zone3.run')->value('apple_watch_sync'));
    }

    public function test_no_mail_goes_to_the_dev_address(): void
    {
        $this->assertTrue(SuppressedRecipients::blocks('dev@zone3.run'));
    }
}
