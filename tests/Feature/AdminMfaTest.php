<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Auth\AdminMfa;
use App\Services\Auth\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Zweiter Faktor für den Admin-Bereich (22.12.2026, Jan): Code aus einer
 * Authenticator-App am Eingang zu /admin, 12 Stunden je Gerät, Notfall-Codes,
 * Admin-Rechte vergeben nur mit Code.
 */
class AdminMfaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['auth.admin_mfa' => true]);
    }

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    /** Ein Admin mit eingerichtetem zweiten Faktor. */
    private function securedAdmin(?array &$codes = null): array
    {
        $admin = $this->admin();
        $secret = Totp::secret();
        $codes = AdminMfa::confirm($admin, $secret, Totp::step() - 5);

        return [$admin->fresh(), $secret];
    }

    private function now(string $secret): string
    {
        return Totp::code($secret, Totp::step());
    }

    private function trustCookie($response): string
    {
        $cookie = $response->getCookie(AdminMfa::COOKIE);
        $this->assertNotNull($cookie, 'Das Gerät wurde nicht gemerkt.');

        return $cookie->getValue();
    }

    // ── TOTP ─────────────────────────────────────────────────────────────

    public function test_codes_match_the_rfc_6238_reference_values(): void
    {
        $secret = Totp::base32('12345678901234567890');
        $this->assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $secret);

        // RFC 6238, Anhang B (SHA-1), die letzten sechs Ziffern.
        $this->assertSame('287082', Totp::code($secret, Totp::step(59)));
        $this->assertSame('081804', Totp::code($secret, Totp::step(1111111109)));
        $this->assertSame('005924', Totp::code($secret, Totp::step(1234567890)));
    }

    public function test_a_code_counts_once_and_only_near_now(): void
    {
        $secret = Totp::secret();
        $time = 1_800_000_000;
        $code = Totp::code($secret, Totp::step($time));

        $step = Totp::verify($secret, $code, null, $time + 30);
        $this->assertSame(Totp::step($time), $step);
        $this->assertNull(Totp::verify($secret, $code, $step, $time), 'Derselbe Code darf nicht zweimal gelten.');
        $this->assertNull(Totp::verify($secret, $code, null, $time + 120), 'Ein alter Code darf nicht gelten.');
        $this->assertNull(Totp::verify($secret, '12345', null, $time));
    }

    // ── Einrichtung ──────────────────────────────────────────────────────

    public function test_an_admin_without_setup_is_sent_to_setup(): void
    {
        $this->actingAs($this->admin())
            ->get('/admin/dashboard')
            ->assertRedirect(route('admin.mfa.setup'));
    }

    public function test_setup_with_a_correct_code_trusts_the_device_and_shows_codes_once(): void
    {
        $admin = $this->admin();
        $secret = Totp::secret();

        $this->actingAs($admin)
            ->withSession([AdminMfa::PENDING_KEY => $secret])
            ->post(route('admin.mfa.confirm'), ['code' => '000000'])
            ->assertSessionHasErrors('code');
        $this->assertFalse(AdminMfa::isSetUp($admin->fresh()));

        $response = $this->actingAs($admin)
            ->withSession([AdminMfa::PENDING_KEY => $secret])
            ->post(route('admin.mfa.confirm'), ['code' => $this->now($secret)]);
        $response->assertRedirect(route('admin.mfa.codes'));
        $cookie = $this->trustCookie($response);

        $fresh = $admin->fresh();
        $this->assertTrue(AdminMfa::isSetUp($fresh));
        $this->assertSame(AdminMfa::RECOVERY_CODES, AdminMfa::remainingRecoveryCodes($fresh));
        $this->assertNotSame($secret, $fresh->getRawOriginal('admin_mfa_secret'), 'Das Geheimnis muss verschlüsselt liegen.');

        $this->actingAs($fresh)->withCookie(AdminMfa::COOKIE, $cookie)
            ->get('/admin/dashboard')->assertOk();
    }

    public function test_the_secret_never_reaches_the_frontend(): void
    {
        [$admin] = $this->securedAdmin();
        $array = $admin->toArray();

        foreach (['admin_mfa_secret', 'admin_mfa_recovery_codes', 'admin_mfa_last_step'] as $field) {
            $this->assertArrayNotHasKey($field, $array);
        }
    }

    // ── Abfrage ──────────────────────────────────────────────────────────

    public function test_a_set_up_admin_must_enter_a_code_and_lands_where_he_wanted(): void
    {
        [$admin, $secret] = $this->securedAdmin();

        $this->actingAs($admin)->get('/admin/users')->assertRedirect(route('admin.mfa.challenge'));
        $this->actingAs($admin)->get(route('admin.mfa.challenge'))->assertOk();

        $this->actingAs($admin)->post(route('admin.mfa.verify'), ['code' => '000000'])
            ->assertSessionHasErrors('code');

        $code = $this->now($secret);
        $response = $this->actingAs($admin)->post(route('admin.mfa.verify'), ['code' => $code]);
        $response->assertRedirect(url('/admin/users'));
        $cookie = $this->trustCookie($response);

        $this->actingAs($admin->fresh())->withCookie(AdminMfa::COOKIE, $cookie)
            ->get('/admin/users')->assertOk();

        // Derselbe Code ein zweites Mal: abgelehnt.
        $this->actingAs($admin->fresh())->post(route('admin.mfa.verify'), ['code' => $code])
            ->assertSessionHasErrors('code');
    }

    public function test_the_device_is_trusted_for_twelve_hours_only(): void
    {
        [$admin, $secret] = $this->securedAdmin();
        $cookie = $this->trustCookie($this->actingAs($admin)->post(route('admin.mfa.verify'), ['code' => $this->now($secret)]));

        $this->travel(11)->hours();
        $this->actingAs($admin->fresh())->withCookie(AdminMfa::COOKIE, $cookie)->get('/admin/dashboard')->assertOk();

        $this->travel(2)->hours();
        $this->actingAs($admin->fresh())->withCookie(AdminMfa::COOKIE, $cookie)->get('/admin/dashboard')
            ->assertRedirect(route('admin.mfa.challenge'));
    }

    public function test_a_cookie_belongs_to_one_admin_and_dies_with_a_reset(): void
    {
        [$admin, $secret] = $this->securedAdmin();
        [$other] = $this->securedAdmin();
        $cookie = $this->trustCookie($this->actingAs($admin)->post(route('admin.mfa.verify'), ['code' => $this->now($secret)]));

        $this->actingAs($other)->withCookie(AdminMfa::COOKIE, $cookie)->get('/admin/dashboard')
            ->assertRedirect(route('admin.mfa.challenge'));

        $this->artisan('admin:mfa-reset', ['user' => $admin->id])->assertSuccessful();
        $this->actingAs($admin->fresh())->withCookie(AdminMfa::COOKIE, $cookie)->get('/admin/dashboard')
            ->assertRedirect(route('admin.mfa.setup'));
    }

    public function test_a_forged_cookie_does_not_count(): void
    {
        [$admin] = $this->securedAdmin();
        $forged = json_encode(['u' => $admin->id, 'until' => time() + 3600, 'f' => str_repeat('a', 32)]);

        $this->actingAs($admin)->withCookie(AdminMfa::COOKIE, $forged)->get('/admin/dashboard')
            ->assertRedirect(route('admin.mfa.challenge'));
    }

    public function test_a_recovery_code_works_exactly_once(): void
    {
        $codes = [];
        [$admin] = $this->securedAdmin($codes);

        $response = $this->actingAs($admin)->post(route('admin.mfa.verify'), ['code' => strtolower($codes[0])]);
        $response->assertSessionHasNoErrors();
        $this->trustCookie($response);
        $this->assertSame(AdminMfa::RECOVERY_CODES - 1, AdminMfa::remainingRecoveryCodes($admin->fresh()));

        $this->actingAs($admin->fresh())->post(route('admin.mfa.verify'), ['code' => $codes[0]])
            ->assertSessionHasErrors('code');
    }

    public function test_guessing_is_throttled(): void
    {
        [$admin] = $this->securedAdmin();

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($admin)->post(route('admin.mfa.verify'), ['code' => '000000']);
        }
        $this->actingAs($admin)->post(route('admin.mfa.verify'), ['code' => '000000'])->assertStatus(429);
    }

    public function test_athletes_never_reach_the_mfa_pages(): void
    {
        $athlete = User::factory()->create(['is_admin' => false]);

        $this->actingAs($athlete)->get(route('admin.mfa.setup'))->assertForbidden();
        $this->actingAs($athlete)->post(route('admin.mfa.verify'), ['code' => '123456'])->assertForbidden();
    }

    public function test_json_requests_get_a_403_instead_of_a_redirect(): void
    {
        [$admin] = $this->securedAdmin();

        $this->actingAs($admin)->getJson('/admin/dashboard')->assertForbidden();
    }

    // ── Admin-Rechte nur mit Code ────────────────────────────────────────

    public function test_making_someone_admin_needs_a_fresh_code_and_is_logged(): void
    {
        [$admin, $secret] = $this->securedAdmin();
        $cookie = $this->trustCookie($this->actingAs($admin)->post(route('admin.mfa.verify'), ['code' => $this->now($secret)]));
        $admin->forceFill(['admin_mfa_last_step' => Totp::step() - 3])->save();
        $target = User::factory()->create(['is_admin' => false]);

        $this->actingAs($admin->fresh())->withCookie(AdminMfa::COOKIE, $cookie)
            ->patch(route('admin.users.toggle-admin', $target))
            ->assertSessionHasErrors('code');
        $this->actingAs($admin->fresh())->withCookie(AdminMfa::COOKIE, $cookie)
            ->patch(route('admin.users.toggle-admin', $target), ['code' => '000000'])
            ->assertSessionHasErrors('code');
        $this->assertFalse($target->fresh()->is_admin);

        Log::spy();
        $this->actingAs($admin->fresh())->withCookie(AdminMfa::COOKIE, $cookie)
            ->patch(route('admin.users.toggle-admin', $target), ['code' => $this->now($secret)])
            ->assertSessionHasNoErrors();

        $this->assertTrue($target->fresh()->is_admin);
        Log::shouldHaveReceived('warning')->withArgs(
            fn ($message, $context) => $message === 'Admin-Rechte vergeben' && $context['target_id'] === $target->id && $context['user_id'] === $admin->id
        );
    }

    // ── Sicherheits-Header ───────────────────────────────────────────────

    public function test_every_response_carries_the_security_headers(): void
    {
        $response = $this->get('/login');

        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('Content-Security-Policy', "frame-ancestors 'self'");
        $response->assertHeaderMissing('Strict-Transport-Security');

        $this->get('https://localhost/login')
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    }
}
