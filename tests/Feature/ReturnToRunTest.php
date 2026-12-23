<?php

namespace Tests\Feature;

use App\Jobs\RegeneratePlanJob;
use App\Models\Activity;
use App\Models\Event;
use App\Models\PlanRevision;
use App\Models\RunnerProfile;
use App\Models\TrainingPlan;
use App\Models\TrainingSession;
use App\Models\User;
use App\Models\WellbeingEntry;
use App\Services\AI\TrainingPlanGenerator;
use App\Services\PlanContext;
use App\Services\PlanContextBuilder;
use App\Services\PlanDeltaService;
use App\Services\ReturnToRunService;
use App\Services\WebPushService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Wiedereinstieg: eine Regel für die Karte auf Heute und für den Plan
 * (05.12.2026, Jan).
 *
 * Jan kam am 04.12. aus vier Tagen Antibiotikum-Pause zurück. Die Pause
 * stand im Coach-Chat, die Karte kannte sie nicht (sie wartete auf eine
 * Lauflücke von sieben Tagen), und der Plan erfuhr erst bei der nächsten
 * Neuberechnung davon. Umgekehrt zeigte die Karte nach einer bloßen
 * Lauflücke „max. 30 min, kein Tempo“, während der Plan normal weiterlief.
 *
 * Jetzt: die Karte kommt nach Krankheit oder Verletzung, ab dem ersten Tag
 * danach, und der Plan steht am Morgen auf derselben Stufe.
 */
class ReturnToRunTest extends TestCase
{
    use RefreshDatabase;

    /** Samstag. Die Pause lief Montag bis Donnerstag. */
    private const NOW = '2026-12-05 12:00:00';

    private int $seq = 1000;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::NOW);
        Queue::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function athlete(): User
    {
        $user = User::factory()->onboarded()->create(['name' => 'Jan Tester']);

        $days = [];
        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
            $days[$day] = ['available' => true, 'duration_min' => 90];
        }
        RunnerProfile::create(['user_id' => $user->id, 'threshold_speed' => 5.0, 'weekly_availability' => $days]);

        return $user->refresh();
    }

    private function addRun(User $user, string $date): Activity
    {
        return Activity::create([
            'user_id' => $user->id, 'source' => Activity::SOURCE_GARMIN, 'garmin_activity_id' => $this->seq++,
            'name' => 'Lauf', 'type' => 'Run', 'distance' => 8000, 'moving_time' => 2700, 'elapsed_time' => 2700,
            'average_speed' => 2.96, 'start_date' => $date . ' 07:30:00',
        ]);
    }

    private function tagesform(User $user, string $date, bool $sick = false, bool $injured = false): void
    {
        WellbeingEntry::create([
            'user_id' => $user->id, 'date' => $date,
            'energy_level' => 6, 'mood' => 6, 'sleep_quality' => 6, 'muscle_soreness' => 3, 'stress_level' => 4,
            'is_sick' => $sick, 'is_injured' => $injured,
        ]);
    }

    /** Die Pause aus dem Coach-Chat, gesetzt am Montag, wie `set_pause` es tut. */
    private function pause(User $user, string $from, string $until, string $reason): void
    {
        $now = Carbon::now();
        Carbon::setTestNow($from . ' 09:00:00');
        $user->runnerProfile->startPause($until, $reason);
        Carbon::setTestNow($now);
    }

    private function card(User $user): ?array
    {
        return app(ReturnToRunService::class)->statusFor($user->fresh());
    }

    private function plan(User $user): ?array
    {
        return app(ReturnToRunService::class)->forPlan($user->fresh());
    }

    private function gentle(User $user): ?array
    {
        return app(ReturnToRunService::class)->gentleFor($user->fresh());
    }

    /** Rennen und aktiver Plan, wie ihn die Plan-Jobs erwarten. */
    private function withPlan(User $user): TrainingPlan
    {
        $event = Event::create([
            'user_id' => $user->id, 'name' => 'Zielrennen', 'event_date' => '2027-04-11',
            'race_distance' => 'half_marathon', 'priority' => 'A',
            'target_time_hours' => 1, 'target_time_minutes' => 45,
        ]);
        $plan = TrainingPlan::create(['user_id' => $user->id, 'event_id' => $event->id, 'sessions' => []]);
        $plan->forceFill(['is_active' => true, 'needs_plan_update' => false])->save();

        return $plan;
    }

    /** Ein Modell, das für jeden offenen Tag des Gerüsts genau dessen Slots liefert. */
    private function fakeGenerator(int $times): void
    {
        $this->mock(TrainingPlanGenerator::class, function ($m) use ($times) {
            $m->shouldReceive('withCoach')->andReturnSelf();
            $m->shouldReceive('forUser')->andReturnSelf();
            $m->shouldReceive('generateEventTrainingPlan')->times($times)->andReturnUsing(function (PlanContext $c) {
                $out = [];
                foreach ($c->skeleton['days'] as $date => $day) {
                    if ($day['finalized'] || ! empty($day['kept'])) {
                        continue;
                    }
                    $types = ($day['available'] && empty($day['rest']) && ! empty($day['slots']))
                        ? array_column($day['slots'], 'type') : ['rest'];
                    foreach ($types as $type) {
                        $out[] = [
                            'date' => $date, 'type' => $type, 'title' => 'NEU', 'description' => '',
                            'distance_km' => $type === 'rest' ? 0 : 8, 'duration_min' => $type === 'rest' ? 0 : 48,
                            'intensity' => $type === 'rest' ? 'rest' : 'low',
                        ];
                    }
                }

                return $out;
            });
        });
    }

    private function regenerate(User $user, string $reason): void
    {
        // Wie `plan:auto-update` es tut, bevor der Job startet.
        TrainingPlan::where('user_id', $user->id)->where('is_active', true)->update(['needs_plan_update' => true]);

        (new RegeneratePlanJob($user->id, $reason))->handle(
            app(TrainingPlanGenerator::class), app(WebPushService::class), app(PlanContextBuilder::class),
        );
    }

    // ── Die Karte ─────────────────────────────────────────────────────────

    /** Jans Fall: vier Tage Pause, die Lauflücke ist kürzer als eine Woche. */
    public function test_the_card_knows_the_illness_pause_from_the_chat(): void
    {
        $user = $this->athlete();
        $this->addRun($user, '2026-11-27');
        $this->addRun($user, '2026-11-29');
        $this->pause($user, '2026-11-30', '2026-12-03', 'Antibiotikum');

        // In der Pause: keine Karte, der Plan weiß aber schon Bescheid.
        Carbon::setTestNow('2026-12-02 08:00:00');
        $this->assertNull($this->card($user));
        $this->assertSame(1, $this->plan($user)['step']);

        // Der erste Tag danach.
        Carbon::setTestNow('2026-12-04 08:00:00');
        $card = $this->card($user);
        $this->assertNotNull($card, 'Die Karte steht am ersten Tag nach der Pause');
        $this->assertSame('sick', $card['trigger']);
        $this->assertSame('Krankheit', $card['trigger_label']);
        $this->assertSame(1, $card['step']);
        $this->assertTrue($card['pre_return']);
        $this->assertSame('2026-12-03', $card['break_at']);
        $this->assertSame(30, $card['current']['max_min']);
    }

    public function test_the_step_counts_the_runs_after_the_last_ill_day(): void
    {
        $user = $this->athlete();
        $this->pause($user, '2026-11-30', '2026-12-03', 'Grippe');
        // Ein Lauf am letzten Pausentag ist noch kein Wiedereinstieg.
        $this->addRun($user, '2026-12-03');

        $this->assertSame(1, $this->card($user)['step']);

        $this->addRun($user, '2026-12-04');
        $card = $this->card($user);
        $this->assertSame(2, $card['step']);
        $this->assertFalse($card['pre_return']);

        $this->addRun($user, '2026-12-05');
        $this->assertSame(3, $this->card($user)['step']);
    }

    public function test_a_pause_for_an_injury_reads_as_injury(): void
    {
        $user = $this->athlete();
        $this->pause($user, '2026-11-28', '2026-12-04', 'Zerrung in der Wade');

        $card = $this->card($user);
        $this->assertSame('injured', $card['trigger']);
        $this->assertSame('Verletzung', $card['trigger_label']);
        $this->assertSame('injured:2026-12-04', $this->plan($user)['key']);
    }

    public function test_a_pause_that_ended_early_starts_the_comeback_the_same_day(): void
    {
        $user = $this->athlete();
        $this->pause($user, '2026-11-30', '2026-12-10', 'Erkältung');

        $this->assertNull($this->card($user), 'Die Pause läuft noch');

        $user->runnerProfile->refresh()->endPause();

        $card = $this->card($user);
        $this->assertSame(1, $card['step']);
        $this->assertSame('2026-12-04', $card['break_at']);
    }

    public function test_sick_in_the_tagesform_shows_the_card_the_day_after(): void
    {
        $user = $this->athlete();
        $this->addRun($user, '2026-12-01');
        $this->tagesform($user, '2026-12-03', sick: true);
        $this->tagesform($user, '2026-12-04', sick: true);

        $card = $this->card($user);
        $this->assertSame('sick', $card['trigger']);
        $this->assertSame(1, $card['step']);
        $this->assertSame('2026-12-04', $card['break_at']);
    }

    public function test_injured_in_the_tagesform_is_step_one_injured(): void
    {
        $user = $this->athlete();
        $this->addRun($user, '2026-11-10');
        $this->tagesform($user, '2026-11-30', injured: true);

        $card = $this->card($user);
        $this->assertSame('injured', $card['trigger']);
        $this->assertSame(1, $card['step']);
        $this->assertTrue($card['pre_return']);
    }

    public function test_no_card_while_still_sick_today(): void
    {
        $user = $this->athlete();
        $this->tagesform($user, '2026-12-04', sick: true);
        $this->tagesform($user, '2026-12-05', sick: true);

        $this->assertNull($this->card($user));
        $this->assertNull($this->gentle($user), 'Wer heute krank ist, steigt nicht ein');

        // Der Plan plant die Zeit danach schon als Wiedereinstieg.
        $plan = $this->plan($user);
        $this->assertSame(1, $plan['step']);
        $this->assertSame('sick:2026-12-05', $plan['key']);
    }

    public function test_a_session_skipped_as_sick_counts(): void
    {
        $user = $this->athlete();
        TrainingSession::create([
            'user_id' => $user->id, 'planned_date' => '2026-12-03', 'type' => 'easy_run', 'title' => 'Lockerer Lauf',
            'intensity' => 'low', 'status' => 'skipped', 'skip_reason' => 'Krank',
        ]);

        $card = $this->card($user);
        $this->assertSame('sick', $card['trigger']);
        $this->assertSame('2026-12-03', $card['break_at']);
        $this->assertSame('sick:2026-12-03', $this->plan($user)['key']);
    }

    public function test_the_latest_illness_wins(): void
    {
        $user = $this->athlete();
        $this->pause($user, '2026-11-20', '2026-11-24', 'Grippe');
        $this->addRun($user, '2026-11-26');
        $this->addRun($user, '2026-11-28');
        $this->tagesform($user, '2026-12-03', injured: true);

        $card = $this->card($user);
        $this->assertSame('injured', $card['trigger']);
        $this->assertSame(1, $card['step'], 'Gezählt wird ab der Verletzung, nicht ab der Grippe');
    }

    public function test_the_ladder_ends_after_five_runs(): void
    {
        $user = $this->athlete();
        $this->tagesform($user, '2026-11-24', sick: true);
        foreach (['2026-11-26', '2026-11-28', '2026-11-30', '2026-12-02'] as $date) {
            $this->addRun($user, $date);
        }

        // Stufe 5: die Karte sagt „Zurück im Normalbetrieb“, der Plan läuft normal.
        $this->assertSame(5, $this->card($user)['step']);
        $this->assertNull($this->plan($user));

        $this->addRun($user, '2026-12-04');
        $this->assertNull($this->card($user));
    }

    public function test_an_illness_older_than_four_weeks_is_over(): void
    {
        $user = $this->athlete();
        $this->tagesform($user, '2026-11-06', sick: true);

        $this->assertNull($this->card($user));
        $this->assertNull($this->plan($user));
    }

    // ── Keine Karte nach einer bloßen Lauflücke ───────────────────────────

    public function test_a_gap_without_illness_shows_no_card_and_changes_no_plan(): void
    {
        $user = $this->athlete();
        foreach (['2026-10-26', '2026-10-28', '2026-10-30'] as $date) {
            $this->addRun($user, $date);
        }
        $this->addRun($user, '2026-12-03'); // der erste Lauf nach fünf Wochen

        $this->assertNull($this->card($user));
        $this->assertNull($this->plan($user));

        // Nur der Tagesvorschlag und die härteren Vorschläge bleiben vorsichtig.
        $gentle = $this->gentle($user);
        $this->assertSame('break', $gentle['trigger']);
        $this->assertSame(2, $gentle['step']);
    }

    public function test_a_holiday_pause_is_no_comeback(): void
    {
        $user = $this->athlete();
        foreach (['2026-11-10', '2026-11-12', '2026-11-14'] as $date) {
            $this->addRun($user, $date);
        }
        $this->pause($user, '2026-11-21', '2026-12-04', 'Urlaub');

        $this->assertNull($this->card($user));
        $this->assertNull($this->plan($user));
        $this->assertSame('break', $this->gentle($user)['trigger']);
    }

    public function test_continuous_training_has_no_phase(): void
    {
        $user = $this->athlete();
        foreach (['2026-11-18', '2026-11-21', '2026-11-24', '2026-11-27', '2026-11-30', '2026-12-03'] as $date) {
            $this->addRun($user, $date);
        }

        $this->assertNull($this->card($user));
        $this->assertNull($this->gentle($user));
        $this->assertNull($this->plan($user));
    }

    // ── Karte und Plan sagen dasselbe ─────────────────────────────────────

    public function test_card_and_plan_agree_on_trigger_and_step(): void
    {
        $sources = [
            'pause'     => fn (User $u) => $this->pause($u, '2026-11-23', '2026-11-26', 'Fieber'),
            'tagesform' => fn (User $u) => $this->tagesform($u, '2026-11-26', sick: true),
            'absage'    => fn (User $u) => TrainingSession::create([
                'user_id' => $u->id, 'planned_date' => '2026-11-26', 'type' => 'easy_run', 'title' => 'Lockerer Lauf',
                'intensity' => 'low', 'status' => 'skipped', 'skip_reason' => 'Krank',
            ]),
        ];

        foreach ($sources as $name => $source) {
            $user = $this->athlete();
            $source($user);

            foreach ([null, '2026-11-28', '2026-11-30', '2026-12-02'] as $i => $date) {
                if ($date) {
                    $this->addRun($user, $date);
                }
                $card = $this->card($user);
                $plan = $this->plan($user);

                $this->assertSame($i + 1, $card['step'], "{$name}: Stufe der Karte nach {$i} Läufen");
                $this->assertSame($card['step'], $plan['step'], "{$name}: Plan und Karte nennen dieselbe Stufe");
                $this->assertSame($card['trigger'], $plan['trigger'], $name);
                $this->assertSame($card['current']['max_min'], $plan['max_min'], $name);
                $this->assertSame('sick:2026-11-26', $plan['key'], $name);
            }
        }
    }

    public function test_exhaustion_changes_the_plan_but_shows_no_card(): void
    {
        $user = $this->athlete();
        $finalized = [['date' => '2026-12-03', 'status' => 'skipped', 'skip_reason' => 'Erschöpft']];

        $plan = app(ReturnToRunService::class)->forPlan($user, [], $finalized);

        $this->assertSame('exhausted', $plan['trigger']);
        $this->assertArrayNotHasKey('key', $plan, 'Kein Schlüssel: dafür stellt sich der Plan nicht von selbst um');
        $this->assertNull($this->card($user));
    }

    // ── „Wiedereinstieg abschließen“ ──────────────────────────────────────

    public function test_closing_the_comeback_ends_it_for_card_and_plan(): void
    {
        $user = $this->athlete();
        $this->tagesform($user, '2026-12-03', sick: true);
        $this->assertNotNull($this->card($user));

        $this->actingAs($user)->postJson(route('return-to-run.dismiss'))->assertOk();

        $this->assertNull($this->card($user));
        $this->assertNull($this->plan($user));
        $this->assertNull($this->gentle($user));

        // Die nächste Krankheit bringt ihn zurück.
        Carbon::setTestNow('2026-12-08 12:00:00');
        $this->tagesform($user, '2026-12-07', sick: true);

        $this->assertSame(1, $this->card($user)['step']);
        $this->assertSame('sick:2026-12-07', $this->plan($user)['key']);
    }

    // ── Heute ─────────────────────────────────────────────────────────────

    public function test_heute_gets_the_card_on_the_first_day_after_the_pause(): void
    {
        $user = $this->athlete();
        $this->addRun($user, '2026-11-27');
        $this->addRun($user, '2026-11-29');
        $this->pause($user, '2026-11-30', '2026-12-03', 'Antibiotikum');
        Carbon::setTestNow('2026-12-04 08:00:00');

        $this->actingAs($user)->get('/dashboard')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->where('returnToRun.trigger_label', 'Krankheit')
            ->where('returnToRun.step', 1)
            ->where('returnToRun.total_steps', 5));
    }

    // ── Der Plan stellt sich am Morgen um ─────────────────────────────────

    public function test_the_plan_is_built_on_the_same_step(): void
    {
        $user = $this->athlete();
        $plan = $this->withPlan($user);
        $this->pause($user, '2026-11-30', '2026-12-03', 'Antibiotikum');
        $this->addRun($user, '2026-12-04'); // Stufe 1 gelaufen, heute ist Samstag

        $builder = app(PlanContextBuilder::class);
        $this->assertSame('sick:2026-12-03', $builder->comebackKey($user->fresh(), $plan->event));

        $context = $builder->build($user->fresh(), $plan->event, []);
        $this->assertSame(2, $context->comeback['step']);
        $this->assertSame('2026-12-04', $context->comeback['last_run']);

        // Der Ruhetag nach Stufe 1 hält auch über eine Neuberechnung: Stufe 2
        // steht nicht am Tag direkt nach dem Lauf.
        $days = $context->skeleton['days'];
        $this->assertTrue($days['2026-12-05']['rest'] ?? false, 'Samstag bleibt frei');
        $this->assertSame([], $days['2026-12-05']['slots']);

        $first = collect($days)->first(fn ($day) => collect($day['slots'])->contains(fn ($s) => isset($s['comeback'])));
        $slot  = collect($first['slots'])->first(fn ($s) => isset($s['comeback']));
        $this->assertSame(2, $slot['comeback']);
        $this->assertSame(40, $slot['max_min']);
    }

    public function test_the_morning_check_rebuilds_the_plan_when_the_illness_is_new(): void
    {
        $user = $this->athlete();
        $this->withPlan($user);
        $this->pause($user, '2026-11-30', '2026-12-03', 'Antibiotikum');

        $this->artisan('plan:auto-update')->assertSuccessful();

        Queue::assertPushed(RegeneratePlanJob::class, fn ($job) => $job->userId === $user->id
            && $job->reason === RegeneratePlanJob::REASON_WELLBEING);
    }

    /**
     * Die Stufe zählt gelaufene Läufe, der Plan von gestern hat sie nur
     * angenommen. Deshalb sieht der Job während des Wiedereinstiegs jeden
     * Morgen nach — auch wenn sich an der Krankheit nichts geändert hat.
     */
    public function test_the_morning_check_looks_every_day_while_the_comeback_runs(): void
    {
        $user = $this->athlete();
        $this->withPlan($user);
        $this->pause($user, '2026-11-30', '2026-12-03', 'Antibiotikum');
        $user->runnerProfile->update(['plan_comeback_key' => 'sick:2026-12-03']);

        $this->artisan('plan:auto-update')->assertSuccessful();

        Queue::assertPushed(RegeneratePlanJob::class, fn ($job) => $job->reason === RegeneratePlanJob::REASON_WELLBEING);
    }

    public function test_the_morning_check_leaves_healthy_athletes_alone(): void
    {
        $user = $this->athlete();
        $this->withPlan($user);
        $this->addRun($user, '2026-12-03');

        $this->artisan('plan:auto-update')->assertSuccessful();

        Queue::assertNotPushed(RegeneratePlanJob::class, fn ($job) => $job->reason === RegeneratePlanJob::REASON_WELLBEING);
    }

    public function test_the_morning_check_returns_the_plan_to_normal_when_the_comeback_is_over(): void
    {
        $user = $this->athlete();
        $this->withPlan($user);
        $this->tagesform($user, '2026-12-03', sick: true);
        $user->runnerProfile->update(['plan_comeback_key' => 'sick:2026-12-03']);

        // Abgeschlossen: der Plan stand auf dem Wiedereinstieg und soll zurück.
        $this->actingAs($user)->postJson(route('return-to-run.dismiss'))->assertOk();
        $this->artisan('plan:auto-update')->assertSuccessful();

        Queue::assertPushed(RegeneratePlanJob::class, fn ($job) => $job->reason === RegeneratePlanJob::REASON_WELLBEING);
    }

    public function test_the_rebuild_writes_the_comeback_and_stays_silent(): void
    {
        $user = $this->athlete();
        $plan = $this->withPlan($user);
        $this->pause($user, '2026-11-30', '2026-12-03', 'Antibiotikum');

        // Der Plan von vor der Krankheit: morgen ein Lauf von 48 Minuten.
        TrainingSession::create([
            'user_id' => $user->id, 'training_plan_id' => $plan->id, 'event_id' => $plan->event_id,
            'planned_date' => '2026-12-06', 'type' => 'easy_run', 'title' => 'Lockerer Lauf',
            'distance_km' => 8.0, 'duration_min' => 48, 'intensity' => 'low', 'status' => 'planned',
        ]);

        $this->fakeGenerator(times: 1);
        $this->mock(WebPushService::class, fn ($m) => $m->shouldNotReceive('sendToUser'));

        $this->regenerate($user, RegeneratePlanJob::REASON_WELLBEING);

        $this->assertSame('sick:2026-12-03', $user->runnerProfile->refresh()->plan_comeback_key);

        // Stufe 1 steht am ersten freien Tag und hält die 30 Minuten der Karte.
        $first = TrainingSession::where('user_id', $user->id)->where('status', 'planned')
            ->where('type', '!=', 'rest')->orderBy('planned_date')->first();
        $this->assertSame('2026-12-05', $first->planned_date->toDateString());
        $this->assertSame('easy_run', $first->type);
        $this->assertLessThanOrEqual(30, $first->duration_min);

        // Der Tag danach ist frei, der alte Lauf ist weg.
        $this->assertSame(['rest'], TrainingSession::where('user_id', $user->id)
            ->whereDate('planned_date', '2026-12-06')->pluck('type')->all());

        $this->assertSame('comeback', PlanRevision::where('user_id', $user->id)->latest('id')->value('triggered_by'));

        // Ein zweiter Lauf am selben Morgen ruft kein Modell mehr (times: 1)
        // und merkt sich den Stand trotzdem.
        $user->runnerProfile->update(['plan_comeback_key' => null]);
        $this->regenerate($user, RegeneratePlanJob::REASON_WELLBEING);
        $this->assertSame('sick:2026-12-03', $user->runnerProfile->refresh()->plan_comeback_key);
    }

    /** Der Plan vom Samstag: Stufe 1 heute, Sonntag frei, Stufe 2 am Montag. */
    private function comebackPlan(): User
    {
        $user = $this->athlete();
        $this->withPlan($user);
        $this->pause($user, '2026-11-30', '2026-12-03', 'Antibiotikum');
        $this->regenerate($user, RegeneratePlanJob::REASON_WELLBEING);

        return $user;
    }

    /** @return array<string, string> Tag => „easy_run 30“ für die ersten Tage */
    private function firstDays(User $user, string $from, string $to): array
    {
        return TrainingSession::where('user_id', $user->id)
            ->whereIn('status', ['planned', 'missed', 'completed'])
            ->whereIn('type', ['rest', 'easy_run', 'tempo_run', 'long_run', 'interval'])
            ->whereDate('planned_date', '>=', $from)->whereDate('planned_date', '<=', $to)
            ->orderBy('planned_date')->get()
            ->mapWithKeys(fn ($s) => [$s->planned_date->toDateString() => trim($s->type . ' ' . $s->duration_min)])
            ->all();
    }

    public function test_a_missed_first_step_is_planned_again_the_next_morning(): void
    {
        $this->fakeGenerator(times: 2);
        $this->mock(WebPushService::class, fn ($m) => $m->shouldNotReceive('sendToUser'));
        $user = $this->comebackPlan();

        $this->assertSame(
            ['2026-12-05' => 'easy_run 30', '2026-12-06' => 'rest', '2026-12-07' => 'easy_run 40'],
            $this->firstDays($user, '2026-12-05', '2026-12-07'),
        );

        // Samstag nicht gelaufen. Sonntag früh steht die Karte weiter auf
        // Stufe 1, der Plan von gestern ginge mit Stufe 2 weiter.
        Carbon::setTestNow('2026-12-06 05:00:00');
        TrainingSession::markMissed();
        $this->assertSame(1, $this->card($user)['step']);

        $this->regenerate($user, RegeneratePlanJob::REASON_WELLBEING);

        $this->assertSame(
            ['2026-12-05' => 'easy_run 30', '2026-12-06' => 'easy_run 30', '2026-12-07' => 'rest', '2026-12-08' => 'easy_run 40'],
            $this->firstDays($user, '2026-12-05', '2026-12-08'),
        );
        $this->assertSame('missed', TrainingSession::where('user_id', $user->id)
            ->whereDate('planned_date', '2026-12-05')->where('type', 'easy_run')->value('status'));
    }

    public function test_a_plan_that_already_fits_is_left_alone(): void
    {
        // Ein einziger Modellaufruf: der vom Samstag.
        $this->fakeGenerator(times: 1);
        $this->mock(WebPushService::class, fn ($m) => $m->shouldNotReceive('sendToUser'));
        $user = $this->comebackPlan();

        // Stufe 1 gelaufen wie geplant.
        $run     = $this->addRun($user, '2026-12-05');
        $session = TrainingSession::where('user_id', $user->id)->whereDate('planned_date', '2026-12-05')->where('type', 'easy_run')->first();
        $session->update(['status' => 'completed', 'activity_id' => $run->id]);

        Carbon::setTestNow('2026-12-06 05:00:00');
        $this->assertSame(2, $this->card($user)['step']);
        $before = $this->firstDays($user, '2026-12-05', '2026-12-20');

        $this->regenerate($user, RegeneratePlanJob::REASON_WELLBEING);

        $this->assertSame($before, $this->firstDays($user, '2026-12-05', '2026-12-20'));
        $this->assertSame('rest', $before['2026-12-06']);
        $this->assertSame('easy_run 40', $before['2026-12-07']);
    }

    public function test_a_run_longer_than_the_step_allows_is_rewritten(): void
    {
        $day = ['available' => true, 'slots' => [
            ['type' => 'easy_run', 'max_min' => 30, 'target_km' => 5.3, 'comeback' => 1],
        ]];
        $skeleton = ['days' => ['2026-12-05' => $day]];

        $session = fn (int $minutes, float $km) => collect([new TrainingSession([
            'planned_date' => '2026-12-05', 'type' => 'easy_run', 'duration_min' => $minutes, 'distance_km' => $km,
        ])]);

        $delta = app(PlanDeltaService::class);

        // 6,5 km liegen in den 30 % der Strecke, 40 Minuten aber über der Stufe.
        $this->assertSame(['2026-12-05'], $delta->split($skeleton, $session(40, 6.5))['stale']);
        $this->assertSame(['2026-12-05'], $delta->split($skeleton, $session(30, 5.3))['keep']);

        // Ohne Wiedereinstieg bleibt derselbe Lauf stehen.
        unset($skeleton['days']['2026-12-05']['slots'][0]['comeback']);
        $this->assertSame(['2026-12-05'], $delta->split($skeleton, $session(40, 6.5))['keep']);
    }

    /**
     * Jans Fall vom 23.12.2026: ein Kranktag am 13.12., der Plan schrieb
     * den Mittwoch danach als „Sanft wieder anlaufen … nur symptomfrei
     * starten“. Der Wiedereinstieg war längst vorbei, aber 20 min locker
     * passten weiter ins Gerüst — Titel und Text blieben zehn Tage stehen.
     * Eine Einheit merkt sich jetzt, auf welchen Wiedereinstieg sie
     * geschrieben wurde, und gilt danach als veraltet.
     */
    public function test_sessions_written_for_a_comeback_are_rewritten_once_it_is_over(): void
    {
        $this->fakeGenerator(times: 2);
        $this->mock(WebPushService::class, fn ($m) => $m->shouldNotReceive('sendToUser'));
        $user = $this->comebackPlan();

        $written = TrainingSession::where('user_id', $user->id)->where('status', 'planned')->get();
        $this->assertNotEmpty($written);
        $this->assertSame(['sick:2026-12-03'], $written->pluck('comeback_key')->unique()->values()->all());

        // Gepinnt bleibt, was der Athlet selbst gesetzt hat.
        $pinned = $written->firstWhere('type', 'easy_run');
        $pinned->update(['pinned_at' => now(), 'title' => 'Mein Lauf']);

        // Wiedereinstieg abgeschlossen: der Plan geht in den Normalbetrieb.
        $this->actingAs($user)->postJson(route('return-to-run.dismiss'))->assertOk();
        $this->regenerate($user, RegeneratePlanJob::REASON_WELLBEING);

        $after = TrainingSession::where('user_id', $user->id)->where('status', 'planned')
            ->whereNull('pinned_at')->get();
        $this->assertNotEmpty($after);
        $this->assertSame([null], $after->pluck('comeback_key')->unique()->values()->all());
        $this->assertNull($user->runnerProfile->refresh()->plan_comeback_key);

        $this->assertSame('Mein Lauf', $pinned->fresh()->title);
    }

    /** Solange derselbe Wiedereinstieg gilt, bleibt ein passender Tag stehen. */
    public function test_a_comeback_session_stays_while_the_same_comeback_runs(): void
    {
        $skeleton = ['days' => ['2026-12-05' => [
            'finalized' => false, 'available' => true,
            'slots' => [['type' => 'easy_run']],
        ]]];
        $session = new TrainingSession([
            'planned_date' => '2026-12-05', 'type' => 'easy_run', 'duration_min' => 20,
            'distance_km' => 3.6, 'comeback_key' => 'sick:2026-12-03', 'description' => '',
        ]);
        $delta = app(PlanDeltaService::class);

        $this->assertSame(['2026-12-05'], $delta->split($skeleton, collect([$session]), 'sick:2026-12-03')['keep']);
        $this->assertSame(['2026-12-05'], $delta->split($skeleton, collect([$session]), null)['stale']);
        $this->assertSame(['2026-12-05'], $delta->split($skeleton, collect([$session]), 'sick:2026-12-20')['stale']);
    }
}
