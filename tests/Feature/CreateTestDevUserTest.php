<?php

namespace Tests\Feature;

use App\Console\Commands\CreateTestDevUser;
use App\Models\Activity;
use App\Models\TrainingSession;
use App\Models\User;
use Database\Seeders\CoachSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Das Konto der Browser-Tests (tests/e2e) — getrennt vom Demo-Konto für Apple. */
class CreateTestDevUserTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_the_test_account_with_plan_runs_and_a_coach_message(): void
    {
        $this->seed(CoachSeeder::class);

        $this->artisan('testdev:create')->assertSuccessful();
        // Ein zweiter Lauf setzt es neu auf, statt abzubrechen.
        $this->artisan('testdev:create')->assertSuccessful();

        $user = User::where('email', CreateTestDevUser::EMAIL)->sole();
        $this->assertSame('Testdev Läufer', $user->name);
        $this->assertNotNull($user->ai_coach_consent_at);
        $this->assertSame('Testdev-Halbmarathon', $user->events()->sole()->name);
        $this->assertSame(16, TrainingSession::where('user_id', $user->id)->count());
        $this->assertSame(3, Activity::where('user_id', $user->id)->runs()->count());
        $this->assertSame(2, Activity::where('user_id', $user->id)->where('type', 'Walk')->count());
        $this->assertSame(1, \App\Models\CoachMessage::where('user_id', $user->id)->count());
        $this->assertFalse(User::where('email', 'demo@zone3.run')->exists());
    }

    public function test_it_adds_an_account_that_has_the_onboarding_ahead(): void
    {
        $this->seed(CoachSeeder::class);

        $this->artisan('testdev:create')->assertSuccessful();

        $new = User::where('email', CreateTestDevUser::NEW_EMAIL)->sole();
        $this->assertNull($new->onboarding_completed_at);
        $this->assertNull($new->first_plan_at);
        $this->assertNull($new->waitlisted_at);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check(CreateTestDevUser::NEW_PASSWORD, $new->password));

        // Was ein Testlauf hinterlässt, ist beim nächsten wieder weg.
        $new->forceFill(['onboarding_completed_at' => now(), 'first_plan_at' => now()])->save();
        \App\Models\Event::create([
            'user_id' => $new->id, 'name' => 'Rest vom letzten Lauf', 'event_date' => now()->addMonths(3)->toDateString(),
            'race_distance' => '10km', 'priority' => 'A',
        ]);

        $this->artisan('testdev:create')->assertSuccessful();

        $new = User::where('email', CreateTestDevUser::NEW_EMAIL)->sole();
        $this->assertNull($new->onboarding_completed_at);
        $this->assertNull($new->first_plan_at);
        $this->assertSame(0, $new->events()->count());
        $this->assertSame(0, \App\Models\AccountDeletion::count());
    }

    /** Onboarding mit einer Frage je Seite steht nur in der Vorschau: ein zweites leeres Konto, mit Vorschau. */
    public function test_it_adds_an_empty_account_with_preview_for_the_new_onboarding(): void
    {
        $this->seed(CoachSeeder::class);

        $this->artisan('testdev:create')->assertSuccessful();

        $preview = User::where('email', CreateTestDevUser::NEW_PREVIEW_EMAIL)->sole();
        $this->assertTrue($preview->seesPreview());
        $this->assertNull($preview->onboarding_completed_at);
        $this->assertNull($preview->first_plan_at);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check(CreateTestDevUser::NEW_PREVIEW_PASSWORD, $preview->password));
        $this->assertFalse(User::where('email', CreateTestDevUser::NEW_EMAIL)->sole()->seesPreview());
    }

    public function test_it_refuses_to_run_in_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->artisan('testdev:create')->assertFailed();
        $this->assertFalse(User::where('email', CreateTestDevUser::EMAIL)->exists());
    }
}
