<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * Die iOS-App schickt beim nächsten Start mit Netz, was beim letzten Start
 * passiert ist (29.12.2026: Start im Flugmodus blieb schwarz, ohne Spur).
 */
class AppStartLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_app_can_send_its_start_log_without_a_session(): void
    {
        Log::spy();

        $this->postJson('/wartung/app-start', [
            'build'  => '60',
            'version' => '1.0.4',
            'events' => ['00:00.0 start', '00:01.0 netz aus', '00:01.0 prüfung leer'],
        ])->assertOk();

        Log::shouldHaveReceived('info')->withArgs(fn ($message, $context) => $message === 'App-Start-Protokoll'
            && $context['build'] === '60' && count($context['events']) === 3);
    }

    public function test_it_takes_only_short_lines(): void
    {
        $this->postJson('/wartung/app-start', ['events' => [str_repeat('x', 200)]])->assertStatus(422);
        $this->postJson('/wartung/app-start', ['events' => array_fill(0, 61, 'a')])->assertStatus(422);
    }
}
