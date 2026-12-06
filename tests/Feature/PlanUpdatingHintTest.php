<?php

namespace Tests\Feature;

use App\Jobs\RegeneratePlanJob;
use App\Models\Event;
use App\Models\TrainingPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Der Hinweis auf der Planseite (Jan, 06.12.2026): vorher stand bei jeder
 * Vormerkung „Neue Aktivität importiert — der Coach sollte den Plan neu
 * berechnen“ mit einem Knopf, auch wenn die Vormerkung aus „Deine Woche“ kam
 * und erst am Sonntag abgearbeitet wird. Jetzt nur noch „Dein Plan wird
 * angepasst“, solange wirklich gerechnet wird. Und /diagnose zeigt, seit
 * wann ein Plan vorgemerkt ist.
 */
class PlanUpdatingHintTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'diagnose-token-fuer-tests-mindestens-32-zeichen';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-06 09:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function activePlan(User $user): TrainingPlan
    {
        $event = Event::create([
            'user_id' => $user->id, 'name' => 'Halbmarathon Hannover', 'event_date' => '2027-04-11',
            'race_distance' => 'half_marathon', 'priority' => 'A',
            'target_time_hours' => 1, 'target_time_minutes' => 29,
        ]);

        return TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);
    }

    public function test_a_bare_flag_shows_no_hint(): void
    {
        $user = User::factory()->onboarded()->create();
        $plan = $this->activePlan($user);
        $plan->update(['needs_plan_update' => true]);

        $this->actingAs($user)->get(route('events.plan.show', $plan->event_id))
            ->assertInertia(fn ($page) => $page->where('plan.needs_plan_update', true)->where('plan.updating', false));
    }

    public function test_a_request_shows_the_hint_until_the_job_ends(): void
    {
        Queue::fake();
        $user = User::factory()->onboarded()->create();
        $plan = $this->activePlan($user);

        RegeneratePlanJob::request($user->id, RegeneratePlanJob::REASON_SETTINGS);

        $this->assertTrue(RegeneratePlanJob::isUpdating($user->id));
        $this->actingAs($user)->get(route('events.plan.show', $plan->event_id))
            ->assertInertia(fn ($page) => $page->where('plan.updating', true));

        // Der Job endet (hier: der Plan ist nicht mehr aktiv, nichts zu tun).
        $plan->update(['is_active' => false]);
        app()->call([new RegeneratePlanJob($user->id, RegeneratePlanJob::REASON_SETTINGS), 'handle']);

        $this->assertFalse(RegeneratePlanJob::isUpdating($user->id));
    }

    public function test_the_hint_expires_on_its_own(): void
    {
        Queue::fake();
        $user = User::factory()->onboarded()->create();
        $this->activePlan($user);

        RegeneratePlanJob::request($user->id, RegeneratePlanJob::REASON_SETTINGS);
        $this->travel(21)->minutes();

        $this->assertFalse(RegeneratePlanJob::isUpdating($user->id));
    }

    public function test_the_flag_remembers_since_when(): void
    {
        $user = User::factory()->onboarded()->create();
        $plan = $this->activePlan($user);
        $this->assertNull($plan->needs_plan_update_at);

        $plan->update(['needs_plan_update' => true]);
        $this->assertSame('2026-12-06 09:00:00', $plan->fresh()->needs_plan_update_at->format('Y-m-d H:i:s'));

        $plan->update(['needs_plan_update' => false]);
        $this->assertNull($plan->fresh()->needs_plan_update_at);

        Queue::fake();
        RegeneratePlanJob::request($user->id, RegeneratePlanJob::REASON_SETTINGS);
        $this->assertNotNull($plan->fresh()->needs_plan_update_at);
    }

    public function test_diagnose_shows_flag_and_time(): void
    {
        config(['services.diagnose.token' => self::TOKEN]);
        $user = User::factory()->onboarded()->create();
        $plan = $this->activePlan($user);
        $plan->update(['needs_plan_update' => true]);

        $this->getJson('/diagnose/users/'.$user->id, ['Authorization' => 'Bearer '.self::TOKEN])
            ->assertOk()
            ->assertJsonPath('plan.needs_plan_update', true)
            ->assertJsonPath('plan.needs_plan_update_at', '2026-12-06T09:00:00+01:00')
            ->assertJsonPath('plan.updating', false);
    }
}
