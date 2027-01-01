<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Jan, 01.01.2027: „Ich möchte Zoom auf der Startseite weg haben.“ Am iPhone
 * zoomte Safari beim Tipp in das Zeitfeld des Rechners.
 */
class LandingNoZoomTest extends TestCase
{
    use RefreshDatabase;

    private const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_2 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.2 Mobile/15E148 Safari/604.1';
    private const ANDROID = 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36';

    public function test_the_landing_page_does_not_zoom_on_an_iphone(): void
    {
        $this->withHeader('User-Agent', self::IPHONE)->get('/')
            ->assertOk()
            ->assertSee('initial-scale=1, maximum-scale=1, minimum-scale=1,', false);
    }

    public function test_android_keeps_zoom_on_the_landing_page(): void
    {
        $this->withHeader('User-Agent', self::ANDROID)->get('/')
            ->assertOk()
            ->assertDontSee('maximum-scale', false);
    }

    public function test_other_pages_keep_zoom_on_an_iphone(): void
    {
        $this->withHeader('User-Agent', self::IPHONE)->get('/login')
            ->assertOk()
            ->assertDontSee('maximum-scale', false);
    }
}
