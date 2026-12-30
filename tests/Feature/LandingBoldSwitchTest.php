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
 * Jan, 29.12.2026: „Wollen wir das mutige Design auch auf der Landing Page
 * fortsetzten?“ und „Lass uns das neue Design am 31.12.2026 um 00:00
 * droppen.“ Die Startseite hängt am selben Zeitpunkt wie die App
 * (`BigUpdate`). Vorher sehen sie nur Konten mit Vorschau; ein Admin kommt
 * mit `?mutig=1` hin, ein Gast nie. `?mutig=0` zeigt immer den alten Stand.
 */
class LandingBoldSwitchTest extends TestCase
{
    use RefreshDatabase;

    private const BEFORE = '2026-12-29 10:00:00';

    private const DROP = '2026-12-31 00:00';

    private const AFTER = '2026-12-31 00:01:00';

    protected function setUp(): void
    {
        parent::setUp();
        $this->at(self::BEFORE);
        app(BigUpdate::class)->set(self::DROP);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function at(string $time): void
    {
        Carbon::setTestNow($time);
        CarbonImmutable::setTestNow($time);
    }

    private function bold(string $url, ?User $user = null): bool
    {
        $request = $user ? $this->actingAs($user) : $this;
        $seen = null;

        $request->get($url)->assertOk()->assertInertia(function (AssertableInertia $page) use (&$seen) {
            $page->component('Welcome')->has('bold');
            $seen = $page->toArray()['props']['bold'];
        });

        $this->assertIsBool($seen, 'bold ist ein Wahrheitswert');

        return $seen;
    }

    public function test_a_guest_sees_the_old_page_before_the_drop(): void
    {
        $this->assertFalse($this->bold('/'));
    }

    /** Kein Gast erzwingt den neuen Stand über die Adresse. */
    public function test_a_guest_cannot_force_the_new_page_with_a_parameter(): void
    {
        $this->assertFalse($this->bold('/?mutig=1'));
        $this->assertFalse($this->bold('/?mutig=true'));
        $this->assertFalse($this->bold('/?bold=1'));
    }

    public function test_a_guest_sees_the_new_page_after_the_drop(): void
    {
        $this->at(self::AFTER);

        $this->assertTrue($this->bold('/'));
    }

    public function test_mutig_zero_always_shows_the_old_page(): void
    {
        $admin = User::factory()->create(['is_admin' => true, 'preview_enabled' => true]);

        $this->assertFalse($this->bold('/?mutig=0', $admin));

        $this->at(self::AFTER);

        $this->assertFalse($this->bold('/?mutig=0', $admin));
        auth()->logout();
        $this->assertFalse($this->bold('/?mutig=0'));
    }

    public function test_an_admin_reaches_the_new_page_with_the_parameter_before_the_drop(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->assertFalse($this->bold('/', $admin), 'ohne Parameter und ohne Vorschau der alte Stand');
        $this->assertTrue($this->bold('/?mutig=1', $admin));
    }

    public function test_an_athlete_without_admin_rights_cannot_force_it(): void
    {
        $athlete = User::factory()->create(['is_admin' => false]);

        $this->assertFalse($this->bold('/?mutig=1', $athlete));
    }

    /** Wie in der App: Konten mit Vorschau sehen das mutige Design schon vorher. */
    public function test_an_account_with_preview_sees_the_new_page_before_the_drop(): void
    {
        $preview = User::factory()->create(['preview_enabled' => true]);

        $this->assertTrue($this->bold('/', $preview));
    }

    /** Ohne Zeitpunkt (leer = aus) bleibt die Startseite für Gäste beim alten Stand. */
    public function test_without_a_drop_time_guests_keep_the_old_page(): void
    {
        app(BigUpdate::class)->set(null);
        $this->at(self::AFTER);

        $this->assertFalse($this->bold('/'));
    }

    /**
     * Die mutige Startseite zeigt die abgenommenen Store-Bilder im mutigen
     * Design (Jan, 30.12.2026). Jede Datei liegt im Repo, und das Bild mit
     * dem Polar-Logo steht dort nicht (Polar auf der Startseite nur als Name).
     */
    public function test_the_bold_landing_page_shows_its_own_app_pictures(): void
    {
        $vue = file_get_contents(resource_path('js/Components/Landing/Bold/LandingBold.vue'));
        preg_match_all("#src: '(/images/app-store/[^']+)'#", $vue, $found);

        $this->assertCount(6, $found[1]);
        foreach ($found[1] as $src) {
            $this->assertStringStartsWith('/images/app-store/mutig/', $src);
            $this->assertFileExists(public_path(ltrim($src, '/')));
            $this->assertStringNotContainsString('uhr', $src);
        }

        // Der alte Stand behält seine Bilder.
        $old = file_get_contents(resource_path('js/Pages/Welcome.vue'));
        $this->assertStringContainsString("'/images/app-store/heute.jpg'", $old);
        $this->assertStringNotContainsString('/images/app-store/mutig/', $old);
    }
}
