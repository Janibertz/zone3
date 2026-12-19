<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\User;
use App\Services\Training\TrainingSetup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * „Dein Training“ unter Ich (Konzept 3, 19.12.2026): das lange
 * Athletenprofil ist in kleine Seiten aufgeteilt, Rad und Schwimmen stehen
 * nicht mehr unter Verbindungen, und eine Suche findet jede Einstellung.
 */
class TrainingSetupPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-16 12:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function athlete(array $profile = []): User
    {
        $user = User::factory()->onboarded()->create();
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.5, 'training_model' => 'polarized'] + $profile);

        return $user;
    }

    private function grid(): array
    {
        return [
            'monday'    => ['available' => true,  'duration_min' => 45],
            'tuesday'   => ['available' => true,  'duration_min' => 60, 'fixed' => ['type' => 'tempo_run', 'label' => 'Laufclub']],
            'wednesday' => ['available' => true,  'duration_min' => 45],
            'thursday'  => ['available' => false, 'duration_min' => 0],
            'friday'    => ['available' => true,  'duration_min' => 45],
            'saturday'  => ['available' => true,  'duration_min' => 60],
            'sunday'    => ['available' => true,  'duration_min' => 120],
        ];
    }

    public function test_every_page_opens(): void
    {
        $user = $this->athlete(['bike_enabled' => true, 'ftp' => 250, 'swim_css_sec' => 105]);

        foreach ([
            'more.week' => 'More/Training/Week', 'more.run' => 'More/Training/Run',
            'more.strength' => 'More/Training/Strength', 'more.bike' => 'More/Training/Bike',
            'more.swim' => 'More/Training/Swim',
        ] as $route => $component) {
            $this->actingAs($user)->get(route($route))
                ->assertOk()
                ->assertInertia(fn ($page) => $page->component($component));
        }
    }

    public function test_the_week_follows_the_grid(): void
    {
        $user = $this->athlete(['weekly_availability' => $this->grid()]);

        $overview = app(TrainingSetup::class)->overview($user);

        $this->assertSame(375, $overview['total_min']);
        $this->assertFalse($overview['days'][3]['available']);
        $this->assertSame(0, $overview['days'][3]['minutes']);
        $this->assertSame('Laufclub', $overview['days'][1]['fixed']['label']);
        $this->assertStringStartsWith('6 Tage', $overview['summary']);
        $this->assertStringContainsString('Laufclub Di', $overview['summary']);
        // Ohne Plan gibt es nur die Zeit, keine Farben.
        $this->assertFalse($overview['has_plan']);
        $this->assertNull($overview['days'][0]['parts']);
    }

    public function test_the_preview_with_a_plan_shows_before_and_after_without_a_model(): void
    {
        Http::fake();
        $user  = $this->athlete(['weekly_availability' => $this->grid()]);
        $event = Event::create(['user_id' => $user->id, 'name' => 'HM', 'event_date' => '2027-04-11', 'race_distance' => 'half_marathon', 'priority' => 'A', 'target_time_hours' => 1, 'target_time_minutes' => 35]);
        TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);

        $grid = $this->grid();
        $grid['thursday'] = ['available' => true, 'duration_min' => 45];

        $response = $this->actingAs($user)->postJson(route('more.week.preview'), ['availability' => $grid])
            ->assertOk();

        $this->assertTrue($response->json('before.has_plan'));
        $this->assertSame(375, $response->json('before.total_min'));
        $this->assertSame(420, $response->json('after.total_min'));
        $this->assertNotNull($response->json('after.days.3.parts'));
        // Nichts gespeichert, nichts gefragt.
        $this->assertFalse($user->runnerProfile->fresh()->weekly_availability['thursday']['available']);
        Http::assertNothingSent();
    }

    public function test_search_values_say_what_is_set(): void
    {
        $user = $this->athlete([
            'weekly_availability' => $this->grid(),
            'threshold_heart_rate' => 170, 'max_heart_rate' => 188,
            'strength_enabled' => true, 'strength_days_per_week' => 2, 'strength_experience' => 'beginner',
            'bike_enabled' => true, 'bike_max_per_week' => 2, 'ftp' => 250, 'bike_preferred_days' => ['saturday'],
            'swim_css_sec' => 105,
        ]);

        $values = TrainingSetup::searchValues($user, app(TrainingSetup::class)->overview($user));

        $this->assertSame('6:15 h', $values['week']);
        $this->assertSame('Di · Laufclub', $values['fixed']);
        $this->assertSame('Schwelle 170 · max 188', $values['pulse']);
        $this->assertSame('80/20', $values['model']);
        $this->assertSame('2× pro Woche', $values['strength']);
        $this->assertSame('Anfänger', $values['strength_level']);
        $this->assertSame('Ein · bis 2× pro Woche', $values['bike']);
        $this->assertSame('250 W', $values['ftp']);
        $this->assertSame('Sa', $values['bike_days']);
        $this->assertSame('1:45 /100 m', $values['swim']);
        $this->assertNotNull($values['threshold']);
    }

    public function test_ich_carries_ring_sports_and_search(): void
    {
        $user = $this->athlete(['bike_enabled' => true, 'ftp' => 250]);

        $this->actingAs($user)->get(route('more'))
            ->assertInertia(fn ($page) => $page
                ->has('overview.days', 7)
                ->where('sports.bike.on', true)
                ->where('sports.swim.on', false)
                ->where('search.ftp', '250 W'));
    }

    /** Alte Links auf das Athletenprofil landen beim Laufen. */
    public function test_the_old_athlete_section_redirects(): void
    {
        $user = $this->athlete();

        $this->actingAs($user)->get(route('profile.edit', ['section' => 'athlete']))
            ->assertRedirect(route('more.run'));
    }

    /** Rad und Schwimmen standen unter Verbindungen; dort sucht sie niemand. */
    public function test_the_profile_no_longer_carries_the_training_settings(): void
    {
        $user = $this->athlete();

        $this->actingAs($user)->get(route('profile.edit'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->missing('ftpSuggestion')
                ->missing('swimTempo')
                ->missing('runnerProfile'));

        $vue = file_get_contents(resource_path('js/Pages/Profile/Edit.vue'));
        $this->assertStringNotContainsString('profil-rad', $vue);
        $this->assertStringNotContainsString('profil-schwimmen', $vue);
        $this->assertStringNotContainsString('profil-kraft', $vue);
    }
}
