<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Release\BigUpdate;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Jan, 31.12.2026: „ja lass uns oben vielleicht auf der Landing Page einen
 * einbauen? Wir reden dort von Halbmarathon unter 2 Std, das könnte man doch
 * auch mit den Daten aus dem Rechner anzeigen“. Der Rechner steht erst nur
 * für Konten mit Vorschau, auch nach dem großen Update; ein Gast sieht ihn nie.
 */
class LandingCalculatorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-02 10:00:00');
        CarbonImmutable::setTestNow('2027-01-02 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function calculator(?User $user = null): mixed
    {
        $request = $user ? $this->actingAs($user) : $this;
        $seen = null;

        $request->get('/')->assertOk()->assertInertia(function (AssertableInertia $page) use (&$seen) {
            $page->component('Welcome')->has('calculator');
            $seen = $page->toArray()['props']['calculator'];
        });

        return $seen;
    }

    public function test_a_guest_never_sees_the_calculator(): void
    {
        $this->assertFalse($this->calculator());

        app(BigUpdate::class)->set('2027-01-01 00:00');
        $this->assertFalse($this->calculator(), 'auch nach dem großen Update nicht');
    }

    public function test_an_account_with_preview_sees_it(): void
    {
        $user = User::factory()->create(['preview_enabled' => true]);

        $this->assertTrue($this->calculator($user));
    }

    public function test_an_account_without_preview_does_not(): void
    {
        $user = User::factory()->create(['preview_enabled' => false]);
        app(BigUpdate::class)->set('2027-01-01 00:00');

        $this->assertFalse($this->calculator($user), 'das mutige Design allein reicht nicht');
    }
}
