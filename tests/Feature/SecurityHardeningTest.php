<?php

namespace Tests\Feature;

use App\Models\PushSubscription;
use App\Models\StravaAccount;
use App\Models\User;
use App\Rules\PushEndpoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Paket 1 der Plattform-Analyse vom 04.12.2026: die Sicherheitspunkte, die
 * seit dem Oktober-Audit offen standen.
 */
class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    // ── Push-Endpunkt (SSRF) ─────────────────────────────────────────────

    /**
     * Die Adresse kommt aus dem Browser, und der Server ruft sie bei jeder
     * Mitteilung auf. Ohne Prüfung ließ sich jede interne Adresse eintragen.
     */
    public function test_only_real_push_services_are_accepted(): void
    {
        foreach ([
            'https://fcm.googleapis.com/fcm/send/abc',
            'https://updates.push.services.mozilla.com/wpush/v2/abc',
            'https://web.push.apple.com/abc',
            'https://wns2-par02p.notify.windows.com/w/?token=abc',
        ] as $ok) {
            $this->assertTrue(PushEndpoint::allows($ok), $ok);
        }

        foreach ([
            'http://fcm.googleapis.com/fcm/send/abc',          // kein https
            'https://127.0.0.1/admin',
            'https://169.254.169.254/latest/meta-data',
            'https://localhost:8000/',
            'https://fcm.googleapis.com.evil.example/abc',     // Endung vorgetäuscht
            'https://evil.example/?x=fcm.googleapis.com',
            'https://user:pass@fcm.googleapis.com/abc',
            'https://fcm.googleapis.com:8443/abc',
            'https://push.apple.com.evil.example/abc',
            'file:///etc/passwd',
            'nonsense',
        ] as $bad) {
            $this->assertFalse(PushEndpoint::allows($bad), $bad);
        }
    }

    public function test_the_subscribe_route_rejects_a_foreign_address(): void
    {
        $user = User::factory()->onboarded()->create();

        $this->actingAs($user)->postJson(route('push.subscribe'), [
            'endpoint' => 'https://169.254.169.254/latest/meta-data', 'public_key' => 'k', 'auth_token' => 'a',
        ])->assertStatus(422);

        $this->assertSame(0, PushSubscription::count());

        $this->actingAs($user)->postJson(route('push.subscribe'), [
            'endpoint' => 'https://web.push.apple.com/abc', 'public_key' => 'k', 'auth_token' => 'a',
        ])->assertOk();

        $this->assertSame(1, PushSubscription::count());
    }

    // ── Deaktiviertes Konto ──────────────────────────────────────────────

    /** „Konto deaktiviert“ im Admin setzte nur ein Feld, das niemand las. */
    public function test_a_deactivated_account_is_logged_out(): void
    {
        $user = User::factory()->onboarded()->create(['is_active' => false]);

        $this->actingAs($user)->get('/dashboard')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_a_deactivated_account_gets_403_on_json(): void
    {
        $user = User::factory()->onboarded()->create(['is_active' => false]);

        $this->actingAs($user)->getJson(route('coach.messages'))->assertStatus(403);
    }

    public function test_an_active_account_is_untouched(): void
    {
        $user = User::factory()->onboarded()->create();

        $this->actingAs($user)->get('/dashboard')->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    /** Der Admin muss sich ein gesperrtes Konto weiter ansehen können. */
    public function test_an_admin_can_still_impersonate_a_deactivated_account(): void
    {
        $admin = User::factory()->onboarded()->create(['is_admin' => true]);
        $user  = User::factory()->onboarded()->create(['is_active' => false]);

        $this->actingAs($admin)->post(route('admin.users.impersonate', $user))->assertRedirect();

        $this->get('/dashboard')->assertOk();
        $this->assertAuthenticatedAs($user);
    }

    // ── Strava-Tokens verschlüsselt ──────────────────────────────────────

    public function test_strava_tokens_are_stored_encrypted(): void
    {
        $user = User::factory()->create();

        $account = StravaAccount::create([
            'user_id' => $user->id, 'strava_id' => 1, 'access_token' => 'geheim-a', 'refresh_token' => 'geheim-r',
        ]);

        $raw = DB::table('strava_accounts')->where('id', $account->id)->first();

        $this->assertNotSame('geheim-a', $raw->access_token);
        $this->assertNotSame('geheim-r', $raw->refresh_token);
        $this->assertStringNotContainsString('geheim', $raw->access_token . $raw->refresh_token);

        $fresh = $account->fresh();
        $this->assertSame('geheim-a', $fresh->access_token);
        $this->assertSame('geheim-r', $fresh->refresh_token);

        $this->assertArrayNotHasKey('access_token', $fresh->toArray());
        $this->assertArrayNotHasKey('refresh_token', $fresh->toArray());
    }

    /**
     * Eine Zeile aus der Zeit davor (Klartext) und ein geleerter Token aus
     * einem lokalen Dump werden weiter gelesen.
     */
    public function test_old_plaintext_and_empty_tokens_are_still_readable(): void
    {
        $user = User::factory()->create();

        $id = DB::table('strava_accounts')->insertGetId([
            'user_id' => $user->id, 'strava_id' => '2', 'access_token' => 'alt-klartext', 'refresh_token' => '',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $account = StravaAccount::find($id);

        $this->assertSame('alt-klartext', $account->access_token);
        $this->assertSame('', $account->refresh_token);
        $this->assertFalse($account->isUsable());

        // Beim nächsten Speichern wird verschlüsselt.
        $account->update(['access_token' => 'alt-klartext']);
        $account->forceFill(['access_token' => 'neu'])->save();

        $this->assertNotSame('neu', DB::table('strava_accounts')->where('id', $id)->value('access_token'));
        $this->assertSame('neu', $account->fresh()->access_token);
    }

    // ── Coach-Chat ───────────────────────────────────────────────────────

    /**
     * Die Blase läuft über v-html. Der Text des Athleten und Fehlermeldungen
     * müssen deshalb vorher entschärft werden — sonst führt die eigene
     * Nachricht „<img onerror=…>“ Skript aus.
     */
    public function test_the_chat_never_renders_user_text_as_html(): void
    {
        $vue = file_get_contents(resource_path('js/Components/CoachSlideOver.vue'));

        preg_match_all('/v-html="([^"]+)"/', $vue, $matches);

        $this->assertNotEmpty($matches[1]);

        foreach ($matches[1] as $expression) {
            $this->assertDoesNotMatchRegularExpression(
                '/(?<!\()\br\.msg\.content\s*$/',
                trim($expression),
                'v-html bekommt den rohen Nachrichtentext',
            );
        }
    }
}
