<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppSiteAssociationTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_the_callbacks_and_the_mail_link_open_the_app(): void
    {
        config(['services.apns.team_id' => 'Y7NR92XBVK', 'services.apns.bundle_id' => 'run.zone3.app']);

        $response = $this->get('/.well-known/apple-app-site-association');

        $response->assertOk();
        $this->assertStringStartsWith('application/json', $response->headers->get('Content-Type'));

        $details = $response->json('applinks.details.0');
        $this->assertSame(['Y7NR92XBVK.run.zone3.app'], $details['appIDs']);
        $this->assertSame(
            ['/garmin/callback*', '/coros/callback*', '/polar/callback*', '/whoop/callback*', '/suunto/callback*', '/intervals/callback*', '/rouvy/callback*', '/strava/callback*', '/login/link/*', '/tagesform', '/freunde/hinzufuegen/*', '/lauf/*', '/e/*'],
            array_column($details['components'], '/'),
        );
    }

    public function test_android_opens_the_same_friend_paths(): void
    {
        $manifest = file_get_contents(base_path('android/app/src/main/AndroidManifest.xml'));

        $this->assertStringContainsString('android:pathPrefix="/freunde/hinzufuegen/"', $manifest);
        $this->assertStringContainsString('android:pathPrefix="/lauf/"', $manifest);
    }

    public function test_it_works_without_apns_settings(): void
    {
        config(['services.apns.team_id' => null, 'services.apns.bundle_id' => null]);

        $this->get('/.well-known/apple-app-site-association')
            ->assertOk()
            ->assertJsonPath('applinks.details.0.appIDs.0', 'Y7NR92XBVK.run.zone3.app');
    }

    public function test_the_check_in_path_leads_to_the_check_in(): void
    {
        $this->get('/tagesform')->assertRedirect('/dashboard?tagesform=1');
    }

    public function test_the_iphone_gets_a_page_that_opens_the_app_by_its_scheme(): void
    {
        // Telegrams eingebauter Browser kennt keine Universal Links.
        $this->withHeader('User-Agent', 'Mozilla/5.0 (iPhone; CPU iPhone OS 26_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148')
            ->get('/tagesform')
            ->assertOk()
            ->assertSee('href="zone3://tagesform"', false)
            ->assertSee('href="/dashboard?tagesform=1"', false)
            ->assertSee('window.Capacitor', false);
    }
}
