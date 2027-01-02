<?php

namespace Tests\Feature;

use App\Http\Controllers\WeekAvailabilityController;
use App\Jobs\RegeneratePlanJob;
use App\Models\Activity;
use App\Models\Event;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Models\WeekFeeling;
use App\Services\Admin\AdminPushService;
use App\Services\FatigueCheck;
use App\Services\PeriodizationService;
use App\Services\PlanContextBuilder;
use App\Services\ReturnToRunService;
use App\Services\WebPushService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * „Wie war deine Woche?“ (Jan, 02.01.2027, nur mit Vorschau): die Antwort
 * auf eine Woche wirkt auf die Woche danach.
 */
class WeekFeelingTest extends TestCase
{
    use RefreshDatabase;

    private const SUNDAY = '2027-01-10';
    private const RATED  = '2027-01-04';
    private const NEXT   = '2027-01-11';

    private int $seq = 1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->at(self::SUNDAY . ' 16:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function at(string $time): void
    {
        Carbon::setTestNow($time);
        CarbonImmutable::setTestNow($time);
        WeekFeeling::forget();
    }

    private function athlete(bool $preview = true): User
    {
        $user = User::factory()->onboarded()->create();
        $user->forceFill(['preview_enabled' => $preview, 'push_notifications_enabled' => true])->save();
        $days = [];
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
            $days[$day] = ['available' => true, 'duration_min' => 120];
        }
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 5.0, 'weekly_availability' => $days]);
        for ($w = 6; $w >= 1; $w--) {
            foreach ([8, 10, 12] as $i => $km) {
                $date = CarbonImmutable::parse(self::RATED)->subWeeks($w - 1)->addDays($i * 2)->toDateString();
                Activity::create([
                    'user_id' => $user->id, 'strava_id' => $this->seq++, 'name' => 'Lauf', 'type' => 'Run',
                    'distance' => $km * 1000, 'moving_time' => $km * 330, 'elapsed_time' => $km * 330,
                    'start_date' => "{$date} 07:00:00",
                ]);
            }
        }

        return $user->fresh();
    }

    private function race(User $user, array $extra = []): Event
    {
        $event = Event::create(array_merge([
            'user_id' => $user->id, 'name' => 'Halbmarathon', 'event_date' => '2027-05-02',
            'race_distance' => 'half_marathon', 'priority' => 'A',
            'target_time_hours' => 1, 'target_time_minutes' => 45,
            'plan_start_date' => '2026-12-07',
        ], $extra));
        $plan = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => []]);
        $plan->forceFill(['is_active' => true])->save();

        return $event;
    }

    private function feel(User $user, string $answer, string $week = self::RATED): void
    {
        WeekFeeling::create(['user_id' => $user->id, 'week_start' => $week, 'answer' => $answer]);
        WeekFeeling::forget();
    }

    private function week(Event $event, string $monday = self::NEXT): array
    {
        return app(PeriodizationService::class)->forWeek($event->fresh(), CarbonImmutable::parse($monday));
    }

    private function base(Event $event, string $monday = self::NEXT): array
    {
        return app(PeriodizationService::class)->baseWeek($event->fresh(), CarbonImmutable::parse($monday));
    }

    public function test_too_hard_takes_fifteen_percent_and_one_hard_session_off_next_week(): void
    {
        $user  = $this->athlete();
        $event = $this->race($user);
        $base  = $this->base($event);
        $this->assertSame(1.0, (float) $base['volume_factor'], 'Testwoche ist eine Belastungswoche');

        $before = app(PlanContextBuilder::class)->build($user, $event->fresh(), [], CarbonImmutable::parse('2027-01-17'), persist: false)->skeleton['budgets'];
        $this->feel($user, 'hard');
        $after  = app(PlanContextBuilder::class)->build($user, $event->fresh(), [], CarbonImmutable::parse('2027-01-17'), persist: false)->skeleton['budgets'];

        $this->assertEqualsWithDelta($before['2027-W02'] * 0.85, $after['2027-W02'], 0.01);
        $week = $this->week($event);
        $this->assertSame(max(0, $base['max_hard'] - 1), $week['max_hard']);
        $this->assertSame('Nächste Woche etwas weniger, eine harte Einheit wird locker.', WeekFeeling::effectFor($event->fresh(), CarbonImmutable::parse(self::NEXT))['sentence']);
    }

    public function test_too_hard_in_a_lighter_week_keeps_the_smaller_factor(): void
    {
        $user  = $this->athlete();
        // Rennen am 17.01.: die Woche ab 11.01. ist die Rennwoche (Faktor 0,5).
        $event = $this->race($user, ['event_date' => '2027-01-17']);
        $this->feel($user, 'hard');
        $week = $this->week($event);

        $this->assertSame('race_week', $week['phase']);
        $this->assertSame(0.5, (float) $week['volume_factor']);
        $this->assertSame($this->base($event)['max_hard'], $week['max_hard'], 'das Rennen bleibt');
        $this->assertSame('Die nächste Woche ist ohnehin leichter.', WeekFeeling::effectFor($event->fresh(), CarbonImmutable::parse(self::NEXT))['sentence']);
    }

    public function test_too_easy_grows_with_the_next_step_for_one_week(): void
    {
        $user  = $this->athlete();
        $event = $this->race($user);
        $this->feel($user, 'easy');

        $effect = WeekFeeling::effectFor($event->fresh(), CarbonImmutable::parse(self::NEXT));
        $this->assertSame('harder', $effect['kind']);
        $this->assertSame(10.0, $effect['pct']);
        $this->assertEqualsWithDelta(1.10 / 1.08, $this->week($event)['volume_factor'], 0.0001);
        $this->assertSame(1.0, (float) $this->week($event, '2027-01-18')['volume_factor'], 'nur diese eine Woche');
        $this->assertNull($event->fresh()->volume_step, 'die Stufe am Rennen bleibt');

        $bold = $this->race($this->athlete(), ['volume_step' => 'bold']);
        $this->feel(User::find($bold->user_id), 'easy');
        $this->assertSame(10.0, WeekFeeling::effectFor($bold->fresh(), CarbonImmutable::parse(self::NEXT))['pct']);
        $this->assertEqualsWithDelta(1.0, $this->week($bold)['volume_factor'], 0.0001);
    }

    public function test_too_easy_is_blocked_in_taper_race_week_comeback_and_fatigue(): void
    {
        $user = $this->athlete();
        // Taper: HM am 24.01., Woche ab 11.01. liegt hinter der Spitzenwoche.
        $taper = $this->race($user, ['event_date' => '2027-01-24']);
        $this->feel($user, 'easy');
        $this->assertSame('du bist im Taper', WeekFeeling::effectFor($taper->fresh(), CarbonImmutable::parse(self::NEXT))['blocked']);

        $u2 = $this->athlete();
        $raceWeek = $this->race($u2, ['event_date' => '2027-01-17']);
        $this->feel($u2, 'easy');
        $this->assertNotNull(WeekFeeling::effectFor($raceWeek->fresh(), CarbonImmutable::parse(self::NEXT))['blocked']);

        $u3 = $this->athlete();
        $event = $this->race($u3);
        $this->feel($u3, 'easy');
        $this->mock(ReturnToRunService::class, fn ($m) => $m->shouldReceive('forPlan')->andReturn(['step' => 1]));
        $effect = WeekFeeling::effectFor($event->fresh(), CarbonImmutable::parse(self::NEXT));
        $this->assertSame('du steigst gerade wieder ein', $effect['blocked']);
        $this->assertSame('Diesmal nicht mehr: du steigst gerade wieder ein.', $effect['sentence']);
        $this->assertSame(1.0, (float) $this->week($event)['volume_factor']);

        $u4 = $this->athlete();
        $event4 = $this->race($u4);
        $this->feel($u4, 'easy');
        $this->mock(ReturnToRunService::class, fn ($m) => $m->shouldReceive('forPlan')->andReturn(null));
        $this->mock(FatigueCheck::class, function ($m) {
            $m->shouldReceive('isFatigued')->andReturn(true);
            $m->shouldReceive('signals')->andReturn([1, 2]);
        });
        $this->assertSame('Uhr und Tagesform zeigen Ermüdung', WeekFeeling::effectFor($event4->fresh(), CarbonImmutable::parse(self::NEXT))['blocked']);
    }

    public function test_twice_too_easy_without_a_completed_week_does_nothing_the_second_time(): void
    {
        $user  = $this->athlete();
        $event = $this->race($user);
        $this->feel($user, 'easy', '2026-12-28');
        $this->feel($user, 'easy');

        $effect = WeekFeeling::effectFor($event->fresh(), CarbonImmutable::parse(self::NEXT));
        $this->assertSame('none', $effect['kind']);
        $this->assertNotNull($effect['blocked']);

        // Geschafft (jede Planeinheit erledigt, mindestens zwei): dann wirkt sie.
        $plan = TrainingPlan::where('event_id', $event->id)->first();
        foreach (['2027-01-05', '2027-01-07'] as $date) {
            TrainingSession::create(['user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $event->id,
                'planned_date' => $date, 'type' => 'easy_run', 'title' => 'Locker', 'intensity' => 'low', 'status' => 'completed']);
        }
        WeekFeeling::forget();
        $this->assertSame('harder', WeekFeeling::effectFor($event->fresh(), CarbonImmutable::parse(self::NEXT))['kind']);
    }

    public function test_ok_only_stores_and_triathlon_and_no_preview_have_no_effect(): void
    {
        $user  = $this->athlete();
        $event = $this->race($user);
        $this->feel($user, 'ok');
        $this->assertSame('Dann bleibt es so.', WeekFeeling::effectFor($event->fresh(), CarbonImmutable::parse(self::NEXT))['sentence']);
        $this->assertSame(1.0, (float) $this->week($event)['volume_factor']);

        $tri = $this->athlete();
        $triEvent = $this->race($tri, ['sport' => 'triathlon', 'race_distance' => 'tri_olympic']);
        $this->feel($tri, 'hard');
        $this->assertSame('none', WeekFeeling::effectFor($triEvent->fresh(), CarbonImmutable::parse(self::NEXT))['kind']);

        $plain = $this->athlete(preview: false);
        $plainEvent = $this->race($plain);
        $this->feel($plain, 'hard');
        $this->assertSame(1.0, (float) $this->week($plainEvent)['volume_factor']);
    }

    public function test_an_open_goal_gets_the_question_too(): void
    {
        $user  = $this->athlete();
        $event = $this->race($user, ['goal_type' => 'open', 'open_focus' => 'maintain', 'event_date' => '2027-03-28']);
        $this->feel($user, 'easy');
        $effect = WeekFeeling::effectFor($event->fresh(), CarbonImmutable::parse(self::NEXT));
        $this->assertSame(5.0, $effect['pct']);
    }

    // ── Route ────────────────────────────────────────────────────────────────

    public function test_the_route_needs_the_preview(): void
    {
        $user = $this->athlete(preview: false);
        $this->race($user);
        $this->actingAs($user)->postJson(route('week-feel.store'), ['answer' => 'hard'])->assertForbidden();
        $this->assertSame(0, WeekFeeling::count());
    }

    public function test_an_answer_is_stored_and_a_written_next_week_is_recalculated_and_counts(): void
    {
        Queue::fake();
        $user  = $this->athlete();
        $event = $this->race($user);

        $this->actingAs($user)->postJson(route('week-feel.store'), ['answer' => 'hard'])
            ->assertOk()->assertJson(['answer' => 'hard', 'replanning' => false]);
        $this->assertSame('hard', WeekFeeling::answerFor($user->id, CarbonImmutable::parse(self::RATED)));
        Queue::assertNothingPushed();

        $plan = TrainingPlan::where('event_id', $event->id)->first();
        TrainingSession::create(['user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $event->id,
            'planned_date' => '2027-01-12', 'type' => 'easy_run', 'title' => 'Locker', 'intensity' => 'low', 'status' => 'planned']);
        $this->at(self::SUNDAY . ' 19:30');
        $this->actingAs($user)->postJson(route('week-feel.store'), ['answer' => 'easy'])
            ->assertOk()->assertJson(['answer' => 'easy', 'replanning' => true]);
        Queue::assertPushed(RegeneratePlanJob::class, fn ($j) => $j->reason === RegeneratePlanJob::REASON_WEEK_FEEL && $j->week === self::NEXT);
        $this->assertSame('Nach deiner Wochenantwort', (new \App\Models\PlanRevision(['triggered_by' => 'week_feel']))->triggerLabel());
    }

    public function test_the_session_remembers_the_answer_it_was_built_on(): void
    {
        $user  = $this->athlete();
        $event = $this->race($user);
        $context = app(PlanContextBuilder::class)->build($user, $event->fresh(), [], CarbonImmutable::parse('2027-01-17'), persist: false);
        $this->assertNull($context->weekFeelMark(self::NEXT));

        $this->feel($user, 'hard');
        $context = app(PlanContextBuilder::class)->build($user, $event->fresh(), [], CarbonImmutable::parse('2027-01-17'), persist: false);
        $this->assertSame('easier', $context->weekFeelMark('2027-01-13'));
        $this->assertNull($context->weekFeelMark('2027-01-10'));

        $plan = TrainingPlan::where('event_id', $event->id)->first();
        $s = TrainingSession::create(['user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $event->id,
            'planned_date' => '2027-01-13', 'type' => 'easy_run', 'title' => 'Locker', 'intensity' => 'low', 'status' => 'planned', 'distance_km' => 8]);
        $split = app(\App\Services\PlanDeltaService::class)->split($context->skeleton, collect([$s]), null, null, null, fn ($d) => $context->weekFeelMark($d));
        $this->assertContains('2027-01-13', $split['stale']);
    }

    // ── Sonntagsfrage und Push ───────────────────────────────────────────────

    public function test_with_preview_the_question_starts_at_three_on_sunday(): void
    {
        $user = $this->athlete();
        $this->race($user);

        $this->at(self::SUNDAY . ' 14:30');
        $this->assertFalse(WeekAvailabilityController::isDue($user->runnerProfile, true));
        $this->assertTrue(WeekAvailabilityController::isDue($user->runnerProfile, false));

        $this->at(self::SUNDAY . ' 15:00');
        $this->assertTrue(WeekAvailabilityController::isDue($user->runnerProfile, true));
        $card = \App\Http\Controllers\WeekFeelController::card($user);
        $this->assertSame(self::RATED, $card['week_start']);
        $this->assertNull($card['answer']);
    }

    public function test_push_at_three_for_preview_reminder_at_six_only_without_answer(): void
    {
        $preview   = $this->athlete();
        $this->race($preview);
        $answered  = $this->athlete();
        $this->race($answered);
        $this->feel($answered, 'ok');
        $plain     = $this->athlete(preview: false);
        $this->race($plain);
        foreach ([$preview, $answered, $plain] as $u) {
            \App\Models\PushSubscription::create(['user_id' => $u->id, 'endpoint' => 'https://fcm.googleapis.com/x' . $u->id, 'public_key' => 'k', 'auth_token' => 'a']);
        }

        $notified = [];
        $pushed   = [];
        $this->mock(AdminPushService::class, function ($m) use (&$notified) {
            $m->shouldReceive('notify')->andReturnUsing(function ($u, $title) use (&$notified) { $notified[] = [$u->id, $title]; return 'push'; });
        });
        $this->mock(WebPushService::class, function ($m) use (&$pushed) {
            $m->shouldReceive('sendToUser')->andReturnUsing(function ($u, $title) use (&$pushed) { $pushed[] = [$u->id, $title]; });
        });

        $this->at(self::SUNDAY . ' 15:00');
        $this->artisan('push:week-check', ['--at' => 15])->assertSuccessful();
        $this->assertSame([[$preview->id, 'Wie war deine Woche?'], [$answered->id, 'Wie war deine Woche?']], $notified);
        $this->assertSame([], $pushed, 'ohne Vorschau erst um 18 Uhr');

        $notified = [];
        $this->at(self::SUNDAY . ' 18:00');
        $this->artisan('push:week-check', ['--at' => 18])->assertSuccessful();
        $this->assertSame([[$preview->id, 'Noch kurz: Wie war deine Woche?']], $notified);
        $this->assertSame([$plain->id], array_column($pushed, 0));
    }

    // ── Befunde der Prüfung (02.01.2027) ─────────────────────────────────────

    public function test_norwegian_too_hard_promises_no_hard_session_less(): void
    {
        // Im norwegischen Modell liest das Gerüst `max_hard` nicht; der Satz
        // darf also nur weniger Umfang versprechen.
        $user  = $this->athlete();
        $event = $this->race($user);
        $user->runnerProfile->forceFill(['training_model' => 'norwegian'])->save();
        $this->feel($user, 'hard');

        $effect = WeekFeeling::effectFor($event->fresh(), CarbonImmutable::parse(self::NEXT));
        $this->assertSame('Nächste Woche etwas weniger.', $effect['sentence']);
        $this->assertSame(0, $effect['max_hard_delta']);
        $this->assertSame(0.85, (float) $this->week($event)['volume_factor']);
    }

    public function test_before_seven_on_sunday_a_written_week_gets_no_limit_message(): void
    {
        Queue::fake();
        $user  = $this->athlete();
        $event = $this->race($user);
        $plan  = TrainingPlan::where('event_id', $event->id)->first();
        TrainingSession::create(['user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $event->id,
            'planned_date' => '2027-01-12', 'type' => 'easy_run', 'title' => 'Locker', 'intensity' => 'low', 'status' => 'planned']);

        $this->actingAs($user)->postJson(route('week-feel.store'), ['answer' => 'hard'])
            ->assertOk()->assertJson(['replanning' => false, 'limit' => null]);

        // Nach 19 Uhr mit verbrauchten Neuberechnungen kommt die Meldung.
        $this->at(self::SUNDAY . ' 19:30');
        foreach (range(1, \App\Services\Plan\ManualReplan::LIMIT) as $_) {
            \App\Services\Plan\ManualReplan::count($user->id);
        }
        $this->actingAs($user)->postJson(route('week-feel.store'), ['answer' => 'hard'])
            ->assertOk()->assertJson(['replanning' => false, 'limit' => \App\Services\Plan\ManualReplan::LIMIT_MESSAGE]);
    }

    public function test_too_easy_is_blocked_by_the_same_comeback_as_the_plan(): void
    {
        $user  = $this->athlete();
        $event = $this->race($user);
        $plan  = TrainingPlan::where('event_id', $event->id)->first();
        // Erschöpfung kennt nur der Plan (Absagen), nicht die Karte.
        TrainingSession::create(['user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $event->id,
            'planned_date' => '2027-01-08', 'type' => 'tempo_run', 'title' => 'Schwelle', 'intensity' => 'high',
            'status' => 'skipped', 'skip_reason' => 'Erschöpft']);
        $this->feel($user, 'easy');

        $this->assertSame('du steigst gerade wieder ein', WeekFeeling::effectFor($event->fresh(), CarbonImmutable::parse(self::NEXT))['blocked']);
    }

    public function test_the_answers_go_with_the_account(): void
    {
        $user = $this->athlete();
        $this->feel($user, 'hard');
        $this->assertSame(1, WeekFeeling::where('user_id', $user->id)->count());

        $user->delete();
        $this->assertSame(0, WeekFeeling::where('user_id', $user->id)->count());
    }
}
