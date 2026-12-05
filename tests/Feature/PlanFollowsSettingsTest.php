<?php

namespace Tests\Feature;

use App\Jobs\RegeneratePlanJob;
use App\Models\Event;
use App\Models\PlanRevision;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Kraft oder Rad im Profil geändert, während ein Plan läuft: der Plan rechnet
 * gleich neu (Jan, 05.12.2026). Vorher kam die Änderung erst mit dem
 * Wochenplan am Sonntagabend an.
 *
 * Geprüft wird der Auslöser: nur was der Plan liest, nur mit laufendem Plan,
 * und nie ohne die Vormerkung am Plan — ohne sie rechnet der Job nichts.
 *
 * Feste Gegenwart: das Rennen liegt an einem festen Datum.
 */
class PlanFollowsSettingsTest extends TestCase
{
    use RefreshDatabase;

    private const NOW = '2026-12-09 10:00:00';

    private const STRENGTH = [
        'strength_enabled'       => true,
        'strength_days_per_week' => 2,
        'strength_equipment'     => ['bodyweight'],
        'strength_experience'    => 'beginner',
    ];

    private const BIKE = [
        'bike_enabled'        => true,
        'bike_season'         => 'all_year',
        'bike_purpose'        => 'both',
        'bike_max_per_week'   => 2,
        'bike_preferred_days' => ['wednesday'],
        'ftp'                 => null,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::NOW);
        CarbonImmutable::setTestNow(self::NOW);
        Queue::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /** @return array{0: User, 1: ?TrainingPlan} */
    private function athlete(bool $withPlan = true, array $profile = []): array
    {
        $user = User::factory()->onboarded()->create();

        $row = new RunnerProfile(['user_id' => $user->id]);
        $row->user_id = $user->id;
        $row->forceFill($profile)->save();

        $plan = null;
        if ($withPlan) {
            $event = Event::create([
                'user_id' => $user->id, 'name' => 'Rennen', 'event_date' => '2027-04-25',
                'race_distance' => 'half_marathon', 'priority' => 'A',
                'target_time_hours' => 1, 'target_time_minutes' => 45,
            ]);
            $plan = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => [], 'is_active' => true]);
        }

        return [$user->fresh(), $plan];
    }

    private function assertReplanned(TrainingPlan $plan): void
    {
        $this->assertTrue($plan->fresh()->needs_plan_update, 'Ohne Vormerkung rechnet der Job nichts');
        Queue::assertPushed(
            RegeneratePlanJob::class,
            fn ($job) => $job->userId === $plan->user_id && $job->reason === RegeneratePlanJob::REASON_SETTINGS,
        );
    }

    // ── Kraft ───────────────────────────────────────────────────────────────

    public function test_switching_strength_on_recalculates_the_running_plan(): void
    {
        [$user, $plan] = $this->athlete();

        $this->actingAs($user)->postJson(route('onboarding.strength'), self::STRENGTH)
            ->assertOk()
            ->assertJson(['success' => true, 'plan_updating' => true]);

        $this->assertReplanned($plan);
    }

    public function test_switching_strength_off_recalculates_too(): void
    {
        [$user, $plan] = $this->athlete(profile: ['strength_enabled' => true, 'strength_days_per_week' => 2]);

        $this->actingAs($user)->postJson(route('onboarding.strength'), ['strength_enabled' => false] + self::STRENGTH)
            ->assertJson(['plan_updating' => true]);

        $this->assertReplanned($plan);
    }

    public function test_another_number_of_strength_days_recalculates(): void
    {
        [$user, $plan] = $this->athlete(profile: ['strength_enabled' => true, 'strength_days_per_week' => 2]);

        $this->actingAs($user)->postJson(route('onboarding.strength'), ['strength_days_per_week' => 1] + self::STRENGTH)
            ->assertJson(['plan_updating' => true]);

        $this->assertReplanned($plan);
    }

    public function test_saving_the_same_strength_settings_again_changes_nothing(): void
    {
        [$user, $plan] = $this->athlete(profile: ['strength_enabled' => true, 'strength_days_per_week' => 2]);

        $this->actingAs($user)->postJson(route('onboarding.strength'), self::STRENGTH)
            ->assertOk()
            ->assertJson(['plan_updating' => false]);

        Queue::assertNotPushed(RegeneratePlanJob::class);
        $this->assertFalse($plan->fresh()->needs_plan_update);
    }

    /** Equipment und Erfahrung ändern die Übungen, keinen Tag. */
    public function test_other_equipment_alone_does_not_recalculate(): void
    {
        [$user] = $this->athlete(profile: ['strength_enabled' => true, 'strength_days_per_week' => 2]);

        $this->actingAs($user)->postJson(route('onboarding.strength'), [
            'strength_equipment' => ['kettlebell', 'band'], 'strength_experience' => 'advanced',
        ] + self::STRENGTH)->assertJson(['plan_updating' => false]);

        Queue::assertNotPushed(RegeneratePlanJob::class);
    }

    /** Die Zahl der Krafttage zählt nur, solange Kraft an ist. */
    public function test_strength_days_do_not_matter_while_strength_is_off(): void
    {
        [$user] = $this->athlete(profile: ['strength_enabled' => false, 'strength_days_per_week' => 2]);

        $this->actingAs($user)->postJson(route('onboarding.strength'), [
            'strength_enabled' => false, 'strength_days_per_week' => 3,
        ] + self::STRENGTH)->assertJson(['plan_updating' => false]);

        Queue::assertNotPushed(RegeneratePlanJob::class);
    }

    // ── Rad ─────────────────────────────────────────────────────────────────

    public function test_switching_the_bike_on_recalculates_the_running_plan(): void
    {
        [$user, $plan] = $this->athlete();

        $this->actingAs($user)->postJson(route('onboarding.bike'), self::BIKE)
            ->assertOk()
            ->assertJson(['success' => true, 'plan_updating' => true]);

        $this->assertReplanned($plan);
    }

    public function test_other_bike_days_recalculate(): void
    {
        [$user, $plan] = $this->athlete(profile: [
            'bike_enabled' => true, 'bike_season' => 'all_year', 'bike_purpose' => 'both',
            'bike_max_per_week' => 2, 'bike_preferred_days' => ['wednesday'],
        ]);

        $this->actingAs($user)->postJson(route('onboarding.bike'), ['bike_preferred_days' => ['wednesday', 'saturday']] + self::BIKE)
            ->assertJson(['plan_updating' => true]);

        $this->assertReplanned($plan);
    }

    /** Die FTP ändert Wattzahlen, keinen Tag. */
    public function test_a_new_ftp_alone_does_not_recalculate(): void
    {
        [$user] = $this->athlete(profile: [
            'bike_enabled' => true, 'bike_season' => 'all_year', 'bike_purpose' => 'both',
            'bike_max_per_week' => 2, 'bike_preferred_days' => ['wednesday'], 'ftp' => 200,
        ]);

        $this->actingAs($user)->postJson(route('onboarding.bike'), ['ftp' => 230] + self::BIKE)
            ->assertOk()
            ->assertJson(['plan_updating' => false]);

        Queue::assertNotPushed(RegeneratePlanJob::class);
        $this->assertSame(230, $user->runnerProfile->fresh()->ftp);
    }

    public function test_bike_settings_do_not_matter_while_the_bike_is_off(): void
    {
        [$user] = $this->athlete();

        $this->actingAs($user)->postJson(route('onboarding.bike'), ['bike_enabled' => false, 'bike_max_per_week' => 3] + self::BIKE)
            ->assertJson(['plan_updating' => false]);

        Queue::assertNotPushed(RegeneratePlanJob::class);
    }

    // ── Wann nichts zu rechnen ist ──────────────────────────────────────────

    public function test_without_a_running_plan_nothing_is_started(): void
    {
        [$user] = $this->athlete(withPlan: false);

        $this->actingAs($user)->postJson(route('onboarding.strength'), self::STRENGTH)
            ->assertOk()
            ->assertJson(['plan_updating' => false]);
        $this->actingAs($user)->postJson(route('onboarding.bike'), self::BIKE)
            ->assertJson(['plan_updating' => false]);

        Queue::assertNotPushed(RegeneratePlanJob::class);
        $this->assertTrue($user->runnerProfile->fresh()->strength_enabled, 'Gespeichert wird trotzdem');
    }

    public function test_a_plan_that_is_switched_off_is_not_recalculated(): void
    {
        [$user, $plan] = $this->athlete();
        $plan->update(['is_active' => false]);

        $this->actingAs($user)->postJson(route('onboarding.strength'), self::STRENGTH)
            ->assertJson(['plan_updating' => false]);

        Queue::assertNotPushed(RegeneratePlanJob::class);
        $this->assertFalse($plan->fresh()->needs_plan_update);
    }

    public function test_another_athletes_plan_is_left_alone(): void
    {
        [$user]         = $this->athlete();
        [, $otherPlan]  = $this->athlete();

        $this->actingAs($user)->postJson(route('onboarding.strength'), self::STRENGTH)->assertOk();

        $this->assertFalse($otherPlan->fresh()->needs_plan_update);
    }

    // ── Der Auslöser selbst ─────────────────────────────────────────────────

    /** Sofort, ohne die Sechs-Stunden-Sperre — aber die Einheit von heute bleibt. */
    public function test_a_change_in_the_profile_is_immediate_and_leaves_today_alone(): void
    {
        $job = new RegeneratePlanJob(1, RegeneratePlanJob::REASON_SETTINGS);

        $this->assertTrue((new \ReflectionMethod(RegeneratePlanJob::class, 'isImmediate'))->invoke($job));
        $this->assertSame('2026-12-09', (new \ReflectionMethod(RegeneratePlanJob::class, 'frozenThrough'))->invoke($job));
        $this->assertSame('settings', (new \ReflectionMethod(RegeneratePlanJob::class, 'revisionLabel'))->invoke($job));
    }

    public function test_the_history_names_the_change_in_the_profile(): void
    {
        $revision = new PlanRevision(['triggered_by' => 'settings']);

        $this->assertSame('Nach deiner Änderung im Profil', $revision->triggerLabel());
    }

    public function test_the_job_waits_until_the_profile_has_saved_everything(): void
    {
        [$user] = $this->athlete();

        $this->assertTrue(RegeneratePlanJob::request($user->id, RegeneratePlanJob::REASON_SETTINGS, delaySeconds: 20));

        Queue::assertPushed(RegeneratePlanJob::class, fn ($job) => $job->delay instanceof \DateTimeInterface
            && Carbon::instance($job->delay)->equalTo(now()->addSeconds(20)));
    }

    // ── Zielprüfung: „Ziel anpassen“ rechnet wirklich neu ───────────────────

    /**
     * Bis 05.12.2026 startete `adjust()` den Job, ohne den Plan vorzumerken —
     * der Job fand nichts zu rechnen und endete.
     */
    public function test_adjusting_the_goal_marks_the_plan_and_starts_the_job(): void
    {
        [$user, $plan] = $this->athlete();

        $this->actingAs($user)->postJson(route('goal-check.adjust'), ['hours' => 1, 'minutes' => 50])->assertOk();

        $this->assertTrue($plan->fresh()->needs_plan_update);
        Queue::assertPushed(RegeneratePlanJob::class, fn ($job) => $job->reason === RegeneratePlanJob::REASON_AVAILABILITY);
    }
}
