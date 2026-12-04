<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\GarminConnection;
use App\Models\StravaAccount;
use App\Models\User;
use App\Services\Account\ConnectedServices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Trennen und Löschen melden Zone3 auch beim Anbieter ab (Befund B18,
 * 04.12.2026).
 *
 * Strava trennen löschte nur die eigene Zeile: Zone3 blieb bei Strava
 * verbunden, mit gültigen Tokens. Und löschte ein Admin ein Konto, meldete
 * niemand bei Garmin, COROS oder WHOOP ab — die Liste der Anbieter stand nur
 * im Löschweg des Athleten.
 */
class ConnectedServicesTest extends TestCase
{
    use RefreshDatabase;

    private const REVOKE = 'https://www.strava.com/oauth/revoke';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.strava.client_id'     => '12345',
            'services.strava.client_secret' => 'abc123',
            'services.strava.redirect'      => 'https://zone3.run/strava/callback',
            'services.garmin.client_id'     => 'client-123',
            'services.garmin.client_secret' => 'secret-456',
        ]);
    }

    private function athlete(array $attributes = []): User
    {
        return User::factory()->create($attributes + ['onboarding_completed_at' => now()]);
    }

    private function strava(User $user, int $athleteId = 4711): StravaAccount
    {
        return StravaAccount::create([
            'user_id'          => $user->id,
            'strava_id'        => $athleteId,
            'access_token'     => 'access-token',
            'refresh_token'    => 'refresh-token',
            'token_expires_at' => now()->subDay(),
        ]);
    }

    private function garmin(User $user): GarminConnection
    {
        return GarminConnection::create([
            'user_id'                 => $user->id,
            'garmin_user_id'          => 'garmin-' . $user->id,
            'access_token'            => 'a',
            'refresh_token'           => 'r',
            'access_token_expires_at' => now()->addHours(20),
            'permissions'             => ['ACTIVITY_EXPORT', 'HEALTH_EXPORT'],
            'ai_consent_at'           => now(),
        ]);
    }

    // ── Strava ───────────────────────────────────────────────────────────

    public function test_disconnecting_strava_revokes_the_access_at_strava(): void
    {
        Http::fake([self::REVOKE => Http::response('', 200)]);

        $user = $this->athlete();
        $this->strava($user);

        $this->actingAs($user)->delete(route('strava.disconnect'))->assertRedirect();

        $this->assertNull($user->fresh()->stravaAccount);

        // Stravas neuer Weg: Client-ID und Secret als Basic Auth, der
        // Refresh-Token im Formular. Der Access-Token war abgelaufen — es
        // braucht keinen frischen, also auch keinen Aufruf davor.
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === self::REVOKE
            && $request->method() === 'POST'
            && $request->hasHeader('Authorization', 'Basic ' . base64_encode('12345:abc123'))
            && $request['token'] === 'refresh-token'
            && $request['token_type_hint'] === 'refresh_token');
    }

    public function test_a_failing_strava_does_not_stop_the_disconnect(): void
    {
        Http::fake([self::REVOKE => Http::response('', 503)]);

        $user = $this->athlete();
        $this->strava($user);
        Activity::create([
            'user_id' => $user->id, 'strava_id' => 99, 'name' => 'Lauf', 'type' => 'Run',
            'distance' => 5000, 'moving_time' => 1500, 'elapsed_time' => 1500, 'start_date' => now()->subDay(),
        ]);

        $this->actingAs($user)->delete(route('strava.disconnect'))->assertRedirect();

        $this->assertNull($user->fresh()->stravaAccount);
        $this->assertSame(1, Activity::count(), 'Die Aktivitäten bleiben wie bisher stehen');
    }

    public function test_a_strava_athlete_shared_by_two_accounts_stays_authorized(): void
    {
        // Ein Widerruf gilt bei Strava für alle Tokens des Athleten — das
        // zweite Konto stünde danach ohne Verbindung da.
        Http::fake();

        $user  = $this->athlete();
        $other = $this->athlete();
        $this->strava($user, 4711);
        $this->strava($other, 4711);

        $this->actingAs($user)->delete(route('strava.disconnect'))->assertRedirect();

        $this->assertNull($user->fresh()->stravaAccount);
        $this->assertNotNull($other->fresh()->stravaAccount);
        Http::assertNothingSent();
    }

    public function test_deleting_the_account_revokes_strava(): void
    {
        Http::fake([self::REVOKE => Http::response('', 200)]);

        $user = $this->athlete();
        $this->strava($user);

        $this->actingAs($user)->delete(route('profile.destroy'), ['password' => 'password']);

        $this->assertNull(User::find($user->id));
        Http::assertSent(fn ($request) => $request->url() === self::REVOKE && $request['token'] === 'refresh-token');
    }

    // ── Konto löschen durch einen Admin ──────────────────────────────────

    public function test_an_admin_deleting_an_account_deregisters_at_the_providers(): void
    {
        Http::fake([
            self::REVOKE => Http::response('', 200),
            '*'          => Http::response(null, 204),
        ]);

        $admin = $this->athlete(['is_admin' => true]);
        $user  = $this->athlete();
        $this->garmin($user);
        $this->strava($user);

        $this->actingAs($admin)->delete(route('admin.users.destroy', $user))->assertRedirect();

        $this->assertNull(User::find($user->id));
        $this->assertSame(0, GarminConnection::count());

        Http::assertSent(fn ($request) => $request->method() === 'DELETE'
            && str_contains($request->url(), 'garmin.com')
            && str_contains($request->url(), 'user/registration'));
        Http::assertSent(fn ($request) => $request->url() === self::REVOKE);
    }

    public function test_a_provider_that_throws_does_not_stop_the_deletion(): void
    {
        // Ohne Fälschung wirft jeder Aufruf (`preventStrayRequests`) — so
        // sieht ein Anbieter aus, der nicht antwortet.
        $admin = $this->athlete(['is_admin' => true]);
        $user  = $this->athlete();
        $this->garmin($user);
        $this->strava($user);

        $this->actingAs($admin)->delete(route('admin.users.destroy', $user))->assertRedirect();

        $this->assertNull(User::find($user->id));
    }

    // ── Wächter ──────────────────────────────────────────────────────────

    public function test_every_disconnector_is_part_of_deleting_an_account(): void
    {
        $classes = [];
        foreach (glob(app_path('Services/*/*Disconnector.php')) as $file) {
            $classes[] = 'App\\Services\\' . basename(dirname($file)) . '\\' . basename($file, '.php');
        }

        $this->assertNotEmpty($classes);

        $missing = array_diff($classes, array_values(ConnectedServices::DISCONNECTORS));
        $this->assertSame([], array_values($missing),
            'Eine Anbindung mit eigenem Disconnector fehlt in ConnectedServices::DISCONNECTORS — beim Löschen eines Kontos bliebe sie verbunden.');

        // Und jede eingetragene Relation gibt es am Konto.
        $user = new User();
        foreach (array_keys(ConnectedServices::DISCONNECTORS) as $relation) {
            $this->assertTrue(method_exists($user, $relation), "User::{$relation}() fehlt");
        }
    }

    public function test_the_list_of_providers_is_written_once(): void
    {
        // Die Löschwege rufen den einen Dienst und zählen die Anbieter nicht
        // selbst auf.
        foreach (['Http/Controllers/ProfileController.php', 'Http/Controllers/Admin/AdminUserController.php'] as $file) {
            $source = file_get_contents(app_path($file));
            $this->assertStringContainsString('ConnectedServices::class)->disconnectAll(', $source, $file);
            $this->assertStringNotContainsString('Disconnector::class', $source, $file);
        }
    }
}
