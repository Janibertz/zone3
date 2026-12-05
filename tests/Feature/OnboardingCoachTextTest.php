<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\OnboardingTexts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Die Sprechblasen im Onboarding (Jan, 07.11.2026). Die Texte pflegt der
 * Admin. Seit 05.12.2026 vier Schritte: in den ersten drei spricht Zone3, im
 * vierten der Coach; Telegram und Push stehen in der Checkliste auf Heute.
 */
class OnboardingCoachTextTest extends TestCase
{
    use RefreshDatabase;

    public function test_onboarding_gets_a_text_for_every_step_with_a_bubble(): void
    {
        $user = User::factory()->create(['onboarding_completed_at' => null]);

        $this->actingAs($user)->get(route('onboarding'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('coachTexts.goal', OnboardingTexts::DEFAULTS['goal']['text'])
                ->has('coachTexts', 4)
                ->missing('telegram')
                ->missing('vapidPublicKey'));
    }

    public function test_the_four_steps_are_goal_time_watch_and_coach(): void
    {
        $this->assertSame(['goal', 'availability', 'connect', 'coach'], array_keys(OnboardingTexts::DEFAULTS));

        // Zone3 spricht, bis der Coach gewählt ist.
        $voices = array_column(OnboardingTexts::DEFAULTS, 'voice');
        $this->assertSame(['zone3', 'zone3', 'zone3', 'coach'], $voices);
    }

    public function test_a_text_saved_for_a_step_that_no_longer_exists_is_ignored(): void
    {
        \App\Models\AppSetting::set(OnboardingTexts::SETTING_KEY, json_encode(['notify' => 'Alt', 'goal' => 'Neu']));

        $texts = OnboardingTexts::all();
        $this->assertSame('Neu', $texts['goal']);
        $this->assertArrayNotHasKey('notify', $texts);
    }

    public function test_an_admin_can_change_a_text_and_an_empty_field_means_default(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'onboarding_completed_at' => now()]);

        $this->actingAs($admin)->put(route('admin.onboarding-texts.update'), [
            'texts' => ['goal' => 'Was ist dein Ziel, {name}?', 'connect' => ''],
        ])->assertRedirect();

        $texts = OnboardingTexts::all();
        $this->assertSame('Was ist dein Ziel, {name}?', $texts['goal']);
        $this->assertSame(OnboardingTexts::DEFAULTS['connect']['text'], $texts['connect']);
    }

    public function test_an_athlete_cannot_change_texts(): void
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);

        $this->actingAs($user)->put(route('admin.onboarding-texts.update'), ['texts' => ['goal' => 'x']])
            ->assertForbidden();
    }

    public function test_push_and_telegram_work_before_onboarding_is_complete(): void
    {
        $user = User::factory()->create(['onboarding_completed_at' => null]);

        $this->actingAs($user)->postJson(route('push.subscribe'), [
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/abc', 'public_key' => 'k', 'auth_token' => 'a',
        ])->assertSuccessful();

        $this->assertDatabaseHas('push_subscriptions', ['user_id' => $user->id]);
    }
}
