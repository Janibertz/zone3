<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\TrainingSession;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Teilen-Bild „Mit Details“ (Jan, 30.12.2026): das Bild zeichnet der Browser,
 * der Server liefert nur die Daten der Aktivität und dem Blatt der Einheit
 * die Aktivität dazu.
 */
class ShareDetailImageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-30 09:00:00');
        Queue::fake();
        $this->withoutVite();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function aRun(User $user, array $overrides = []): Activity
    {
        return Activity::create(array_merge([
            'user_id'       => $user->id,
            'source'        => Activity::SOURCE_GARMIN,
            'garmin_activity_id' => 4711,
            'name'          => 'Morgenlauf',
            'type'          => 'Run',
            'distance'      => 7530,
            'moving_time'   => 2252,
            'elapsed_time'  => 2300,
            'average_speed' => 7530 / 2252,
            'average_heartrate' => 156,
            'start_date'    => Carbon::parse('2026-12-29 07:12:00'),
            'weather'       => ['temp_c' => 7.6, 'description' => 'bewölkt'],
            'laps'          => [['distance' => 1000, 'moving_time' => 300, 'average_speed' => 3.33]],
        ], $overrides));
    }

    public function test_the_owner_gets_the_data_for_the_image(): void
    {
        $user = User::factory()->onboarded()->create();
        $activity = $this->aRun($user);
        $session = TrainingSession::create([
            'user_id' => $user->id, 'planned_date' => '2026-12-29', 'type' => 'easy_run', 'intensity' => 'low',
            'title' => 'Lockerer Lauf', 'status' => 'completed', 'activity_id' => $activity->id,
        ]);

        $res = $this->actingAs($user)->getJson(route('activities.share-detail', $activity))->assertOk();

        $res->assertJsonPath('activity.name', 'Morgenlauf')
            ->assertJsonPath('activity.weather.temp_c', 8)
            ->assertJsonPath('activity.weather.description', 'bewölkt')
            ->assertJsonPath('activity.start_date', '2026-12-29 07:12:00')
            ->assertJsonPath('activity.laps.0.distance', 1000)
            ->assertJsonPath('linkedSession.id', $session->id)
            ->assertJsonPath('linkedSession.title', 'Lockerer Lauf');
        $this->assertArrayHasKey('execution', $res->json());
        $this->assertArrayHasKey('chart', $res->json());
    }

    public function test_nobody_else_gets_it(): void
    {
        $activity = $this->aRun(User::factory()->onboarded()->create());

        $this->actingAs(User::factory()->onboarded()->create())
            ->getJson(route('activities.share-detail', $activity))
            ->assertForbidden();
    }

    public function test_without_a_temperature_there_is_no_weather(): void
    {
        $user = User::factory()->onboarded()->create();
        $activity = $this->aRun($user, ['weather' => ['description' => 'sonnig']]);

        $this->actingAs($user)->getJson(route('activities.share-detail', $activity))
            ->assertOk()->assertJsonPath('activity.weather', null);
    }

    public function test_the_session_sheet_names_the_activity_only_once_done(): void
    {
        $user = User::factory()->onboarded()->create();
        $activity = $this->aRun($user);
        $done = TrainingSession::create([
            'user_id' => $user->id, 'planned_date' => '2026-12-29', 'type' => 'easy_run', 'intensity' => 'low',
            'title' => 'Lockerer Lauf', 'status' => 'completed', 'activity_id' => $activity->id,
            'distance_km' => 7.5, 'duration_min' => 38,
        ]);
        $planned = TrainingSession::create([
            'user_id' => $user->id, 'planned_date' => '2026-12-31', 'type' => 'easy_run', 'intensity' => 'low',
            'title' => 'Lockerer Lauf', 'status' => 'planned', 'distance_km' => 8, 'duration_min' => 45,
        ]);

        $this->actingAs($user)->getJson(route('shares.sheet', $done))
            ->assertOk()->assertJsonPath('activity_id', $activity->id);
        $this->actingAs($user)->getJson(route('shares.sheet', $planned))
            ->assertOk()->assertJsonPath('activity_id', null);
    }

    public function test_the_activity_page_carries_the_weather(): void
    {
        $user = User::factory()->onboarded()->create();
        $activity = $this->aRun($user);

        $this->actingAs($user)->get(route('activities.show', $activity))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('activity.weather.temp_c', 8));
    }
}
