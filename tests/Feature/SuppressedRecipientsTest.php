<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Das Demo-Konto für Apples Prüfung hat kein Postfach; eine Mail dorthin kam
 * als Rückläufer bei Jan an (02.12.2026, Anmeldelink an demo@zone3.run).
 */
class SuppressedRecipientsTest extends TestCase
{
    use RefreshDatabase;

    private function sent(): array
    {
        return array_values(iterator_to_array(app('mailer')->getSymfonyTransport()->messages()));
    }

    public function test_the_magic_link_to_the_demo_account_is_not_sent(): void
    {
        $this->post(route('login.link'), ['email' => 'Demo@zone3.run'])
            ->assertSessionHas('linkSent');

        $this->assertCount(0, $this->sent());
    }

    public function test_a_real_address_still_gets_the_magic_link(): void
    {
        $this->post(route('login.link'), ['email' => 'laeufer@example.com']);

        $this->assertCount(1, $this->sent());
    }

    public function test_testdev_addresses_are_blocked(): void
    {
        Mail::raw('Hallo', fn ($m) => $m->to('testdev@zone3.test')->subject('Test'));
        Mail::raw('Hallo', fn ($m) => $m->to('wer@zone3.test')->subject('Test'));

        $this->assertCount(0, $this->sent());
    }

    public function test_only_the_blocked_recipient_is_dropped(): void
    {
        Mail::raw('Hallo', fn ($m) => $m->to(['demo@zone3.run', 'laeufer@example.com'])->bcc('demo@zone3.run')->subject('Test'));

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $to = array_map(fn ($a) => $a->getAddress(), $sent[0]->getEnvelope()->getRecipients());
        $this->assertSame(['laeufer@example.com'], $to);
    }
}
