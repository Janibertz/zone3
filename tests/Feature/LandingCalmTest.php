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
 * Jan, 01.01.2027: „Ich finde man versteht nicht so richtig was man machen
 * soll … ein neuer Besucher verliert sich total und springt dann ab.“ Mockup
 * „Ruhige Startseite“ abgenommen („Viel besser! Direkt für alle.“): ein
 * Versprechen, ein Knopf zur Anmeldung, eine Frage mit vier Kacheln, der
 * Rechner in der Kachel „Schneller werden“, keine Laufleiste.
 *
 * Die Seite steht im Zweig `bold` von `Welcome.vue` (Route `/`,
 * `BigUpdate`), `?mutig=0` zeigt weiter den alten Stand.
 */
class LandingCalmTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-01 12:00:00');
        CarbonImmutable::setTestNow('2027-01-01 12:00:00');
        app(BigUpdate::class)->set('2026-12-31 23:59:59');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function source(string $path): string
    {
        return file_get_contents(resource_path('js/' . $path));
    }

    /** Jeder Gast bekommt die neue Seite, ohne eigene Vorschau-Abfrage für den Rechner. */
    public function test_a_guest_gets_the_new_page_without_a_calculator_switch(): void
    {
        $this->get('/')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Welcome')
            ->where('bold', true)
            ->missing('calculator'));

        $this->get('/?mutig=0')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('bold', false));
    }

    public function test_an_account_without_preview_gets_it_too(): void
    {
        $user = User::factory()->create(['preview_enabled' => false]);

        $this->actingAs($user)->get('/')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('bold', true)
            ->missing('calculator'));
    }

    /** Die ruhige Seite ersetzt die laute mutige Fassung, der alte Stand bleibt im anderen Zweig. */
    public function test_welcome_shows_the_calm_page_in_the_bold_branch(): void
    {
        $welcome = $this->source('Pages/Welcome.vue');

        $this->assertMatchesRegularExpression('/<LandingCalm\s[^>]*v-if="bold"/', $welcome);
        $this->assertStringNotContainsString('LandingBold', $welcome);
        $this->assertFileDoesNotExist(resource_path('js/Components/Landing/Bold/LandingBold.vue'));
        $this->assertFileDoesNotExist(resource_path('js/Components/Landing/Bold/HalfCalculator.vue'));
    }

    /** Fehlerfix (Antwort 5): der Hauptknopf oben führt direkt zur Anmeldung, nicht an eine Stelle der Seite. */
    public function test_the_main_button_goes_straight_to_the_login(): void
    {
        $calm = $this->source('Components/Landing/Calm/LandingCalm.vue');

        $this->assertMatchesRegularExpression('/:href="startHref"[^>]*data-landing-cta>/', $calm);
        $this->assertStringContainsString("route('login') + (picked.value ? `?ref=start-\${picked.value}` : '')", $calm);
        $this->assertStringNotContainsString('href="#mitmachen"', $calm);
    }

    /** Vier Kacheln, der Rechner steckt in „Schneller werden“, die Wahl zählt als Quelle. */
    public function test_the_goal_picker_has_four_goals_and_the_calculator(): void
    {
        $picker = $this->source('Components/Landing/Calm/GoalPicker.vue');

        foreach (['anfangen', 'schneller', 'marathon', 'ultra'] as $goal) {
            $this->assertStringContainsString("    {$goal}: {", $picker);
        }
        $this->assertMatchesRegularExpression('/schneller: \{[^}]*calc: true/s', $picker);
        $this->assertStringContainsString('?ref=start-', $picker);

        $calc = $this->source('Components/Landing/Calm/QuickCalculator.vue');
        $this->assertStringContainsString("from '@/Composables/useVdot'", $calc, 'eine Stelle für den VDOT im Browser');
    }

    /** Werbung nennt Strava und WHOOP nicht, die Laufleiste ist weg. */
    public function test_no_strava_no_whoop_no_race_bar(): void
    {
        foreach (['LandingCalm.vue', 'GoalPicker.vue', 'QuickCalculator.vue'] as $file) {
            $vue = $this->source('Components/Landing/Calm/' . $file);
            $this->assertStringNotContainsStringIgnoringCase('strava', $vue, $file);
            $this->assertStringNotContainsStringIgnoringCase('whoop', $vue, $file);
            $this->assertStringNotContainsString('useRaceProgress', $vue, $file);
        }
    }

    /** Pflicht (Jan): App-Store-Abzeichen, alle Links im Fuß, die RepDB-Quelle. */
    public function test_the_footer_keeps_every_link_and_the_badge(): void
    {
        $calm = $this->source('Components/Landing/Calm/LandingCalm.vue');

        $this->assertStringContainsString('<AppStoreBadge', $calm);
        foreach (['/ratgeber', '/blog', '/faq', 'DONATE_URL', "route('privacy')", "route('terms')", "route('impressum')", 'RepDbCredit.url'] as $link) {
            $this->assertStringContainsString($link, $calm, $link);
        }
        $this->assertStringContainsString('v-if="showDonate"', $calm, 'Spenden nur im Browser');
    }
}
