<?php

namespace Tests\Feature;

use App\Http\Controllers\Auth\MagicLinkController;
use App\Notifications\MagicLinkNotification;
use App\Services\Mail\PlaceholderAddress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Ausgedachte Adressen bekommen keinen Anmeldelink (09.12.2026): test@gmail.com
 * ging raus, Gmail lehnte ab, der Rückläufer landete bei Jan.
 */
class PlaceholderAddressTest extends TestCase
{
    use RefreshDatabase;

    public function test_obvious_placeholders_are_recognised(): void
    {
        foreach ([
            'test@gmail.com', 'Test@GMX.de', 'test1@web.de', 'tester@icloud.com', 'asdf@gmail.com',
            'qwertz@web.de', 'max.mustermann@gmx.de', 'lena@example.com', 'lena@test.de',
            'lena@zone3.test', 'a@b.invalid', 'abc123@outlook.de',
        ] as $address) {
            $this->assertTrue(PlaceholderAddress::is($address), $address);
        }
    }

    public function test_real_looking_addresses_pass(): void
    {
        foreach ([
            'lena.mueller@gmail.com', 'testa@web.de', 'contest@zone3.run', 'jan@mailbox.org',
            'tester.max@gmx.de', 'test-lauf@gmail.com', 'max@mustermann-lauf.de', 'kontakt@test-it.de',
        ] as $address) {
            $this->assertFalse(PlaceholderAddress::is($address), $address);
        }
    }

    public function test_a_placeholder_gets_a_hint_instead_of_a_link(): void
    {
        Notification::fake();
        Log::spy();

        $this->from('/login')->post(route('login.link'), ['email' => 'test@gmail.com'])
            ->assertRedirect('/login')
            ->assertSessionHasErrors('email')
            ->assertSessionMissing('linkSent');

        Notification::assertNothingSent();
        Log::shouldHaveReceived('info')->withArgs(fn ($msg, $ctx) => $msg === 'Anmeldelink angefordert'
            && $ctx['refused'] === true && $ctx['address'] === 't…t (4) @gmail.com');
    }

    public function test_a_real_request_is_logged_without_the_address(): void
    {
        Notification::fake();
        Log::spy();

        $this->withHeaders(['CF-IPCountry' => 'DE', 'User-Agent' => 'Safari'])
            ->post(route('login.link'), ['email' => 'lena.mueller@gmail.com'])
            ->assertSessionHas('linkSent');

        Notification::assertSentOnDemand(MagicLinkNotification::class);
        Log::shouldHaveReceived('info')->withArgs(fn ($msg, $ctx) => $msg === 'Anmeldelink angefordert'
            && $ctx['refused'] === false && $ctx['known'] === false && $ctx['country'] === 'DE'
            && $ctx['user_agent'] === 'Safari' && ! str_contains(json_encode($ctx), 'mueller'));
    }

    public function test_short_local_parts_are_hidden_completely(): void
    {
        $this->assertSame('… (2) @web.de', MagicLinkController::masked('jo@web.de'));
    }
}
