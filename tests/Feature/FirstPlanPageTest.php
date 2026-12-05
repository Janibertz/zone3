<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Plan\FirstPlan;
use App\Services\Run\RunWorkouts;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * „Dein Plan steht“ — die Seite nach dem Onboarding (05.12.2026).
 *
 * Der erste Plan eines Kontos entsteht ohne Interview. Die Seite stößt den
 * Bau per POST an (hinter dem GET steht kein Modell), zeigt den Bau und
 * danach, woraus der Plan gebaut ist, die erste Woche und einen Satz des
 * Coaches.
 *
 * Feste Gegenwart: Samstag, 05.12.2026. Die Woche und „19 Wochen“ hängen am
 * Datum.
 */
class FirstPlanPageTest extends TestCase
{
    use RefreshDatabase;

    private const NOW = '2026-12-05 10:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::NOW);
        CarbonImmutable::setTestNow(self::NOW);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** Mo, Mi, Fr je eine Stunde, Sa anderthalb. */
    private function athlete(?float $threshold = null): User
    {
        $user = User::factory()->onboarded()->create(['name' => 'Lena Test']);

        $week = [];
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
            $minutes    = ['monday' => 60, 'wednesday' => 60, 'friday' => 60, 'saturday' => 90][$day] ?? 0;
            $week[$day] = ['available' => $minutes > 0, 'duration_min' => $minutes];
        }

        $profile = new RunnerProfile(['user_id' => $user->id]);
        $profile->user_id             = $user->id;
        $profile->threshold_speed     = $threshold;
        $profile->weekly_availability = $week;
        $profile->save();

        return $user->fresh();
    }

    private function race(User $user, array $attributes = []): Event
    {
        return Event::create($attributes + [
            'user_id' => $user->id, 'name' => 'Halbmarathon', 'event_date' => '2027-04-11',
            'race_distance' => 'half_marathon', 'priority' => 'A',
            'target_time_hours' => 1, 'target_time_minutes' => 45,
        ])->fresh();
    }

    private function planned(User $user, TrainingPlan $plan, string $date, array $attributes): TrainingSession
    {
        return TrainingSession::create($attributes + [
            'user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $plan->event_id,
            'planned_date' => $date, 'type' => 'easy_run', 'title' => 'Lockerer Lauf',
            'intensity' => 'low', 'status' => 'planned',
        ]);
    }

    /** Ein Plan wie nach dem Onboarding: heute der Kennenlernlauf. */
    private function plan(User $user, Event $event): TrainingPlan
    {
        $plan = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);

        $this->planned($user, $plan, '2026-12-05', ['title' => 'Kennenlernlauf', 'duration_min' => 30, 'workout_variant' => RunWorkouts::INTRO]);
        $this->planned($user, $plan, '2026-12-06', ['type' => 'rest', 'title' => 'Ruhetag']);
        $this->planned($user, $plan, '2026-12-07', ['type' => 'tempo_run', 'title' => 'Schwelle am Stück', 'distance_km' => 8.6, 'duration_min' => 45]);
        $this->planned($user, $plan, '2026-12-09', ['distance_km' => 3.3, 'duration_min' => 20]);
        $this->planned($user, $plan, '2026-12-11', ['distance_km' => 3.3, 'duration_min' => 20]);
        $this->planned($user, $plan, '2026-12-12', ['type' => 'long_run', 'title' => 'Langer Lauf', 'distance_km' => 9, 'duration_min' => 55]);

        return $plan;
    }

    private function page(User $user, Event $event, array $query = [])
    {
        return $this->actingAs($user->fresh())->get(route('plan.first', ['event' => $event->id] + $query));
    }

    // ── Vor dem Plan ────────────────────────────────────────────────────────

    public function test_a_new_account_gets_the_page_and_the_page_starts_the_build_itself(): void
    {
        Queue::fake();
        Http::fake();

        $user  = $this->athlete();
        $event = $this->race($user);

        $this->page($user, $event, ['neu' => 1])
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Plan/First')
                ->where('state', 'idle')
                ->where('onboarding', true)
                ->where('rows', [])
                ->where('week', [])
                ->where('sentence', null));

        // Der Aufruf selbst baut nichts und ruft kein Modell.
        Queue::assertNothingPushed();
        Http::assertNothingSent();
    }

    public function test_a_running_build_is_shown_as_such(): void
    {
        $user  = $this->athlete();
        $event = $this->race($user);
        $event->forceFill(['plan_generating' => true, 'plan_generating_at' => now()])->save();

        $this->page($user, $event)->assertInertia(fn (Assert $page) => $page
            ->where('state', 'building')
            ->where('onboarding', false)
            ->where('error', null));
    }

    public function test_a_failed_build_says_why_and_can_be_repeated(): void
    {
        $user  = $this->athlete();
        $event = $this->race($user);
        $event->forceFill(['plan_error' => 'Plan konnte nicht erstellt werden.'])->save();

        $this->page($user, $event)->assertInertia(fn (Assert $page) => $page
            ->where('state', 'failed')
            ->where('error', 'Plan konnte nicht erstellt werden.'));
    }

    // ── Der Plan steht ──────────────────────────────────────────────────────

    public function test_the_page_shows_what_the_plan_is_built_from_and_the_first_week(): void
    {
        $user  = $this->athlete(threshold: 4.7667);
        $event = $this->race($user);
        $this->plan($user, $event);

        $this->page($user, $event, ['neu' => 1])->assertInertia(fn (Assert $page) => $page
            ->where('state', 'ready')
            ->where('rows.0.key', 'form')
            ->where('rows.0.title', 'Form geschätzt')
            ->where('rows.0.detail', fn ($detail) => str_contains($detail, '4:46') && str_contains($detail, 'Prognose Halbmarathon'))
            ->where('rows.1.title', '4 Tage, 4,5 Stunden')
            ->where('rows.1.detail', 'Mo, Mi, Fr, Sa · langer Lauf Samstag')
            ->where('rows.2.title', '19 Wochen rückwärts vom Renntag')
            ->where('rows.2.detail', fn ($detail) => str_starts_with($detail, 'Grundlage, Aufbau'))
            // Sieben Tage ab heute, ohne Ruhetage: der lange Lauf am 12.12.
            // gehört schon zur nächsten Woche.
            ->has('week', 4)
            ->where('week.0.day', 'Heute')
            ->where('week.0.today', true)
            ->where('week.0.intro', true)
            ->where('week.0.duration_min', 30)
            ->where('week.1.day', 'Mo')
            ->where('week.1.type', 'tempo_run')
            ->where('week.1.distance_km', 8.6)
            ->where('week.3.day', 'Fr')
            ->where('starts_on', null)
            ->where('has_watch', false));
    }

    public function test_the_coach_speaks_in_the_first_person(): void
    {
        $user  = $this->athlete();
        $event = $this->race($user);
        $this->plan($user, $event);

        // Ohne Uhr: er fragt danach. „Danach fragt Max“ in Max’ Sprechblase
        // wäre falsch.
        $this->page($user, $event)->assertInertia(fn (Assert $page) => $page
            ->where('sentence', 'Heute nur 30 Minuten: ganz locker, du kannst dabei reden. Danach frage ich dich, wie es sich angefühlt hat.'));

        $stub = \Mockery::mock($user->fresh())->makePartial();
        $stub->shouldReceive('usableActivitySources')->andReturn(['garmin']);
        $first = app(FirstPlan::class);

        $this->assertSame(
            'Heute nur 30 Minuten: ganz locker, du kannst dabei reden. Ich lerne dabei dein Tempo und deinen Puls kennen.',
            $first->sentence($stub, $first->firstWeek($user)),
        );
    }

    public function test_without_a_known_pace_the_page_says_so(): void
    {
        $user  = $this->athlete(threshold: null);
        $event = $this->race($user);
        $this->plan($user, $event);

        $this->page($user, $event)->assertInertia(fn (Assert $page) => $page
            ->where('rows.0.title', 'Tempo nach Gefühl'));
    }

    public function test_a_goal_without_a_race_names_the_block(): void
    {
        $user  = $this->athlete();
        $event = Event::create(['user_id' => $user->id] + Event::openAttributes('base', null, true))->fresh();
        $this->plan($user, $event);

        $this->page($user, $event)->assertInertia(fn (Assert $page) => $page
            ->where('event.open', true)
            ->where('rows.2.title', 'Zwölf Wochen im Block')
            ->where('rows.2.detail', 'Drei Wochen Belastung, eine leichter · am Ende ein 5-km-Test'));
    }

    public function test_a_first_session_on_another_day_is_named_with_its_day(): void
    {
        $user  = $this->athlete();
        $event = $this->race($user);
        $plan  = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);
        $this->planned($user, $plan, '2026-12-05', ['type' => 'rest', 'title' => 'Ruhetag']);
        $this->planned($user, $plan, '2026-12-06', ['title' => 'Kennenlernlauf', 'duration_min' => 30, 'workout_variant' => RunWorkouts::INTRO]);

        $this->page($user, $event)->assertInertia(fn (Assert $page) => $page
            ->where('week.0.day', 'So')
            ->where('week.0.today', false)
            ->where('sentence', fn ($sentence) => str_starts_with($sentence, 'Am Sonntag nur 30 Minuten: ganz locker')));
    }

    public function test_a_plan_that_starts_later_shows_its_start_instead_of_a_week(): void
    {
        $user  = $this->athlete();
        $event = $this->race($user, ['plan_start_date' => '2026-12-21']);
        $plan  = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);
        $this->planned($user, $plan, '2026-12-21', ['distance_km' => 5, 'duration_min' => 30]);

        $this->page($user, $event)->assertInertia(fn (Assert $page) => $page
            ->where('state', 'ready')
            ->where('week', [])
            ->where('sentence', null)
            ->where('starts_on', 'Montag, 21. Dezember'));
    }

    // ── Wer nicht hierher gehört ────────────────────────────────────────────

    public function test_a_second_plan_begins_with_the_interview(): void
    {
        $user  = $this->athlete();
        $user->forceFill(['first_plan_at' => now()->subMonths(2)])->save();
        $event = $this->race($user);

        $this->page($user, $event)->assertRedirect(route('plan-interview.show', ['event' => $event->id]));
    }

    public function test_a_plan_that_has_been_standing_for_a_day_has_its_own_page(): void
    {
        $user  = $this->athlete();
        $event = $this->race($user);
        $this->plan($user, $event);
        $user->forceFill(['first_plan_at' => now()->subHours(25)])->save();

        $this->page($user, $event)->assertRedirect(route('events.plan.show', $event));
    }

    public function test_a_race_in_the_past_gets_no_plan(): void
    {
        $user  = $this->athlete();
        $event = $this->race($user, ['event_date' => '2026-12-01']);

        $this->page($user, $event)->assertRedirect(route('events.index'));
    }

    public function test_someone_elses_goal_is_forbidden(): void
    {
        $user  = $this->athlete();
        $other = $this->athlete();
        $event = $this->race($other);

        $this->page($user, $event)->assertForbidden();
    }
}
