<?php

namespace Tests\Feature;

use App\Models\ContactMessage;
use App\Models\User;
use App\Notifications\ContactMessageNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Impressum und Kontaktformular sind öffentlich — der zweite Kontaktweg
 * nach § 5 DDG muss ohne Konto funktionieren.
 */
class ContactFormTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_impressum_is_public(): void
    {
        $this->get('/impressum')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Impressum'));
    }

    public function test_a_waitlisted_account_can_still_read_the_impressum(): void
    {
        $user = User::factory()->create(['waitlisted_at' => now()]);

        $this->actingAs($user)->get('/impressum')->assertOk();
    }

    public function test_a_visitor_sends_a_message_and_the_admin_gets_a_mail(): void
    {
        Notification::fake();
        $admin = User::factory()->create(['is_admin' => true]);
        User::factory()->create(['is_admin' => false]);

        $this->post('/kontakt', ['name' => 'Lea', 'email' => 'lea@example.com', 'message' => 'Wann kommt die Android-App?'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $msg = ContactMessage::sole();
        $this->assertSame('lea@example.com', $msg->email);
        $this->assertNull($msg->user_id);

        Notification::assertSentOnDemand(ContactMessageNotification::class, function ($n, $channels, $notifiable) {
            return $notifiable->routes['mail'] === 'jan.anders@zone3.run'
                && $n->toMail($notifiable)->replyTo[0][0] === 'lea@example.com';
        });
        Notification::assertNotSentTo($admin, ContactMessageNotification::class);
        Notification::assertCount(1);
    }

    public function test_the_honeypot_stores_nothing(): void
    {
        Notification::fake();

        $this->post('/kontakt', ['email' => 'bot@example.com', 'message' => 'Buy cheap stuff now', 'website' => 'http://spam'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertDatabaseCount('contact_messages', 0);
        Notification::assertNothingSent();
    }

    public function test_email_and_message_are_required(): void
    {
        $this->post('/kontakt', ['message' => 'kurz'])->assertSessionHasErrors(['email', 'message']);
        $this->assertDatabaseCount('contact_messages', 0);
    }

    public function test_only_admins_see_and_delete_messages(): void
    {
        $msg = ContactMessage::create(['email' => 'a@example.com', 'message' => 'Hallo, eine Frage zur App']);
        $athlete = User::factory()->create(['is_admin' => false]);
        $admin   = User::factory()->create(['is_admin' => true]);

        $this->actingAs($athlete)->get('/admin/contact')->assertForbidden();
        $this->actingAs($athlete)->delete("/admin/contact/{$msg->id}")->assertForbidden();

        // Seit 18.11.2026 stehen Nachrichten im Postfach.
        $this->actingAs($admin)->get('/admin/contact')->assertRedirect(route('admin.inbox.index'));
        $this->actingAs($admin)->get('/admin/postfach')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->component('Admin/Inbox/Index')
                ->where('counts.contact', 1)
                ->where('items.0.kind', 'contact'));

        $this->actingAs($admin)->patch("/admin/contact/{$msg->id}/handled")->assertRedirect();
        $this->assertNotNull($msg->fresh()->handled_at);

        $this->actingAs($admin)->delete("/admin/contact/{$msg->id}")->assertRedirect();
        $this->assertDatabaseCount('contact_messages', 0);
    }

    public function test_each_submission_is_logged_with_country_and_browser_but_without_the_address(): void
    {
        Notification::fake();
        Log::spy();

        $this->withHeaders(['CF-IPCountry' => 'US', 'User-Agent' => 'Testgeraet/1.0'])
            ->post('/kontakt', ['name' => 'Test User', 'email' => 'test@example.com', 'message' => 'Test inquiry for app exploration.']);
        $this->withHeaders(['CF-IPCountry' => 'US'])
            ->post('/kontakt', ['email' => 'bot@example.com', 'message' => 'Kauf billige Uhren', 'website' => 'http://spam']);

        $contact = ContactMessage::sole();
        Log::shouldHaveReceived('info')->with('Kontaktformular abgeschickt', \Mockery::on(fn ($c) => $c['contact_id'] === $contact->id
            && $c['address'] === 't…t (4) @example.com'
            && $c['country'] === 'US'
            && $c['user_agent'] === 'Testgeraet/1.0'
            && $c['honeypot'] === false
            && ! array_key_exists('message', $c)))->once();
        Log::shouldHaveReceived('info')->with('Kontaktformular abgeschickt', \Mockery::on(fn ($c) => $c['honeypot'] === true
            && $c['contact_id'] === null))->once();
    }
}
