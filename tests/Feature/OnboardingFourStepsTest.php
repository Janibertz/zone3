<?php

namespace Tests\Feature;

use App\Http\Controllers\OnboardingController;
use App\Models\Activity;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Onboarding in vier Schritten: Ziel, Zeit, Uhr, Coach (05.12.2026).
 *
 * Die Seite fragt nur noch, was der erste Plan braucht. Diese Tests halten
 * fest, was der Server dafür annimmt und was er der Seite vorbelegt — und
 * dass ein zweiter Durchgang kein bestehendes Ziel verbiegt.
 */
class OnboardingFourStepsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-07 10:00:00'); // Montag
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function newUser(): User
    {
        return User::factory()->create(['onboarding_completed_at' => null]);
    }

    /**
     * Jede Anfrage mit frisch geladenem Konto, wie im Betrieb: dasselbe
     * Objekt über mehrere Anfragen trüge geladene Beziehungen (kein Profil,
     * kein Plan) von einer zur nächsten.
     */
    private function as(User $user): static
    {
        return $this->actingAs($user->fresh());
    }

    private function race(array $overrides = []): array
    {
        return array_merge([
            'race_distance' => 'half_marathon',
            'distance_km'   => 21.0975,
            'race_date'     => '2027-04-11',
        ], $overrides);
    }

    private function grid(array $open = ['monday', 'wednesday', 'friday', 'saturday']): array
    {
        $grid = [];
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
            $on = in_array($day, $open, true);
            $grid[$day] = ['available' => $on, 'duration_min' => $on ? ($day === 'saturday' ? 90 : 60) : 0];
        }

        return $grid;
    }

    private function prefill(User $user): array
    {
        $prefill = null;
        $this->as($user)->get(route('onboarding'))
            ->assertInertia(function (AssertableInertia $page) use (&$prefill) {
                $prefill = $page->toArray()['props']['prefill'];
            });

        return $prefill;
    }

    // ── Ziel ──────────────────────────────────────────────────────────────

    public function test_a_race_needs_no_target_time(): void
    {
        $user = $this->newUser();

        $this->as($user)->postJson(route('onboarding.goal'), $this->race([
            'target_time_hours' => null, 'target_time_minutes' => null,
        ]))->assertOk();

        $event = Event::where('user_id', $user->id)->sole();
        $this->assertSame('Halbmarathon April 2027', $event->name);
        $this->assertEmpty($event->target_minutes, 'Ohne Zielzeit gibt es keine Zielminuten');
        $this->assertNull($event->target_pace_seconds, 'und keine Zielpace');

        $goal = $this->prefill($user)['goal'];
        $this->assertFalse($goal['open']);
        $this->assertNull($goal['target_time_hours'], 'Die Seite zeigt „keine“, nicht 0:00');
        $this->assertSame('2027-04-11', $goal['race_date']);
    }

    public function test_a_target_time_comes_back_as_it_was_entered(): void
    {
        $user = $this->newUser();

        $this->as($user)->postJson(route('onboarding.goal'), $this->race([
            'target_time_hours' => 1, 'target_time_minutes' => 35,
        ]))->assertOk();

        $goal = $this->prefill($user)['goal'];
        $this->assertSame(1, $goal['target_time_hours']);
        $this->assertSame(35, $goal['target_time_minutes']);
    }

    /** Die drei Ziele ohne Rennen sind die bestehenden Ausrichtungen. */
    public function test_the_three_goals_without_a_race_are_open_goals(): void
    {
        foreach (['speed' => '5km', 'maintain' => null, 'base' => null] as $focus => $distance) {
            $user = $this->newUser();

            $this->as($user)->postJson(route('onboarding.goal'), [
                'goal_type' => 'open', 'open_focus' => $focus, 'race_distance' => $distance, 'open_test' => true,
            ])->assertOk();

            $event = Event::where('user_id', $user->id)->sole();
            $this->assertTrue($event->isOpen());
            $this->assertSame($focus, $event->open_focus);
            if ($distance) {
                $this->assertSame($distance, $event->race_distance);
            }

            $goal = $this->prefill($user)['goal'];
            $this->assertTrue($goal['open']);
            $this->assertSame($focus, $goal['open_focus']);
            $this->assertNull($goal['race_date'], 'Das Blockende ist kein Renndatum');
        }
    }

    public function test_changing_your_mind_in_the_same_run_changes_the_one_goal(): void
    {
        $user = $this->newUser();

        $this->as($user)->postJson(route('onboarding.goal'), $this->race())->assertOk();
        $this->as($user)->postJson(route('onboarding.goal'), ['goal_type' => 'open', 'open_focus' => 'maintain'])->assertOk();

        $event = Event::where('user_id', $user->id)->sole();
        $this->assertTrue($event->isOpen(), 'Erst Rennen, dann zurück und „Fit bleiben“: ein Ziel, kein zweites');

        $this->as($user)->postJson(route('onboarding.goal'), $this->race(['race_distance' => '10km', 'distance_km' => 10]))->assertOk();

        $event = Event::where('user_id', $user->id)->sole();
        $this->assertFalse($event->isOpen());
        $this->assertSame('10 km April 2027', $event->name, 'Der Name des offenen Ziels bleibt nicht am Rennen kleben');
    }

    public function test_the_automatic_name_follows_distance_and_date(): void
    {
        $user = $this->newUser();

        $this->as($user)->postJson(route('onboarding.goal'), $this->race())->assertOk();
        $this->as($user)->postJson(route('onboarding.goal'), $this->race([
            'race_distance' => 'marathon', 'distance_km' => 42.195, 'race_date' => '2027-09-26',
        ]))->assertOk();

        $this->assertSame('Marathon September 2027', Event::where('user_id', $user->id)->sole()->name);
    }

    // ── Einrichtung wiederholen ───────────────────────────────────────────

    public function test_repeating_the_setup_without_a_plan_shows_the_next_race_and_keeps_its_name(): void
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        $race = Event::create([
            'user_id' => $user->id, 'name' => 'HAJ Hannover', 'event_date' => '2027-04-11', 'goal_type' => 'race',
            'race_distance' => 'half_marathon', 'priority' => 'A', 'target_time_hours' => 1, 'target_time_minutes' => 29,
        ]);

        $this->as($user)->post(route('onboarding.reset'))->assertRedirect(route('onboarding'));

        $prefill = $this->prefill($user);
        $this->assertFalse($prefill['has_plan']);
        $this->assertSame('half_marathon', $prefill['goal']['race_distance']);
        $this->assertSame(29, $prefill['goal']['target_time_minutes']);

        // Die Seite schickt keinen Namen mehr — der eigene bleibt.
        $this->as($user)->postJson(route('onboarding.goal'), $this->race([
            'target_time_hours' => 1, 'target_time_minutes' => 25,
        ]))->assertOk();

        $race->refresh();
        $this->assertSame(1, Event::where('user_id', $user->id)->count());
        $this->assertSame('HAJ Hannover', $race->name);
        $this->assertSame(25, (int) $race->target_time_minutes);
    }

    public function test_an_existing_race_is_never_turned_into_a_goal_without_a_race(): void
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        $race = Event::create([
            'user_id' => $user->id, 'name' => 'HAJ Hannover', 'event_date' => '2027-04-11', 'goal_type' => 'race',
            'race_distance' => 'half_marathon', 'priority' => 'A', 'target_time_hours' => 1, 'target_time_minutes' => 29,
        ]);

        $this->as($user)->post(route('onboarding.reset'));
        $this->as($user)->postJson(route('onboarding.goal'), ['goal_type' => 'open', 'open_focus' => 'maintain'])->assertOk();

        $race->refresh();
        $this->assertSame('race', $race->goal_type, 'Das eingetragene Rennen bleibt ein Rennen');
        $this->assertSame('HAJ Hannover', $race->name);
        $this->assertSame('2027-04-11', $race->event_date->toDateString());
        $this->assertSame(2, Event::where('user_id', $user->id)->count(), 'Das neue Ziel steht daneben');

        // Das neue Ziel gehört jetzt zu diesem Durchgang: noch einmal ändern legt kein drittes an.
        $this->as($user)->postJson(route('onboarding.goal'), ['goal_type' => 'open', 'open_focus' => 'base'])->assertOk();
        $this->assertSame(2, Event::where('user_id', $user->id)->count());
        $this->assertSame('base', Event::where('user_id', $user->id)->where('goal_type', 'open')->sole()->open_focus);
    }

    public function test_with_a_running_plan_the_setup_does_not_touch_the_goal(): void
    {
        $user = User::factory()->create(['onboarding_completed_at' => now()]);
        $race = Event::create([
            'user_id' => $user->id, 'name' => 'HAJ Hannover', 'event_date' => '2027-04-11', 'goal_type' => 'race',
            'race_distance' => 'half_marathon', 'priority' => 'A', 'target_time_hours' => 1, 'target_time_minutes' => 29,
        ]);
        TrainingPlan::create(['user_id' => $user->id, 'event_id' => $race->id, 'sessions' => [], 'is_active' => true]);

        $this->as($user)->post(route('onboarding.reset'));

        $prefill = $this->prefill($user);
        $this->assertTrue($prefill['has_plan'], 'Die Seite lässt den Ziel-Schritt dann weg');
        $this->assertNull($prefill['goal']);
        $this->assertFalse($prefill['first_plan']);

        $this->as($user)->post(route('onboarding.complete'))->assertRedirect(route('dashboard'));
        $this->assertSame(1, Event::where('user_id', $user->id)->count());
    }

    // ── Zeit ──────────────────────────────────────────────────────────────

    public function test_the_time_step_saves_the_grid_and_the_starting_volume(): void
    {
        $user = $this->newUser();

        $this->as($user)->postJson(route('onboarding.availability'), [
            'availability' => $this->grid(), 'starting_volume' => 'upto10',
        ])->assertOk();

        $profile = RunnerProfile::where('user_id', $user->id)->sole();
        $this->assertSame(8, (int) $profile->starting_weekly_km);
        $this->assertSame('2026-12-07', Carbon::parse($profile->starting_weekly_km_on)->toDateString());
        $this->assertSame(90, $profile->weekly_availability['saturday']['duration_min']);

        $prefill = $this->prefill($user);
        $this->assertSame('upto10', $prefill['starting_volume']);
        $this->assertSame(60, $prefill['availability']['monday']['duration_min']);
    }

    public function test_not_running_yet_is_an_answer_and_comes_back(): void
    {
        $user = $this->newUser();

        $this->as($user)->postJson(route('onboarding.availability'), [
            'availability' => $this->grid(), 'starting_volume' => 'none',
        ])->assertOk();

        $this->assertSame(0, (int) RunnerProfile::where('user_id', $user->id)->sole()->starting_weekly_km);
        $this->assertSame('none', $this->prefill($user)['starting_volume']);
    }

    /** Das Profil schickt den Startumfang nicht mit — ein späteres Speichern löscht ihn nicht. */
    public function test_saving_the_grid_without_the_question_keeps_the_answer(): void
    {
        $user = $this->newUser();

        $this->as($user)->postJson(route('onboarding.availability'), ['availability' => $this->grid(), 'starting_volume' => '10to25'])->assertOk();
        $this->as($user)->postJson(route('onboarding.availability'), ['availability' => $this->grid(['tuesday', 'sunday'])])->assertOk();

        $this->assertSame(18, (int) RunnerProfile::where('user_id', $user->id)->sole()->starting_weekly_km);
    }

    public function test_an_unknown_volume_is_rejected(): void
    {
        $this->as($this->newUser())->postJson(route('onboarding.availability'), [
            'availability' => $this->grid(), 'starting_volume' => 'viel',
        ])->assertStatus(422)->assertJsonValidationErrors('starting_volume');
    }

    public function test_with_runs_in_the_account_the_page_does_not_ask_for_the_volume(): void
    {
        $user = $this->newUser();
        $this->assertFalse($this->prefill($user)['has_runs']);

        Activity::create([
            'user_id' => $user->id, 'strava_id' => 9001, 'name' => 'Lauf', 'type' => 'Run', 'source' => 'garmin',
            'start_date' => now()->subWeeks(3), 'distance' => 8000, 'moving_time' => 2700, 'elapsed_time' => 2700,
        ]);

        $this->assertTrue($this->prefill($user)['has_runs']);
    }

    // ── Uhr: aus einer Bestzeit schätzen ──────────────────────────────────

    public function test_a_best_time_becomes_threshold_and_heart_rates(): void
    {
        $user = $this->newUser();

        $estimate = $this->as($user)->postJson(route('onboarding.estimate-profile'), [
            'age' => 35, 'race_distance' => '10km', 'race_time' => '50:00',
        ])->assertOk()->json();

        $this->assertEquals(OnboardingController::estimateFromRace(35, '10km', '50:00'), $estimate);
        $this->assertMatchesRegularExpression('/^\d:\d{2}$/', $estimate['threshold_speed']);

        // Die Seite sichert genau diese Antwort.
        $this->as($user)->postJson(route('onboarding.profile'), $estimate)->assertOk();

        $this->assertSame($estimate['threshold_speed'], $this->prefill($user)['threshold']);
    }

    public function test_a_time_that_fits_another_distance_asks_for_it(): void
    {
        $response = $this->as($this->newUser())->postJson(route('onboarding.estimate-profile'), [
            'age' => 35, 'race_distance' => 'half_marathon', 'race_time' => '22:30',
        ])->assertStatus(422);

        $this->assertSame('5km', $response->json('suggestion'));
        $this->assertSame('22:30 für einen Halbmarathon? Meintest du 5 km?', $response->json('errors.race_time.0'));
    }

    public function test_a_very_slow_time_is_not_called_a_mistake(): void
    {
        $response = $this->as($this->newUser())->postJson(route('onboarding.estimate-profile'), [
            'age' => 52, 'race_distance' => '5km', 'race_time' => '55:00',
        ])->assertStatus(422);

        $this->assertNull($response->json('suggestion'));
        $this->assertStringContainsString('Lass die Bestzeit einfach weg', $response->json('errors.race_time.0'));
    }

    public function test_a_time_in_the_wrong_format_says_how(): void
    {
        $this->as($this->newUser())->postJson(route('onboarding.estimate-profile'), [
            'age' => 35, 'race_distance' => '10km', 'race_time' => 'schnell',
        ])->assertStatus(422)
            ->assertJsonPath('errors.race_time.0', 'Trag deine Zeit in Minuten ein, z. B. 55, oder als 1:45:00.');
    }

    /** Prüfer, 01.01.2027: „55:75“ fiel durch das Muster und hieß „passt nicht zur Strecke“. */
    public function test_a_time_with_sixty_seconds_or_more_says_how(): void
    {
        foreach (['55:75', '1:75:00', '5599'] as $typed) {
            $this->as($this->newUser())->postJson(route('onboarding.estimate-profile'), [
                'age' => 35, 'race_distance' => '10km', 'race_time' => $typed,
            ])->assertStatus(422)
                ->assertJsonPath('errors.race_time.0', 'Trag deine Zeit in Minuten ein, z. B. 55, oder als 1:45:00.');
        }
    }

    /**
     * Jan am 01.01.2027: bei 10 km „55“ getippt, zurück kam „Bitte die Zeit als
     * h:mm:ss oder mm:ss eingeben“ („Das versteht ein User auch nicht.“). Eine
     * Zahl ohne Doppelpunkt sind Minuten; beim Halbmarathon und Marathon ist
     * „1:45“ eine Stunde und 45 Minuten, nicht 105 Sekunden.
     */
    public function test_a_bare_number_counts_as_minutes(): void
    {
        $user = $this->newUser();
        $same = fn (string $distance, string $typed, string $meant) => $this->assertSame(
            $this->as($user)->postJson(route('onboarding.estimate-profile'), ['age' => 35, 'race_distance' => $distance, 'race_time' => $meant])->assertOk()->json(),
            $this->as($user)->postJson(route('onboarding.estimate-profile'), ['age' => 35, 'race_distance' => $distance, 'race_time' => $typed])->assertOk()->json(),
            "{$typed} über {$distance} sollte {$meant} sein",
        );

        $same('10km', '55', '55:00');
        $same('10km', ' 55 ', '55:00');
        $same('5km', '25', '25:00');
        $same('half_marathon', '105', '1:45:00');
        $same('half_marathon', '1:45', '1:45:00');
        $same('marathon', '4', '4:00:00');
        $same('marathon', '3.45', '3:45:00');
        $same('10km', '5545', '55:45');
        $same('half_marathon', '14500', '1:45:00');
        $same('5km', '24.30', '24:30');
    }

    // ── Coach und Abschluss ───────────────────────────────────────────────

    public function test_the_coach_step_needs_the_consent(): void
    {
        $user  = $this->newUser();
        $coach = \App\Models\Coach::first() ?? \App\Models\Coach::create([
            'name' => 'Max', 'slug' => 'max', 'specialty' => 'companion', 'tagline' => 'Schritt für Schritt.',
            'description' => 'Ruhig und verlässlich.', 'personality_prompt' => 'Ruhig.', 'avatar_color' => 'emerald', 'avatar_initials' => 'MX',
        ]);

        $this->as($user)->postJson(route('onboarding.coach'), ['coach_id' => $coach->id])
            ->assertStatus(422)->assertJsonValidationErrors('ai_consent');

        $this->as($user)->postJson(route('onboarding.coach'), ['coach_id' => $coach->id, 'ai_consent' => true])->assertOk();

        $user->refresh();
        $this->assertSame($coach->id, $user->coach_id);
        $this->assertNotNull($user->ai_coach_consent_at);
    }

    public function test_a_new_account_is_told_that_its_first_plan_comes_next(): void
    {
        $user = $this->newUser();

        $prefill = $this->prefill($user);
        $this->assertTrue($prefill['first_plan']);
        $this->assertFalse($prefill['has_plan']);
        $this->assertNull($prefill['goal']);
        $this->assertNull($prefill['availability']);
        $this->assertNull($prefill['starting_volume']);
        $this->assertNull($prefill['threshold']);
    }

    /** App geschlossen, später neu angemeldet: das Ziel steht wieder da und wird geändert, nicht verdoppelt. */
    public function test_coming_back_in_a_new_session_shows_the_goal_and_does_not_duplicate_it(): void
    {
        $user = $this->newUser();

        $this->as($user)->postJson(route('onboarding.goal'), $this->race(['target_time_hours' => 1, 'target_time_minutes' => 35]))->assertOk();
        $this->flushSession();

        $goal = $this->prefill($user)['goal'];
        $this->assertSame('half_marathon', $goal['race_distance']);
        $this->assertSame(35, $goal['target_time_minutes']);

        $this->flushSession();
        $this->as($user)->postJson(route('onboarding.goal'), $this->race(['target_time_hours' => 1, 'target_time_minutes' => 40]))->assertOk();

        $this->assertSame(40, (int) Event::where('user_id', $user->id)->sole()->target_time_minutes);
    }

    /** Geht die Session unterwegs verloren (Rückweg von der Uhr in Safari), findet der Abschluss das Ziel trotzdem. */
    public function test_finishing_finds_the_goal_even_without_the_session(): void
    {
        $user = $this->newUser();

        $this->as($user)->postJson(route('onboarding.goal'), $this->race())->assertOk();
        $event = Event::where('user_id', $user->id)->sole();

        $this->flushSession();

        $this->as($user)->post(route('onboarding.complete'))
            ->assertRedirect(route('plan.first', ['event' => $event->id, 'neu' => 1]));
    }
}
