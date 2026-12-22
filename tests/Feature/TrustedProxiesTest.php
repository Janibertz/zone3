<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class TrustedProxiesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Route::get('/_test/ip', fn () => response()->json(['ip' => request()->ip()]));
    }

    private function ipFor(string $remote, ?string $forwarded): string
    {
        $headers = $forwarded === null ? [] : ['X-Forwarded-For' => $forwarded];

        return $this->withServerVariables(['REMOTE_ADDR' => $remote])
            ->getJson('/_test/ip', $headers)
            ->json('ip');
    }

    public function test_a_visitor_through_cloudflare_and_coolify_keeps_their_address(): void
    {
        // Traefik (10.0.1.5) hängt die Cloudflare-Adresse an.
        $this->assertSame('203.0.113.7', $this->ipFor('10.0.1.5', '203.0.113.7, 104.23.124.43'));
    }

    public function test_a_direct_caller_cannot_fake_an_address(): void
    {
        // Direkt an den Server: Traefik hängt die echte Adresse des Angreifers an.
        $this->assertSame('198.51.100.9', $this->ipFor('10.0.1.5', '1.2.3.4, 104.16.0.1, 198.51.100.9'));
        // Ohne Proxy davor zählt die Verbindung selbst.
        $this->assertSame('198.51.100.9', $this->ipFor('198.51.100.9', '1.2.3.4'));
    }

    public function test_ipv6_from_cloudflare_is_trusted(): void
    {
        $this->assertSame('2001:db8::1', $this->ipFor('10.0.1.5', '2001:db8::1, 2a06:98c0::5'));
    }
}
