<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\TrainingPlan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Die Wochenabfrage traegt Ausnahmen fuer genau eine Woche ein — Urlaub,
 * Schichtdienst, volle Woche. Das Wochenraster im Profil bleibt unberuehrt.
 */
class WeekAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Ein Montag, damit die Abfaellig­keit deterministisch ist.
        Carbon::setTestNow('2026-08-17 08:00:00');
        CarbonImmutable::setTestNow('2026-08-17 08:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function athleteWithPlan(): array
    {
        $user = User::factory()->onboarded()->create();
        $user->runnerProfile()->create(['threshold_speed' => 5.5]);

        $event = Event::create([
            'user_id'             => $user->id,
            'name'                => 'Zielrennen',
            'event_date'          => now()->addDays(60),
            'race_distance'       => 'marathon',
            'priority'            => 'A',
            'target_time_hours'   => 3,
            'target_time_minutes' => 30,
        ]);

        $plan = TrainingPlan::create([
            'user_id'  => $user->id,
            'event_id' => $event->id,
            'sessions' => [],
        ]);
        $plan->forceFill(['is_active' => true])->save();

        return [$user->refresh(), $plan];
    }

    public function test_the_dashboard_asks_on_monday(): void
    {
        [$user] = $this->athleteWithPlan();

        $this->actingAs($user)->get('/dashboard')->assertOk()
            ->assertInertia(fn ($page) => $page->where('weekCheck.weekStart', '2026-08-17')
                ->has('weekCheck.days', 7));
    }

    /** Mitten in der Woche soll die Abfrage nicht stoeren. */
    public function test_the_dashboard_stays_quiet_on_a_wednesday(): void
    {
        Carbon::setTestNow('2026-08-19 08:00:00');
        CarbonImmutable::setTestNow('2026-08-19 08:00:00');

        [$user] = $this->athleteWithPlan();

        $this->actingAs($user)->get('/dashboard')->assertOk()
            ->assertInertia(fn ($page) => $page->where('weekCheck', null));
    }

    public function test_confirming_silences_the_question_for_this_week(): void
    {
        [$user] = $this->athleteWithPlan();

        $this->actingAs($user)->postJson(route('week-availability.confirm'))->assertOk();

        $this->assertSame('2026-W34', $user->refresh()->runnerProfile->week_check_week);

        $this->actingAs($user)->get('/dashboard')
            ->assertInertia(fn ($page) => $page->where('weekCheck', null));
    }

    public function test_changed_days_land_as_overrides_and_trigger_a_new_plan(): void
    {
        [$user, $plan] = $this->athleteWithPlan();

        $this->actingAs($user)->postJson(route('week-availability.store'), [
            'days' => [
                ['date' => '2026-08-18', 'available' => false],
                ['date' => '2026-08-20', 'available' => true, 'duration_min' => 120],
            ],
        ])->assertOk();

        $plan->refresh();
        $this->assertFalse($plan->availability_overrides['2026-08-18']['available']);
        $this->assertSame(120, $plan->availability_overrides['2026-08-20']['duration_min']);
        $this->assertTrue((bool) $plan->needs_plan_update);
    }

    /** Ueber diesen Weg darf nur die kommende Woche geaendert werden. */
    public function test_days_outside_the_week_are_ignored(): void
    {
        [$user, $plan] = $this->athleteWithPlan();

        $this->actingAs($user)->postJson(route('week-availability.store'), [
            'days' => [['date' => '2026-09-30', 'available' => false]],
        ])->assertOk();

        $this->assertArrayNotHasKey('2026-09-30', $plan->refresh()->availability_overrides ?? []);
    }

    /** Das Raster im Profil bleibt, was es ist. */
    public function test_the_weekly_grid_is_not_touched(): void
    {
        [$user] = $this->athleteWithPlan();
        $grid   = ['monday' => ['available' => true, 'duration_min' => 60]];
        $user->runnerProfile->update(['weekly_availability' => $grid]);

        $this->actingAs($user)->postJson(route('week-availability.store'), [
            'days' => [['date' => '2026-08-18', 'available' => false]],
        ])->assertOk();

        $this->assertSame($grid, $user->refresh()->runnerProfile->weekly_availability);
    }

    public function test_without_an_active_plan_there_is_nowhere_to_store_it(): void
    {
        $user = User::factory()->onboarded()->create();
        $user->runnerProfile()->create(['threshold_speed' => 5.5]);

        $this->actingAs($user->refresh())->postJson(route('week-availability.store'), [
            'days' => [['date' => '2026-08-18', 'available' => false]],
        ])->assertStatus(422);
    }

    /**
     * Das Blatt schickt alle sieben Tage. Ein unveraenderter Tag darf keine
     * Ausnahme werden, sonst faellt der Laufclub die ganze Woche aus.
     */
    public function test_unchanged_days_do_not_become_overrides(): void
    {
        [$user, $plan] = $this->athleteWithPlan();
        $user->runnerProfile->update(['weekly_availability' => [
            'tuesday'  => ['available' => true, 'duration_min' => 60, 'fixed' => ['type' => 'interval', 'label' => 'Laufclub']],
            'thursday' => ['available' => false, 'duration_min' => 0],
        ]]);
        $plan->update(['availability_overrides' => ['2026-08-18' => ['available' => false, 'duration_min' => 0]]]);

        $this->actingAs($user)->postJson(route('week-availability.store'), [
            'days' => [
                ['date' => '2026-08-18', 'available' => true, 'duration_min' => 60],
                ['date' => '2026-08-20', 'available' => false],
                ['date' => '2026-08-21', 'available' => true, 'duration_min' => 90],
            ],
        ])->assertOk();

        $overrides = $plan->refresh()->availability_overrides ?? [];
        $this->assertArrayNotHasKey('2026-08-18', $overrides);
        $this->assertArrayNotHasKey('2026-08-20', $overrides);
        $this->assertSame(90, $overrides['2026-08-21']['duration_min']);
    }

    // ── Spätere Wochen (seit 08.12.2026) ─────────────────────────────────

    /** Weihnachten vorab: landet als Ausnahme, rechnet aber nichts neu. */
    public function test_a_later_week_is_stored_without_a_rebuild(): void
    {
        [$user, $plan] = $this->athleteWithPlan();

        $this->actingAs($user)->postJson(route('week-availability.store'), [
            'week' => '2026-09-07',
            'days' => [
                ['date' => '2026-09-08', 'available' => false],
                ['date' => '2026-09-01', 'available' => false],   // andere Woche
            ],
        ])->assertOk()->assertJsonPath('adjusted', ['2026-09-07']);

        $plan->refresh();
        $this->assertFalse($plan->availability_overrides['2026-09-08']['available']);
        $this->assertArrayNotHasKey('2026-09-01', $plan->availability_overrides);
        $this->assertFalse((bool) $plan->needs_plan_update);
        $this->assertNull($user->refresh()->runnerProfile->week_check_week);
    }

    /** Vergangene Wochen und mehr als ein halbes Jahr voraus gehen nicht. */
    public function test_weeks_outside_the_range_are_refused(): void
    {
        Carbon::setTestNow('2026-08-19 08:00:00');
        CarbonImmutable::setTestNow('2026-08-19 08:00:00');
        [$user, $plan] = $this->athleteWithPlan();

        foreach (['2026-08-10', '2027-03-01'] as $week) {
            $this->actingAs($user)->postJson(route('week-availability.store'), [
                'week' => $week,
                'days' => [['date' => $week, 'available' => false]],
            ])->assertStatus(422);
        }

        $this->assertEmpty($plan->refresh()->availability_overrides ?? []);
    }

    public function test_show_returns_the_week_as_it_applies(): void
    {
        [$user, $plan] = $this->athleteWithPlan();
        $user->runnerProfile->update(['weekly_availability' => [
            'tuesday' => ['available' => true, 'duration_min' => 60, 'fixed' => ['type' => 'interval', 'label' => 'Laufclub']],
        ]]);
        $plan->update(['availability_overrides' => ['2026-09-08' => ['available' => false, 'duration_min' => 0]]]);

        $this->actingAs($user)->getJson(route('week-availability.show', ['week' => '2026-09-09']))
            ->assertOk()
            ->assertJsonPath('week_start', '2026-09-07')
            ->assertJsonPath('first', '2026-08-24')
            ->assertJsonPath('adjusted', ['2026-09-07'])
            ->assertJsonPath('days.1.available', false)
            ->assertJsonPath('days.1.changed', true)
            ->assertJsonPath('days.1.fixed', 'Laufclub')
            ->assertJsonPath('days.1.grid.duration_min', 60);

        // Ohne Woche: die nächste.
        $this->actingAs($user)->getJson(route('week-availability.show'))
            ->assertJsonPath('week_start', '2026-08-24')
            ->assertJsonPath('days.1.available', true)
            ->assertJsonPath('days.1.changed', false);
    }

    /**
     * Regler je Tag (01.01.2027): ein Termin ohne Namen hat trotzdem eine
     * Art, damit das Blatt „Termin“ daran schreiben kann.
     */
    public function test_a_fixed_appointment_without_a_name_is_named_by_its_kind(): void
    {
        [$user] = $this->athleteWithPlan();
        $user->runnerProfile->update(['weekly_availability' => [
            'monday'   => ['available' => true, 'duration_min' => 45],
            'tuesday'  => ['available' => true, 'duration_min' => 60, 'fixed' => ['type' => 'tempo_run', 'label' => null]],
        ]]);

        $this->actingAs($user)->getJson(route('week-availability.show', ['week' => '2026-08-24']))
            ->assertOk()
            ->assertJsonPath('days.0.fixed_kind', null)
            ->assertJsonPath('days.1.fixed', null)
            ->assertJsonPath('days.1.fixed_kind', 'tempo_run');
    }

    /**
     * Die Art des Termins kommt aus derselben Regel wie überall
     * (`FixedAppointment::on()`): hat der Coach ihn abgesagt (`fixed_off`),
     * steht keiner da; ohne Typ gilt Intervall wie im Gerüst.
     */
    public function test_a_cancelled_appointment_has_no_kind(): void
    {
        [$user, $plan] = $this->athleteWithPlan();
        $user->runnerProfile->update(['weekly_availability' => [
            'monday'  => ['available' => true, 'duration_min' => 60, 'fixed' => ['label' => 'Laufclub']],
            'tuesday' => ['available' => true, 'duration_min' => 60, 'fixed' => ['type' => 'tempo_run', 'label' => 'Bahn']],
        ]]);
        $plan->update(['availability_overrides' => ['2026-08-25' => ['available' => true, 'duration_min' => 60, 'fixed_off' => true]]]);

        $this->actingAs($user)->getJson(route('week-availability.show', ['week' => '2026-08-24']))
            ->assertOk()
            ->assertJsonPath('days.0.fixed_kind', 'interval')
            ->assertJsonPath('days.1.fixed_kind', null);
    }

    /** Eine Zahl zwischen den Stufen des Reglers bleibt, wie sie ist. */
    public function test_seventy_five_minutes_are_stored_as_seventy_five(): void
    {
        [$user, $plan] = $this->athleteWithPlan();
        $user->runnerProfile->update(['weekly_availability' => [
            'wednesday' => ['available' => true, 'duration_min' => 60],
        ]]);

        $this->actingAs($user)->postJson(route('week-availability.store'), [
            'week' => '2026-08-31',
            'days' => [['date' => '2026-09-02', 'available' => true, 'duration_min' => 75]],
        ])->assertOk();

        $this->assertSame(75, $plan->refresh()->availability_overrides['2026-09-02']['duration_min']);
        $this->actingAs($user)->getJson(route('week-availability.show', ['week' => '2026-08-31']))
            ->assertJsonPath('days.2.duration_min', 75);
    }

    /** Am Sonntag steht vorbefüllt da, was vorab eingetragen wurde. */
    public function test_the_sunday_question_shows_what_was_entered_ahead(): void
    {
        Carbon::setTestNow('2026-08-23 18:00:00');
        CarbonImmutable::setTestNow('2026-08-23 18:00:00');
        [$user, $plan] = $this->athleteWithPlan();
        $plan->update(['availability_overrides' => ['2026-08-26' => ['available' => false, 'duration_min' => 0]]]);

        $this->actingAs($user)->get('/dashboard')->assertOk()
            ->assertInertia(fn ($page) => $page->where('weekCheck.weekStart', '2026-08-24')
                ->where('weekCheck.adjusted', true)
                ->where('weekCheck.days.2.available', false));
    }

    /** Die Sonntagsantwort mit `week` verhält sich wie bisher. */
    public function test_the_asked_week_with_week_still_marks_the_plan(): void
    {
        [$user, $plan] = $this->athleteWithPlan();

        $this->actingAs($user)->postJson(route('week-availability.store'), [
            'week' => '2026-08-17',
            'days' => [['date' => '2026-08-18', 'available' => false]],
        ])->assertOk();

        $this->assertTrue((bool) $plan->refresh()->needs_plan_update);
        $this->assertSame('2026-W34', $user->refresh()->runnerProfile->week_check_week);
    }
}
