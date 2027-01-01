<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Navigation, Teil 2 (01.01.2027, nur in der Vorschau): jedes Gerät hat
 * eine eigene Seite unter „Ich → Geräte & Apps“, Telegram und Kalender-Abo
 * ebenso, und die Profil-Übersicht gibt es nicht mehr. Ohne Vorschau bleibt
 * alles, wie es war.
 */
class NavigationPartTwoTest extends TestCase
{
    use RefreshDatabase;

    private function athlete(bool $preview): User
    {
        return User::factory()->onboarded()->create(['preview_enabled' => $preview]);
    }

    public function test_every_device_has_its_own_page_with_preview(): void
    {
        $user = $this->athlete(true);

        foreach (['garmin', 'coros', 'suunto', 'polar', 'whoop', 'intervals', 'rouvy', 'apple', 'health-connect', 'strava'] as $provider) {
            $this->actingAs($user)->get("/mehr/geraete/{$provider}")
                ->assertOk()
                ->assertInertia(fn ($page) => $page
                    ->component('More/Device')
                    ->where('provider', $provider)
                    ->has('garminOfficial')
                    ->has('activitySource'));
        }

        $this->actingAs($user)->get('/mehr/geraete/telegram')->assertInertia(fn ($page) => $page->component('More/DeviceTelegram')->has('telegram'));
        $this->actingAs($user)->get('/mehr/geraete/kalender')->assertInertia(fn ($page) => $page->component('More/DeviceCalendar')->has('calendarFeed'));
        $this->actingAs($user)->get('/mehr/geraete/fit')->assertInertia(fn ($page) => $page->component('More/DeviceFit'));
        $this->actingAs($user)->get('/mehr/geraete/unbekannt')->assertNotFound();
    }

    public function test_without_preview_there_are_no_device_pages(): void
    {
        $user = $this->athlete(false);

        $this->actingAs($user)->get('/mehr/geraete/garmin')->assertNotFound();
        $this->actingAs($user)->get('/mehr/geraete/telegram')->assertNotFound();
        $this->actingAs($user)->get('/mehr/geraete')->assertOk();
    }

    public function test_profile_overview_and_connections_redirect_with_preview(): void
    {
        $user = $this->athlete(true);

        $this->actingAs($user)->get('/profile')->assertRedirect(route('more.settings'));
        $this->actingAs($user)->get('/profile?section=connections')->assertRedirect(route('more.devices'));
        // Die übrigen Abschnitte bleiben Seiten, jetzt mit dem Namen der Zeile.
        $this->actingAs($user)->get('/profile?section=notifications')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Profile/Edit'));
        $this->actingAs($user)->get('/profile?section=personal')->assertOk();
    }

    public function test_without_preview_the_profile_stays(): void
    {
        $user = $this->athlete(false);

        $this->actingAs($user)->get('/profile')->assertOk()->assertInertia(fn ($page) => $page->component('Profile/Edit'));
        $this->actingAs($user)->get('/profile?section=connections')->assertOk();
    }

    /** Nach dem Verbinden landet man auf der Seite des Geräts, mit der Rückmeldung. */
    public function test_a_provider_callback_lands_on_its_device_page_with_the_flash(): void
    {
        $user = $this->athlete(true);
        $status = ['type' => 'success', 'message' => 'Garmin getrennt.'];

        $this->actingAs($user)->withSession(['garmin_status' => $status])
            ->get('/profile')
            ->assertRedirect(route('more.device', 'garmin'));

        // Die Rückmeldung überlebt die Weiterleitung.
        $this->actingAs($user)->get('/mehr/geraete/garmin')
            ->assertInertia(fn ($page) => $page->where('garminOfficial.status.message', 'Garmin getrennt.'));
    }

    public function test_garmin_disconnect_ends_on_the_device_page_with_preview(): void
    {
        $user = $this->athlete(true);

        $this->actingAs($user)->delete(route('garmin.connection.destroy'))
            ->assertRedirect();
        $this->followingRedirects()->actingAs($user)->delete(route('garmin.connection.destroy'))
            ->assertInertia(fn ($page) => $page->component('More/Device')->where('provider', 'garmin'));
    }

    public function test_without_preview_a_callback_flash_stays_on_the_profile(): void
    {
        $user = $this->athlete(false);

        $this->actingAs($user)->withSession(['garmin_status' => ['type' => 'success', 'message' => 'ok']])
            ->get('/profile')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Profile/Edit')->where('garminOfficial.status.message', 'ok'));
    }

    /** Profildaten gesichert: mit Vorschau zurück zu „Persönliche Daten“, nicht zu Einstellungen. */
    public function test_saving_personal_data_returns_to_its_page_with_preview(): void
    {
        $user = $this->athlete(true);

        $this->actingAs($user)->patch(route('profile.update'), ['name' => 'Lena Test', 'email' => $user->email])
            ->assertRedirect(route('profile.edit', ['section' => 'personal']));
    }
}
