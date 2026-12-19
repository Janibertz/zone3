<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Redesign Paket 3 (28.10.2026): „Mehr" ist eine Seite, und die Rennen
 * zeigen am nächsten Rennen Ziel, Prognose und Pace. Seit Dezember 2026
 * heißt die Seite „Ich“; Einstellungen und Hilfe stehen eine Ebene tiefer.
 */
class MorePageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-28 12:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** „Ich“ zeigt Form, Ziel und Monat; was man einstellt, steht eine Ebene tiefer. */
    public function test_ich_shows_form_goal_and_month(): void
    {
        $user = User::factory()->onboarded()->create(['strava_allowed' => true]);
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.2, 'training_model' => 'polarized']);
        Event::create(['user_id' => $user->id, 'name' => 'HM', 'event_date' => '2027-04-11', 'race_distance' => 'half_marathon', 'priority' => 'A', 'target_time_hours' => 1, 'target_time_minutes' => 29]);
        Activity::create(['user_id' => $user->id, 'name' => 'Lauf', 'type' => 'Run', 'source' => 'file', 'file_start' => 1, 'start_date' => '2026-10-12 08:00', 'distance' => 10400, 'moving_time' => 3200, 'elapsed_time' => 3200]);
        Activity::create(['user_id' => $user->id, 'name' => 'Trail', 'type' => 'TrailRun', 'source' => 'file', 'file_start' => 2, 'start_date' => '2026-10-20 08:00', 'distance' => 8200, 'moving_time' => 3200, 'elapsed_time' => 3200]);
        // Zählt nicht: Rad, und ein Lauf aus dem Vormonat.
        Activity::create(['user_id' => $user->id, 'name' => 'Rad', 'type' => 'Ride', 'source' => 'file', 'file_start' => 3, 'start_date' => '2026-10-21 08:00', 'distance' => 30000, 'moving_time' => 3600, 'elapsed_time' => 3600]);
        Activity::create(['user_id' => $user->id, 'name' => 'Alt', 'type' => 'Run', 'source' => 'file', 'file_start' => 4, 'start_date' => '2026-09-30 08:00', 'distance' => 5000, 'moving_time' => 1600, 'elapsed_time' => 1600]);

        $this->actingAs($user)->get(route('more'))
            ->assertInertia(fn ($page) => $page
                ->component('More')
                ->where('summary.threshold', '4:12')
                ->where('summary.form.label', 'Halbmarathon')
                ->has('summary.form.time')
                ->where('summary.goal.open', false)
                ->where('summary.goal.days', 165)
                ->where('summary.goal.line', 'Halbmarathon, 11. April')
                ->where('summary.month.label', 'Oktober')
                ->where('summary.month.km', 18.6)
                ->where('summary.month.runs', 2)
                ->where('summary.devices.strava', false)
                // Der Stand der Einstellungen steht nicht mehr hier.
                ->missing('summary.telegram')
                ->missing('summary.model'));
    }

    public function test_ich_without_goal_and_without_runs(): void
    {
        $user = User::factory()->onboarded()->create();

        $this->actingAs($user)->get(route('more'))
            ->assertInertia(fn ($page) => $page
                ->where('summary.goal', null)
                ->where('summary.form', null)
                ->where('summary.month.km', 0)
                ->where('summary.month.runs', 0));
    }

    /** Ein Ziel ohne Rennen zählt bis zum Blockende. */
    public function test_ich_shows_an_open_goal_until_the_end_of_the_block(): void
    {
        $user = User::factory()->onboarded()->create();
        $event = Event::create(['user_id' => $user->id] + Event::openAttributes('maintain', null, true));
        \App\Models\TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);

        $this->actingAs($user)->get(route('more'))
            ->assertInertia(fn ($page) => $page
                ->where('summary.goal.open', true)
                ->where('summary.goal.days', $event->fresh()->days_until)
                ->where('summary.goal.line', 'Fit bleiben · bis zum 5-km-Test'));
    }

    public function test_settings_show_what_is_set_up(): void
    {
        $user = User::factory()->onboarded()->create(['push_notifications_enabled' => true, 'wellbeing_reminder_time' => '07:30:00']);
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.2, 'training_model' => 'polarized']);

        $this->actingAs($user)->get(route('more.settings'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('More/Settings')
                ->where('values.model', '80/20')
                ->where('values.threshold', '4:12')
                ->where('summary.telegram', false)
                ->where('summary.calendar', false)
                ->where('summary.push', true)
                ->where('summary.reminder', '07:30'));
    }

    public function test_help_page_opens(): void
    {
        $this->actingAs(User::factory()->onboarded()->create())->get(route('more.help'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('More/Help'));
    }

    public function test_coros_row_only_when_enabled_on_the_server(): void
    {
        $user = User::factory()->onboarded()->create();

        config(['services.coros.enabled' => false]);
        $this->actingAs($user)->get(route('more'))
            ->assertInertia(fn ($page) => $page->where('summary.devices.coros', null));

        config(['services.coros.enabled' => true]);
        $this->actingAs($user)->get(route('more'))
            ->assertInertia(fn ($page) => $page->where('summary.devices.coros', false));
    }

    public function test_devices_page_shows_the_tiles_data(): void
    {
        $user = User::factory()->onboarded()->create(['strava_allowed' => false]);

        $this->actingAs($user)->get(route('more.devices'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('More/Devices')
                ->where('devices.garmin', false)
                ->where('devices.strava', null)
                ->where('devices.apple_health', false));
    }

    public function test_races_carry_target_prediction_and_pace_in_seconds(): void
    {
        $user = User::factory()->onboarded()->create();
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 4.2]);
        Event::create(['user_id' => $user->id, 'name' => 'HM', 'event_date' => '2027-04-11', 'race_distance' => 'half_marathon', 'priority' => 'A', 'target_time_hours' => 1, 'target_time_minutes' => 29]);

        $this->actingAs($user)->get(route('events.index'))
            ->assertInertia(fn ($page) => $page
                ->component('Events/Index')
                ->where('events.0.target_seconds', 89 * 60)
                ->where('events.0.target_pace', '4:13')
                ->where('events.0.predicted_seconds', fn ($s) => $s > 4000 && $s < 7000)
                ->where('events.0.result_seconds', null));
    }
}
