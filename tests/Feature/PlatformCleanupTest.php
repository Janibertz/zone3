<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Paket 5 der Plattform-Analyse (04.12.2026): was niemand mehr aufruft oder
 * liest, ist weg — und soll nicht still zurückkommen.
 */
class PlatformCleanupTest extends TestCase
{
    use RefreshDatabase;

    private function props(string $uri, ?User $user = null): array
    {
        $response = $user ? $this->actingAs($user)->get($uri) : $this->get($uri);
        $response->assertOk();

        return $response->viewData('page')['props'];
    }

    // ── Versionen (B19) ──────────────────────────────────────────────────

    public function test_the_public_start_page_does_not_name_its_versions(): void
    {
        // Laravel- und PHP-Version standen im HTML der Startseite — für
        // jeden lesbar, auch für jemanden, der nach bekannten Lücken sucht.
        $response = $this->get('/');
        $response->assertOk();

        $props = $response->viewData('page')['props'];
        $this->assertArrayNotHasKey('laravelVersion', $props);
        $this->assertArrayNotHasKey('phpVersion', $props);

        $html = $response->getContent();
        $this->assertStringNotContainsString(app()->version(), $html);
        $this->assertStringNotContainsString(PHP_VERSION, $html);
    }

    // ── Heute rechnet nichts, was die Seite nicht liest (B21) ────────────

    public function test_today_sends_nothing_the_page_does_not_read(): void
    {
        $user  = User::factory()->create(['onboarding_completed_at' => now()]);
        $props = $this->props('/dashboard', $user);

        foreach (['suggestions', 'stravaAccount', 'canLogin', 'canRegister', 'laravelVersion', 'phpVersion'] as $gone) {
            $this->assertArrayNotHasKey($gone, $props, "{$gone} wurde berechnet, aber von Heute nie gelesen");
        }

        // Allgemein: jeder Wert, den die Route schickt, kommt in der Seite
        // vor. Was alle Seiten bekommen (auth, flash …), steht in einer
        // zweiten Seite genauso und zählt hier nicht.
        $shared = array_keys($this->props('/mehr', $user));
        $page   = file_get_contents(resource_path('js/Pages/Dashboard.vue'));
        $unread = [];

        foreach (array_diff(array_keys($props), $shared) as $key) {
            if (! preg_match('/\b' . preg_quote($key, '/') . '\b/', $page)) {
                $unread[] = $key;
            }
        }

        $this->assertSame([], $unread, 'Die Dashboard-Route schickt Werte, die Dashboard.vue nicht liest.');
    }

    // ── Routen ohne Aufrufer ─────────────────────────────────────────────

    public function test_routes_nobody_calls_are_gone(): void
    {
        // Zwei davon riefen ein Modell: „Anpassen“ einer Planeinheit nach
        // Tagesform bzw. härter/leichter. Die Oberfläche benutzt dafür seit
        // dem Coach-Vorschlag andere Wege.
        foreach ([
            'training-sessions.adjust', 'training-sessions.adjust-intensity',
            'wellbeing.status', 'wellbeing.latest',
            'goals.index', 'goals.store', 'goals.destroy',
        ] as $name) {
            $this->assertFalse(Route::has($name), "Route {$name} hat keinen Aufrufer und sollte weg sein");
        }
    }

    public function test_the_old_coach_chat_without_tools_is_gone(): void
    {
        // `chatWithCoach()` hatte keinen Aufrufer, las Strava-Läufe ohne den
        // Filter des neuen Coaches und benutzte eine Variable, die es nicht gab.
        $this->assertFalse(method_exists(\App\Services\AI\CoachChatService::class, 'chatWithCoach'));
    }

    public function test_the_old_goal_model_is_gone(): void
    {
        // Ziele hatten seit Monaten keine Oberfläche; gelesen hat sie nur
        // noch der Tagesvorschlag, für die Zeile „Kein aktives Ziel." (Jan,
        // 04.12.2026: weg damit). Ein Ziel ist heute ein Event.
        $this->assertFalse(class_exists(\App\Models\Goal::class));
        $this->assertFalse(class_exists(\App\Services\ProgressService::class));
        $this->assertFalse(method_exists(User::class, 'goals'));
        $this->assertFalse(Schema::hasTable('goals'));
    }

    public function test_the_daily_message_columns_are_gone(): void
    {
        // Der tägliche KI-Spruch steht seit dem 28.10.2026 nicht mehr auf
        // Heute; die Spalten blieben, bis niemand mehr hineinschrieb.
        $this->assertFalse(Schema::hasColumn('runner_profiles', 'daily_message'));
        $this->assertFalse(Schema::hasColumn('runner_profiles', 'daily_message_date'));

        // Und ein Profil lässt sich weiter anlegen und speichern.
        $user = User::factory()->create();
        $profile = \App\Models\RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.75]);
        $profile->update(['today_recommendation' => null]);
        $this->assertSame(4.75, (float) $profile->fresh()->threshold_speed);
    }
}
