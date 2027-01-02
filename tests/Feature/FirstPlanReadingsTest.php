<?php

namespace Tests\Feature;

use App\Jobs\RegeneratePlanJob;
use App\Models\Activity;
use App\Models\BestEffort;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Services\Plan\ManualReplan;
use App\Services\Run\SessionStructure;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * „Dein Plan steht“ mit Passt und Ändern (enduco Schritt 6, Jan 02.01.2027,
 * nur mit Vorschau): drei Karten — deine Läufe, womit der Plan startet,
 * deine Schwelle. „Passt“ rechnet nichts, der Startumfang rechnet ohne heute
 * neu (eigener Grund, zählt nicht zu den drei am Tag), die Schwelle zieht nur
 * die Tempi nach und sagt ehrlich, wenn eine schnellere Quelle weiter gilt.
 *
 * Feste Gegenwart: Samstag, 02.01.2027. Der Plan beginnt heute, die erste
 * volle Woche ist die ab Montag, 04.01.
 */
class FirstPlanReadingsTest extends TestCase
{
    use RefreshDatabase;

    private const NOW = '2027-01-02 10:00:00';

    private int $seq = 1;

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

    private function athlete(bool $preview = true, ?float $threshold = 4.5, ?int $startingKm = null): User
    {
        $user = User::factory()->onboarded()->create(['name' => 'Lena Test']);
        $user->forceFill(['preview_enabled' => $preview])->save();

        $week = [];
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
            $minutes    = ['monday' => 60, 'wednesday' => 60, 'friday' => 60, 'saturday' => 90][$day] ?? 0;
            $week[$day] = ['available' => $minutes > 0, 'duration_min' => $minutes];
        }

        $profile = new RunnerProfile(['user_id' => $user->id]);
        $profile->user_id             = $user->id;
        $profile->threshold_speed     = $threshold;
        $profile->max_heart_rate      = 185;
        $profile->weekly_availability = $week;
        if ($startingKm !== null) {
            $profile->starting_weekly_km    = $startingKm;
            $profile->starting_weekly_km_on = '2027-01-01';
        }
        $profile->save();

        return $user->fresh();
    }

    /** Drei Läufe in den letzten vier Wochen: 8, 10 und 16 km. */
    private function runs(User $user): void
    {
        foreach (['2026-12-15' => 8, '2026-12-22' => 10, '2026-12-29' => 16] as $date => $km) {
            Activity::create([
                'user_id' => $user->id, 'strava_id' => $this->seq++, 'name' => 'Lauf', 'type' => 'Run',
                'distance' => $km * 1000, 'moving_time' => $km * 330, 'elapsed_time' => $km * 330,
                'start_date' => "{$date} 07:00:00",
            ]);
        }
    }

    private function race(User $user): Event
    {
        return Event::create([
            'user_id' => $user->id, 'name' => 'Halbmarathon', 'event_date' => '2027-05-16',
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

    /** Heute der Kennenlernlauf, die erste volle Woche 220 min und 40 km. */
    private function plan(User $user, Event $event): TrainingPlan
    {
        $plan = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);

        $this->planned($user, $plan, '2027-01-02', ['title' => 'Kennenlernlauf', 'duration_min' => 30, 'workout_variant' => 'kennenlernlauf']);
        $this->planned($user, $plan, '2027-01-04', ['type' => 'tempo_run', 'title' => 'Schwelle', 'distance_km' => 10, 'duration_min' => 50]);
        $this->planned($user, $plan, '2027-01-06', ['distance_km' => 7, 'duration_min' => 40]);
        $this->planned($user, $plan, '2027-01-08', ['distance_km' => 7, 'duration_min' => 40]);
        $this->planned($user, $plan, '2027-01-09', ['type' => 'long_run', 'title' => 'Langer Lauf', 'distance_km' => 16, 'duration_min' => 90]);
        $this->planned($user, $plan, '2027-01-10', ['type' => 'rest', 'title' => 'Ruhetag']);

        return $plan;
    }

    private function page(User $user, Event $event)
    {
        return $this->actingAs($user->fresh())->get(route('plan.first', ['event' => $event->id]));
    }

    private static function card(array $readings, string $key): ?array
    {
        return collect($readings)->firstWhere('key', $key);
    }

    // ── Die Karten ────────────────────────────────────────────────────────

    public function test_without_preview_the_page_keeps_its_rows(): void
    {
        $user  = $this->athlete(preview: false);
        $event = $this->race($user);
        $this->plan($user, $event);

        $this->page($user, $event)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('readings', null)
            ->has('rows', 3));
    }

    public function test_with_runs_there_are_three_cards(): void
    {
        $user = $this->athlete();
        $this->runs($user);
        $event = $this->race($user);
        $this->plan($user, $event);

        $readings = $this->page($user, $event)->assertOk()->viewData('page')['props']['readings'];

        $this->assertSame(['runs', 'start', 'threshold'], array_column($readings, 'key'));

        $runs = self::card($readings, 'runs');
        $this->assertSame('3 Läufe in 4 Wochen', $runs['value']);
        $this->assertStringContainsString("der längste 16\u{00A0}km", $runs['detail']);
        $this->assertNull($runs['state']);

        $start = self::card($readings, 'start');
        $this->assertSame("3:40\u{00A0}h · 40\u{00A0}km", $start['value']);
        $this->assertStringContainsString("Mo.\u{00A0}4.\u{00A0}Jan.", $start['detail']);   // bricht bei 320 px nicht um
        $this->assertStringContainsString('steigert der Plan langsam', $start['detail']);
        // 220 min: nach unten bis 60 %, nach oben höchstens +10 %, in 15-min-Schritten.
        $this->assertSame(['kind' => 'minutes', 'minutes' => 220, 'base' => 220, 'min' => 132, 'max' => 242, 'step' => 15], $start['change']);

        $threshold = self::card($readings, 'threshold');
        $this->assertSame("4:30\u{00A0}/km", $threshold['value']);
        $this->assertStringContainsString('Prognose Halbmarathon', $threshold['detail']);
    }

    public function test_without_runs_the_start_is_the_stated_level(): void
    {
        $user  = $this->athlete(startingKm: 18);
        $event = $this->race($user);
        $this->plan($user, $event);

        $readings = $this->page($user, $event)->viewData('page')['props']['readings'];

        $this->assertSame(['start', 'threshold'], array_column($readings, 'key'));
        $start = self::card($readings, 'start');
        $this->assertSame("10–25\u{00A0}km pro Woche", $start['value']);
        $this->assertSame('level', $start['change']['kind']);
        $this->assertSame('10to25', $start['change']['level']);
    }

    public function test_without_vdot_the_threshold_is_by_feel(): void
    {
        $user  = $this->athlete(threshold: null);
        $event = $this->race($user);
        $this->plan($user, $event);

        $threshold = self::card($this->page($user, $event)->viewData('page')['props']['readings'], 'threshold');

        $this->assertSame('Tempo nach Gefühl', $threshold['value']);
        $this->assertNull($threshold['change']['pace']);
    }

    // ── Passt ─────────────────────────────────────────────────────────────

    public function test_ok_closes_the_card_and_computes_nothing(): void
    {
        Queue::fake();
        $user = $this->athlete();
        $this->runs($user);
        $event = $this->race($user);
        $this->plan($user, $event);

        $this->actingAs($user)->postJson(route('plan.first.check', $event), ['key' => 'runs'])
            ->assertOk()
            ->assertJsonPath('readings.0.state', 'ok');

        $this->assertSame('ok', $event->fresh()->first_plan_check['runs']['state']);
        Queue::assertNothingPushed();
    }

    public function test_the_endpoints_need_the_preview_and_the_own_goal(): void
    {
        $user  = $this->athlete(preview: false);
        $event = $this->race($user);
        $this->plan($user, $event);

        $this->actingAs($user)->postJson(route('plan.first.check', $event), ['key' => 'runs'])->assertNotFound();

        $other = $this->athlete();
        $this->actingAs($other)->postJson(route('plan.first.check', $event), ['key' => 'runs'])->assertForbidden();
    }

    // ── Startumfang ───────────────────────────────────────────────────────

    public function test_a_smaller_start_recomputes_without_today_and_does_not_count(): void
    {
        Queue::fake();
        $user = $this->athlete();
        $this->runs($user);
        $event = $this->race($user);
        $this->plan($user, $event);

        $this->actingAs($user)->postJson(route('plan.first.start', $event), ['minutes' => 175])
            ->assertOk()
            ->assertJson(['replanning' => true]);

        $event->refresh();
        $this->assertSame(31.8, (float) $event->start_week_km);
        $this->assertSame('changed', $event->first_plan_check['start']['state']);
        $this->assertEquals(['minutes' => 220, 'km' => 40], $event->first_plan_check['start']['base']);

        Queue::assertPushed(RegeneratePlanJob::class, fn ($job) => $job->userId === $user->id
            && $job->reason === RegeneratePlanJob::REASON_FIRST_CHECK);
        $this->assertSame(0, ManualReplan::used($user->id));

        // Ohne heute: der Kennenlernlauf bleibt stehen.
        $frozen = (new \ReflectionMethod(RegeneratePlanJob::class, 'frozenThrough'))
            ->invoke(new RegeneratePlanJob($user->id, RegeneratePlanJob::REASON_FIRST_CHECK));
        $this->assertSame('2027-01-02', $frozen);
    }

    public function test_the_start_stays_within_sixty_and_one_hundred_ten_percent(): void
    {
        Queue::fake();
        $user = $this->athlete();
        $this->runs($user);
        $event = $this->race($user);
        $this->plan($user, $event);

        $this->actingAs($user)->postJson(route('plan.first.start', $event), ['minutes' => 250])->assertStatus(422);
        $this->actingAs($user)->postJson(route('plan.first.start', $event), ['minutes' => 130])->assertStatus(422);
        Queue::assertNothingPushed();

        // Die Grenzen gelten zur zuerst gezeigten Woche, nicht zu einer schon geänderten.
        $this->actingAs($user)->postJson(route('plan.first.start', $event), ['minutes' => 145])->assertOk();
        $this->actingAs($user)->postJson(route('plan.first.start', $event), ['minutes' => 235])->assertOk();
        $this->assertSame(42.7, (float) $event->fresh()->start_week_km);
    }

    public function test_without_runs_the_level_is_changed(): void
    {
        Queue::fake();
        $user  = $this->athlete(startingKm: 18);
        $event = $this->race($user);
        $this->plan($user, $event);

        $this->actingAs($user)->postJson(route('plan.first.start', $event), ['level' => 'upto10'])->assertOk();

        $this->assertSame(8.0, (float) $user->runnerProfile->fresh()->starting_weekly_km);
        $this->assertSame(8.0, (float) $event->fresh()->start_week_km);
        Queue::assertPushed(RegeneratePlanJob::class, fn ($job) => $job->reason === RegeneratePlanJob::REASON_FIRST_CHECK);
    }

    // ── Schwelle ──────────────────────────────────────────────────────────

    public function test_a_new_threshold_moves_the_planned_paces(): void
    {
        Queue::fake();
        $user  = $this->athlete(threshold: 4.5);
        $event = $this->race($user);
        $plan  = $this->plan($user, $event);

        $session = TrainingSession::where('training_plan_id', $plan->id)->where('type', 'tempo_run')->first();
        $session->setRelation('user', $user->fresh());
        app(SessionStructure::class)->apply($session, null);
        $session->unsetRelation('user');
        $session->save();
        $before = collect($session->fresh()->steps)->firstWhere('type', 'work')['pace_target'];

        $this->actingAs($user)->postJson(route('plan.first.threshold', $event), ['pace' => '5:00'])
            ->assertOk()
            ->assertJson(['still_applies' => null]);

        $this->assertEqualsWithDelta(5.0, (float) $user->runnerProfile->fresh()->threshold_speed, 0.001);
        $after = collect($session->fresh()->steps)->firstWhere('type', 'work')['pace_target'];
        $this->assertNotSame($before, $after);
        $this->assertSame('changed', $event->fresh()->first_plan_check['threshold']['state']);
    }

    public function test_a_faster_best_effort_still_applies_and_says_so(): void
    {
        Queue::fake();
        $user  = $this->athlete(threshold: 4.5);
        $event = $this->race($user);
        $this->plan($user, $event);

        $run = Activity::create([
            'user_id' => $user->id, 'strava_id' => $this->seq++, 'name' => '5 km', 'type' => 'Run',
            'distance' => 5000, 'moving_time' => 1200, 'elapsed_time' => 1200, 'start_date' => '2026-12-20 09:00:00',
        ]);
        BestEffort::create([
            'user_id' => $user->id, 'activity_id' => $run->id, 'distance_key' => '5k',
            'distance_m' => 5000, 'elapsed_time' => 1200, 'achieved_at' => $run->start_date,
        ]);

        $this->actingAs($user)->postJson(route('plan.first.threshold', $event), ['pace' => '5:30'])
            ->assertOk()
            ->assertJsonPath('still_applies.source', 'best_effort');
    }

    public function test_the_threshold_must_be_a_pace(): void
    {
        $user  = $this->athlete();
        $event = $this->race($user);
        $this->plan($user, $event);

        $this->actingAs($user)->postJson(route('plan.first.threshold', $event), ['pace' => 'schnell'])
            ->assertStatus(422)->assertJsonValidationErrors('pace');
    }

    // ── Runde 2 (Prüfer) ──────────────────────────────────────────────────

    public function test_a_triathlon_goal_gets_no_cards_and_no_endpoints(): void
    {
        Queue::fake();
        $user  = $this->athlete();
        $this->runs($user);
        $event = Event::create([
            'user_id' => $user->id, 'name' => 'Sprint', 'event_date' => '2027-06-20',
            'race_distance' => 'tri_sprint', 'sport' => 'triathlon', 'priority' => 'A',
        ])->fresh();
        $this->plan($user, $event);

        $this->page($user, $event)->assertInertia(fn ($p) => $p->where('readings', null));
        $this->actingAs($user)->postJson(route('plan.first.check', $event), ['key' => 'runs'])->assertForbidden();
        $this->actingAs($user)->postJson(route('plan.first.start', $event), ['minutes' => 200])->assertForbidden();
        $this->actingAs($user)->postJson(route('plan.first.threshold', $event), ['pace' => '5:00'])->assertForbidden();
        Queue::assertNothingPushed();
    }

    public function test_the_endpoints_end_with_the_page_after_a_day(): void
    {
        Queue::fake();
        $user = $this->athlete();
        $this->runs($user);
        $event = $this->race($user);
        $this->plan($user, $event);
        $user->forceFill(['first_plan_at' => now()->subDays(2)])->save();

        $this->actingAs($user->fresh())->postJson(route('plan.first.check', $event), ['key' => 'runs'])->assertForbidden();
        $this->actingAs($user->fresh())->postJson(route('plan.first.start', $event), ['minutes' => 200])->assertForbidden();
        $this->actingAs($user->fresh())->postJson(route('plan.first.threshold', $event), ['pace' => '5:00'])->assertForbidden();
        Queue::assertNothingPushed();
    }

    public function test_the_lowest_start_is_exactly_sixty_percent(): void
    {
        $this->assertSame(['min' => 132, 'max' => 242, 'step' => 15], \App\Services\Plan\FirstPlan::startLimits(220));

        Queue::fake();
        $user = $this->athlete();
        $this->runs($user);
        $event = $this->race($user);
        $this->plan($user, $event);

        $this->actingAs($user)->postJson(route('plan.first.start', $event), ['minutes' => 131])->assertStatus(422);
        $this->actingAs($user)->postJson(route('plan.first.start', $event), ['minutes' => 132])->assertOk();
    }

    public function test_an_own_threshold_is_named_as_entered(): void
    {
        Queue::fake();
        $user  = $this->athlete(threshold: 4.5);
        $event = $this->race($user);
        $this->plan($user, $event);

        $response = $this->actingAs($user)->postJson(route('plan.first.threshold', $event), ['pace' => '4:40'])->assertOk();

        $card = self::card($response->json('readings'), 'threshold');
        $this->assertStringContainsString('selbst eingetragen', $card['detail']);
        $this->assertStringNotContainsString('aus deinen Läufen', $card['detail']);
        $this->assertSame('changed', $card['state']);
    }

    public function test_a_faster_best_effort_keeping_the_value_is_not_changed(): void
    {
        Queue::fake();
        $user  = $this->athlete(threshold: 4.5);
        $event = $this->race($user);
        $this->plan($user, $event);

        $run = Activity::create([
            'user_id' => $user->id, 'strava_id' => $this->seq++, 'name' => '5 km', 'type' => 'Run',
            'distance' => 5000, 'moving_time' => 1200, 'elapsed_time' => 1200, 'start_date' => '2026-12-20 09:00:00',
        ]);
        BestEffort::create([
            'user_id' => $user->id, 'activity_id' => $run->id, 'distance_key' => '5k',
            'distance_m' => 5000, 'elapsed_time' => 1200, 'achieved_at' => $run->start_date,
        ]);

        $response = $this->actingAs($user)->postJson(route('plan.first.threshold', $event), ['pace' => '5:30'])->assertOk();

        $this->assertSame('kept', self::card($response->json('readings'), 'threshold')['state']);
    }

    public function test_the_steps_stay_on_the_grid_of_the_shown_week(): void
    {
        Queue::fake();
        $user = $this->athlete();
        $this->runs($user);
        $event = $this->race($user);
        $this->plan($user, $event);

        // 220 ± k · 15, dazu die Grenzen 132 und 242. 137 (132 + 5) und 147 liegen daneben.
        $this->assertTrue(\App\Services\Plan\FirstPlan::startAllowed(220, 205));
        $this->assertTrue(\App\Services\Plan\FirstPlan::startAllowed(220, 132));
        $this->assertTrue(\App\Services\Plan\FirstPlan::startAllowed(220, 242));
        $this->assertFalse(\App\Services\Plan\FirstPlan::startAllowed(220, 147));

        $this->actingAs($user)->postJson(route('plan.first.start', $event), ['minutes' => 147])
            ->assertStatus(422)->assertJsonValidationErrors('minutes');
        $this->actingAs($user)->postJson(route('plan.first.start', $event), ['minutes' => 145])->assertOk();
    }

    public function test_a_threshold_from_ich_laufen_loses_the_entered_mark(): void
    {
        $user = $this->athlete(threshold: 4.5);
        $user->runnerProfile->forceFill(['threshold_entered_on' => '2026-12-30'])->save();

        // Gleicher Wert (nur Puls geändert): die Marke bleibt.
        $this->actingAs($user)->postJson(route('runner.profile.store'), [
            'threshold_heart_rate' => 170, 'max_heart_rate' => 186, 'threshold_speed' => '4:30',
        ])->assertOk();
        $this->assertNotNull($user->runnerProfile->fresh()->threshold_entered_on);

        // Anderer Wert: wieder „aus deinen Läufen“, wie vor Schritt 6.
        $this->actingAs($user)->postJson(route('runner.profile.store'), [
            'threshold_heart_rate' => 170, 'max_heart_rate' => 186, 'threshold_speed' => '4:40',
        ])->assertOk();
        $profile = $user->runnerProfile->fresh();
        $this->assertNull($profile->threshold_entered_on);
        $this->assertSame('aus deinen Läufen', $profile->thresholdDisplay()['label']);
    }

    public function test_a_threshold_from_the_onboarding_loses_the_entered_mark(): void
    {
        $user = $this->athlete(threshold: 4.5);
        $user->runnerProfile->forceFill(['threshold_entered_on' => '2026-12-30'])->save();

        $this->actingAs($user)->postJson(route('onboarding.profile'), [
            'threshold_heart_rate' => 170, 'max_heart_rate' => 186, 'threshold_speed' => '4:40',
        ])->assertOk();

        $this->assertNull($user->runnerProfile->fresh()->threshold_entered_on);
    }

    public function test_the_list_of_sources_names_an_entered_threshold_too(): void
    {
        $user = $this->athlete(threshold: 4.5);
        $user->runnerProfile->forceFill(['threshold_entered_on' => '2027-01-02'])->save();

        $display = $user->runnerProfile->fresh()->thresholdDisplay();
        $source  = collect($display['sources'])->firstWhere('key', 'threshold');

        $this->assertSame('selbst eingetragen am 02.01.', $display['label']);
        $this->assertSame('selbst eingetragen am 02.01.', $source['label']);
        $this->assertSame('Deine Schwelle', $source['name']);
        $this->assertTrue($source['used']);
    }
}
