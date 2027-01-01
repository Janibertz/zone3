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

    /** Alle Anbieter auf diesem Server eingerichtet, Suunto öffentlich. */
    private function allProviders(): void
    {
        config([
            'services.coros.enabled' => true,
            'services.polar.client_id' => 'x', 'services.polar.client_secret' => 'x',
            'services.whoop.client_id' => 'x', 'services.whoop.client_secret' => 'x',
            'services.suunto.client_id' => 'x', 'services.suunto.client_secret' => 'x', 'services.suunto.subscription_key' => 'x', 'services.suunto.public' => true,
            'services.intervals.client_id' => 'x', 'services.intervals.client_secret' => 'x',
            'services.rouvy.client_id' => 'x', 'services.rouvy.client_secret' => 'x',
            'services.telegram.bot_token' => 'x',
        ]);
    }

    public function test_every_device_has_its_own_page_with_preview(): void
    {
        $this->allProviders();
        $user = $this->athlete(true);
        $user->forceFill(['strava_allowed' => true])->save();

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

    /** Eine Seite gibt es nur, wenn „Geräte & Apps“ den Anbieter auch zeigt. */
    public function test_a_provider_without_access_has_no_page(): void
    {
        config([
            'services.coros.enabled' => false,
            'services.polar.client_id' => null, 'services.whoop.client_id' => null,
            'services.intervals.client_id' => null, 'services.rouvy.client_id' => null,
            'services.telegram.bot_token' => null,
            'services.suunto.client_id' => 'x', 'services.suunto.client_secret' => 'x', 'services.suunto.subscription_key' => 'x', 'services.suunto.public' => false,
        ]);
        $user = $this->athlete(true);
        $user->forceFill(['strava_allowed' => false])->save();

        foreach (['coros', 'suunto', 'polar', 'whoop', 'intervals', 'rouvy', 'strava', 'telegram'] as $provider) {
            $this->actingAs($user)->get("/mehr/geraete/{$provider}")->assertNotFound();
        }
        $this->actingAs($user)->get('/mehr/geraete/garmin')->assertOk();

        // Suunto vor der Freigabe: Admins sehen es.
        $admin = $this->athlete(true);
        $admin->forceFill(['is_admin' => true])->save();
        $this->actingAs($admin)->get('/mehr/geraete/suunto')->assertOk();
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

    /** Profildaten gesichert: mit Vorschau zurück zu „Persönliche Daten“; von „Ich“ aus ohne `from`. */
    public function test_saving_personal_data_returns_to_its_page_with_preview(): void
    {
        $user = $this->athlete(true);

        $this->actingAs($user)->patch(route('profile.update'), ['name' => 'Lena Test', 'email' => $user->email])
            ->assertRedirect(route('profile.edit', ['section' => 'personal']));
    }

    /** Über „Einstellungen“ geöffnet: nach dem Sichern bleibt `from`, „Zurück“ heißt weiter „Einstellungen“. */
    public function test_saving_keeps_the_way_back_to_settings(): void
    {
        $user = $this->athlete(true);
        $from = route('profile.edit', ['section' => 'personal', 'from' => 'einstellungen']);

        $this->actingAs($user)->from($from)
            ->patch(route('profile.update'), ['name' => 'Lena Test', 'email' => $user->email])
            ->assertRedirect(route('profile.edit', ['section' => 'personal', 'from' => 'einstellungen']));

        $this->seed(\Database\Seeders\CoachSeeder::class);
        $coach = \App\Models\Coach::query()->first();
        $this->actingAs($user)->from(route('profile.edit', ['section' => 'coach', 'from' => 'einstellungen']))
            ->patch(route('profile.coach'), ['coach_id' => $coach->id])
            ->assertRedirect(route('profile.edit', ['section' => 'coach', 'from' => 'einstellungen']));

        // Ein fremder Wert kommt nicht an die Adresse.
        $this->actingAs($user)->from(route('profile.edit', ['section' => 'personal', 'from' => 'woanders']))
            ->patch(route('profile.update'), ['name' => 'Lena Test', 'email' => $user->email])
            ->assertRedirect(route('profile.edit', ['section' => 'personal']));
    }
}
