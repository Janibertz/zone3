<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Der Plan-Tab mit „Woche | Monat“ (Design-Prüfung Dezember 2026): Planseite
 * und Kalender tragen denselben Kopf, also brauchen beide dieselben Angaben
 * zum Ziel. Die Planseite weiß dazu, an welchem Tag der Plan begann.
 */
class PlanTabTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Ein Samstag: die Woche läuft seit Montag, 30.11.
        Carbon::setTestNow('2026-12-05 12:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function race(User $user, array $extra = []): Event
    {
        return Event::create(array_merge([
            'user_id' => $user->id, 'name' => 'Halbmarathon Hannover', 'event_date' => '2027-04-11',
            'race_distance' => 'half_marathon', 'priority' => 'A',
            'target_time_hours' => 1, 'target_time_minutes' => 29,
        ], $extra));
    }

    private function plan(User $user, Event $event): TrainingPlan
    {
        return TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);
    }

    private function planned(User $user, TrainingPlan $plan, string $date): TrainingSession
    {
        return TrainingSession::create([
            'user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $plan->event_id, 'description' => '',
            'planned_date' => $date, 'type' => 'easy_run', 'title' => 'Locker', 'intensity' => 'low',
            'status' => 'planned', 'sort_order' => 1, 'duration_min' => 40, 'distance_km' => 7,
        ]);
    }

    /** Mit Plan führt der Tab zur Planseite, ohne zum Einstieg. */
    public function test_the_tab_opens_the_plan_or_the_start_page(): void
    {
        $user  = User::factory()->onboarded()->create();
        $event = $this->race($user);

        $this->actingAs($user)->get(route('plan.home'))
            ->assertInertia(fn ($page) => $page->component('Plan/Start')->where('event.id', $event->id));

        $this->plan($user, $event);

        $this->actingAs($user)->get(route('plan.home'))
            ->assertRedirect(route('events.plan.show', $event->id));
    }

    /** Ohne eingetragenen Start begann der Plan mit seiner ersten Einheit. */
    public function test_the_plan_page_knows_the_day_the_plan_began(): void
    {
        $user  = User::factory()->onboarded()->create();
        $event = $this->race($user);
        $plan  = $this->plan($user, $event);
        $this->planned($user, $plan, '2026-12-03');
        $this->planned($user, $plan, '2026-12-06');

        $this->actingAs($user)->get(route('events.plan.show', $event->id))
            ->assertInertia(fn ($page) => $page
                ->component('Events/Plan')
                ->where('event.plan_began', '2026-12-03')
                ->where('event.goal_type', 'race')
                ->where('event.name', 'Halbmarathon Hannover')
                ->where('event.event_date', '2027-04-11'));
    }

    /** Ein eingetragener Planstart geht vor der ersten Einheit. */
    public function test_a_stated_plan_start_wins(): void
    {
        $user  = User::factory()->onboarded()->create();
        $event = $this->race($user, ['plan_start_date' => '2026-12-09']);
        $plan  = $this->plan($user, $event);
        $this->planned($user, $plan, '2026-12-10');

        $this->actingAs($user)->get(route('events.plan.show', $event->id))
            ->assertInertia(fn ($page) => $page->where('event.plan_began', '2026-12-09'));
    }

    /** Ohne Plan gibt es keinen ersten Plantag. */
    public function test_without_a_plan_there_is_no_first_day(): void
    {
        $user  = User::factory()->onboarded()->create();
        $event = $this->race($user);

        $this->actingAs($user)->get(route('events.plan.show', $event->id))
            ->assertInertia(fn ($page) => $page->where('event.plan_began', null));
    }

    /**
     * Der Monat zeigt denselben Kopf wie die Woche: bei einem Ziel ohne
     * Rennen „Name · Block N“, dafür braucht er Art und Block des Ziels.
     */
    public function test_the_month_view_gets_what_the_header_needs(): void
    {
        $user = User::factory()->onboarded()->create();
        $race = $this->race($user);
        $open = Event::create(['user_id' => $user->id] + Event::openAttributes('maintain', null, true));
        $open->forceFill(['block_number' => 2])->save();

        $this->actingAs($user)->get(route('calendar'))
            ->assertInertia(fn ($page) => $page
                ->component('Calendar')
                ->has('events', 2)
                ->where('events', fn ($events) => collect($events)->contains(fn ($e) => $e['id'] === $race->id
                        && $e['goal_type'] === 'race' && $e['event_date'] === '2027-04-11')
                    && collect($events)->contains(fn ($e) => $e['id'] === $open->id
                        && $e['goal_type'] === 'open' && $e['block_number'] === 2 && $e['name'] === 'Fit bleiben')));
    }
}
